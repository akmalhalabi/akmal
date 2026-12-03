<?php

declare(strict_types=1);

/**
 * MedCare CRM - JSON API gateway (PHP 8.3).
 *
 * A thin HTTP/JSON layer on top of the existing system: it reuses config/db.php (PDO + circuit
 * breaker), includes/auth.php (login), config/jwt.php (tokens), includes/helpers.php and the
 * PatientManager / BillingManager classes. The HTML pages in public/ are untouched and keep
 * working side by side with it.
 *
 *   Entry point   public/api.php (Apache rewrites /api and /api/* to it)
 *   Route table   routes/routes.php
 *   Handlers      this file
 *
 * Security model
 *   - POST /api/login checks credentials through includes/auth.php (authenticate_api_user) and
 *     returns an HS256 token from config/jwt.php. No PHP session or cookie is created.
 *   - Every other non-public route requires "Authorization: Bearer <token>". The JWT cookie used
 *     by the HTML pages is deliberately NOT accepted here, so API writes cannot be triggered
 *     cross-site (no CSRF surface).
 *   - tenant_id and user_id come only from the verified token (and the account must still be
 *     active); any tenant_id in the request is ignored (CLAUDE.md rule 1).
 *   - Responses never contain national_id, clinical notes, card data or password hashes; card
 *     data is refused on input; request bodies and exception messages are never logged
 *     (CLAUDE.md rule 2).
 *
 * Responses: application/json, Cache-Control: no-store. Errors use one shape:
 *   {"error": {"code": "validation_failed", "message": "...", "details": {"field": "..."}}}
 *
 * Optional configuration (environment)
 *   API_ALLOWED_ORIGINS  Comma-separated list of browser origins allowed by CORS
 *                        (e.g. "https://app.example.com"), or "*". Empty => no CORS headers.
 *   API_MAX_BODY_BYTES   Maximum JSON request body size in bytes. Defaults to 65536.
 */

// Must be defined before includes/auth.php is loaded: the API is stateless (no session_start()).
const MEDCARE_STATELESS_API = true;

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/jwt.php';
require_once __DIR__ . '/../classes/PatientManager.php';
require_once __DIR__ . '/../classes/BillingManager.php';

const API_DEFAULT_MAX_BODY_BYTES  = 65536;
const API_PATIENT_STATUSES        = ['active', 'inactive', 'pending', 'archived'];
const API_APPOINTMENT_VISIT_TYPES = ['consultation', 'follow_up', 'lab_review', 'vaccination'];
const API_APPOINTMENT_STATUSES    = ['scheduled', 'completed', 'cancelled', 'no_show'];
const API_INVOICE_STATUSES        = ['unpaid', 'partial', 'paid', 'void'];
const API_MONEY_MAX               = 99999999.99; // DECIMAL(10,2)
/** Request keys that carry card data. Never accepted, stored, echoed or logged (PCI DSS). */
const API_CARD_DATA_KEYS          = ['card_number', 'card_no', 'pan', 'cvv', 'cvc', 'card_expiry', 'expiry'];

/**
 * A client error with an HTTP status. Extends Exception (not RuntimeException) so it is never
 * mistaken for an infrastructure failure (503) by api_run().
 */
final class ApiError extends Exception
{
    /**
     * @param array<string, mixed>  $details
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}

// =================================================================================================
// Front controller
// =================================================================================================

/**
 * Handles the current request against the route table and sends the response.
 *
 * @param list<array{method: string, path: string, handler: string, public: bool}> $routes
 */
function api_run(array $routes): void
{
    // config/config.php turns display_errors on; a PHP warning must never corrupt a JSON body.
    ini_set('display_errors', '0');

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $path   = api_request_path();

    api_send_cors_headers();

    try {
        $response = $method === 'OPTIONS'
            ? api_preflight($routes, $path)
            : api_dispatch($routes, $method, $path);
    } catch (ApiError $e) {
        $response = api_error_response($e);
    } catch (RuntimeException $e) {
        // Database circuit open / connection failed, or JWT_SECRET missing. Already logged
        // (without PII) by config/db.php or config/jwt.php.
        api_log_exception($e);
        $response = api_json(503, ['error' => [
            'code'    => 'service_unavailable',
            'message' => 'The service is temporarily unavailable. Please retry shortly.',
        ]], ['Retry-After' => '30']);
    } catch (Throwable $e) {
        api_log_exception($e);
        $response = api_json(500, ['error' => [
            'code'    => 'internal_error',
            'message' => 'An unexpected error occurred.',
        ]]);
    }

    api_send($response);
}

/**
 * Request path normalised to "/api/...". Works both behind the Apache rewrite (/api/patients)
 * and on Apache without mod_rewrite (/api.php/patients via PATH_INFO).
 */
function api_request_path(): string
{
    $uri  = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = explode('?', $uri, 2)[0];
    $path = preg_replace('#/{2,}#', '/', $path) ?? $path;

    if (str_starts_with($path, '/api.php')) {
        $path = '/api' . substr($path, strlen('/api.php'));
    }

    $path = rtrim($path, '/');
    return $path === '' ? '/' : $path;
}

/** Regex for a route path; {name} segments match a positive integer id. */
function api_route_pattern(string $routePath): string
{
    $segments = [];
    foreach (explode('/', $routePath) as $segment) {
        if (preg_match('/\A\{([a-z_]+)\}\z/', $segment, $m) === 1) {
            $segments[] = '(?P<' . $m[1] . '>[1-9][0-9]{0,9})';
        } else {
            $segments[] = preg_quote($segment, '#');
        }
    }
    return '#\A' . implode('/', $segments) . '\z#';
}

/**
 * Finds the route, enforces authentication and runs the handler.
 *
 * @param list<array{method: string, path: string, handler: string, public: bool}> $routes
 * @return array{status: int, headers: array<string, string>, body?: mixed, raw?: string}
 * @throws ApiError
 */
function api_dispatch(array $routes, string $method, string $path): array
{
    $allowed = [];

    foreach ($routes as $route) {
        if (preg_match(api_route_pattern($route['path']), $path, $m) !== 1) {
            continue;
        }
        if ($route['method'] !== $method) {
            $allowed[] = $route['method'];
            continue;
        }

        $params = [];
        foreach ($m as $name => $value) {
            if (is_string($name)) {
                $params[$name] = (int) $value;
            }
        }

        $handler = $route['handler'];
        if (!function_exists($handler)) {
            throw new LogicException('Route handler is not defined.');
        }

        $auth = $route['public'] ? null : api_authenticate();

        return $handler(['params' => $params, 'auth' => $auth]);
    }

    if ($allowed !== []) {
        throw new ApiError(405, 'method_not_allowed', 'This method is not allowed for this path.', [], [
            'Allow' => implode(', ', array_unique($allowed)),
        ]);
    }

    throw new ApiError(404, 'not_found', 'No API route matches this path.');
}

// =================================================================================================
// Authentication (config/jwt.php)
// =================================================================================================

/**
 * Verifies "Authorization: Bearer <token>" and returns the caller's identity.
 *
 * The token proves who the caller was when it was issued; the users lookup makes a deactivated
 * account lose access immediately instead of at token expiry (JWT_EXP).
 *
 * @return array{user_id: int, tenant_id: int, role: string, username: string, full_name: string, expires: int}
 * @throws ApiError 401 when the token is missing, invalid, expired or the account is inactive.
 */
function api_authenticate(): array
{
    $challenge = ['WWW-Authenticate' => 'Bearer realm="medcare-api"'];

    if (preg_match('/\ABearer\s+(\S+)\z/i', jwt_authorization_header(), $m) !== 1) {
        throw new ApiError(401, 'unauthorized', 'A Bearer token is required. Obtain one from POST /api/login.', [], $challenge);
    }

    $invalid = new ApiError(401, 'invalid_token', 'The token is invalid or has expired. Please log in again.', [], [
        'WWW-Authenticate' => 'Bearer realm="medcare-api", error="invalid_token"',
    ]);

    $claims = jwt_verify($m[1]);
    if ($claims === null) {
        throw $invalid;
    }

    $user = db_fetch_one(db_query(
        'SELECT id, tenant_id, username, full_name, role FROM users '
        . 'WHERE id = ? AND tenant_id = ? AND is_active = 1 LIMIT 1',
        [$claims['user_id'], $claims['tenant_id']]
    ));
    if ($user === null) {
        throw $invalid;
    }

    return [
        'user_id'   => $claims['user_id'],
        'tenant_id' => $claims['tenant_id'],
        'role'      => (string) $user['role'],
        'username'  => (string) $user['username'],
        'full_name' => (string) $user['full_name'],
        'expires'   => $claims['exp'],
    ];
}

// =================================================================================================
// Request input
// =================================================================================================

function api_max_body_bytes(): int
{
    $raw = getenv('API_MAX_BODY_BYTES');
    $max = $raw === false ? false : filter_var(trim($raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024]]);
    return $max === false ? API_DEFAULT_MAX_BODY_BYTES : $max;
}

/**
 * Decoded JSON object body.
 *
 * @return array<string, mixed>
 * @throws ApiError 400 / 413 / 415
 */
function api_body(): array
{
    $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($type !== 'application/json') {
        throw new ApiError(415, 'unsupported_media_type', 'Send the request body as application/json.');
    }

    $max    = api_max_body_bytes();
    $length = $_SERVER['CONTENT_LENGTH'] ?? null;
    if (is_numeric($length) && (int) $length > $max) {
        throw new ApiError(413, 'payload_too_large', sprintf('The request body must not exceed %d bytes.', $max));
    }

    $raw = file_get_contents('php://input', false, null, 0, $max + 1);
    $raw = $raw === false ? '' : $raw;
    if (strlen($raw) > $max) {
        throw new ApiError(413, 'payload_too_large', sprintf('The request body must not exceed %d bytes.', $max));
    }
    if (trim($raw) === '') {
        return [];
    }

    try {
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ApiError(400, 'invalid_json', 'The request body is not valid JSON.');
    }

    if (!is_array($data) || ($data !== [] && array_is_list($data))) {
        throw new ApiError(400, 'invalid_json', 'The request body must be a JSON object.');
    }

    return $data;
}

function api_invalid(string $field, string $problem): ApiError
{
    // Only the field name is echoed back - never the submitted value (it may be PII).
    return new ApiError(422, 'validation_failed', $field . ' ' . $problem . '.', ['field' => $field]);
}

/**
 * Trimmed string field ('' when missing/null). Non-strings, invalid UTF-8 and over-long values
 * are rejected.
 *
 * @param array<string, mixed> $source
 */
function api_str(array $source, string $key, int $maxLength, bool $required = false): string
{
    $value = $source[$key] ?? null;
    if ($value === null) {
        $value = '';
    } elseif (!is_string($value)) {
        throw api_invalid($key, 'must be a string');
    }

    $value = trim($value);
    if (preg_match('/\A.{0,' . $maxLength . '}\z/us', $value) !== 1) {
        throw api_invalid($key, sprintf('must be valid UTF-8 text of at most %d characters', $maxLength));
    }
    if ($required && $value === '') {
        throw api_invalid($key, 'is required');
    }

    return $value;
}

/**
 * Positive integer id given as a JSON number or a digit string.
 *
 * @param array<string, mixed> $source
 */
function api_id(array $source, string $key): int
{
    $value = $source[$key] ?? null;
    $id    = 0;
    if (is_int($value)) {
        $id = $value;
    } elseif (is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', trim($value)) === 1) {
        $id = (int) trim($value);
    }
    if ($id <= 0) {
        throw api_invalid($key, 'must be a positive integer id');
    }
    return $id;
}

/**
 * Number within [$min, $max]. Missing/null/'' returns $default, or is an error when $default is null.
 *
 * @param array<string, mixed> $source
 */
function api_number(array $source, string $key, float $min, float $max, ?float $default = null): float
{
    $value = $source[$key] ?? null;
    if (is_string($value)) {
        $value = trim($value);
    }
    if ($value === null || $value === '') {
        if ($default === null) {
            throw api_invalid($key, 'is required');
        }
        return $default;
    }
    if (is_bool($value) || !is_numeric($value)) {
        throw api_invalid($key, 'must be a number');
    }

    $number = (float) $value;
    if (!is_finite($number) || $number < $min || $number > $max) {
        throw api_invalid($key, sprintf('must be between %s and %s', rtrim(rtrim(number_format($min, 2, '.', ''), '0'), '.'), number_format($max, 2, '.', '')));
    }
    return $number;
}

/** True for a real calendar date in Y-m-d form. */
function api_is_date(string $value): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

/**
 * Same accepted formats as public/appointments.php ("2026-12-02T09:30", "2026-12-02 09:30:00", ...),
 * normalised to 'Y-m-d H:i:s'. Null for anything that is not a real date/time.
 */
function api_datetime(string $value): ?string
{
    foreach (['!Y-m-d\TH:i', '!Y-m-d\TH:i:s', '!Y-m-d H:i', '!Y-m-d H:i:s'] as $format) {
        $dt = DateTimeImmutable::createFromFormat($format, $value);
        if ($dt !== false && $dt->format(substr($format, 1)) === $value) {
            return $dt->format('Y-m-d H:i:s');
        }
    }
    return null;
}

/** @param list<string> $allowed */
function api_enum(string $value, array $allowed, string $field): string
{
    if ($value !== '' && !in_array($value, $allowed, true)) {
        throw api_invalid($field, 'must be one of: ' . implode(', ', $allowed));
    }
    return $value;
}

// =================================================================================================
// Responses
// =================================================================================================

/**
 * @param array<string, string> $headers
 * @return array{status: int, headers: array<string, string>, body: mixed}
 */
function api_json(int $status, mixed $body, array $headers = []): array
{
    return ['status' => $status, 'headers' => $headers, 'body' => $body];
}

/** @return array{status: int, headers: array<string, string>, body: mixed} */
function api_error_response(ApiError $e): array
{
    $error = ['code' => $e->errorCode, 'message' => $e->getMessage()];
    if ($e->details !== []) {
        $error['details'] = $e->details;
    }
    return api_json($e->status, ['error' => $error], $e->headers);
}

/**
 * @param array{status: int, headers: array<string, string>, body?: mixed, raw?: string} $response
 */
function api_send(array $response): void
{
    http_response_code($response['status']);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($response['headers'] as $name => $value) {
        header($name . ': ' . $value);
    }

    if (isset($response['raw'])) {
        echo $response['raw'];
        return;
    }
    if ($response['status'] === 204 || !array_key_exists('body', $response)) {
        return;
    }

    header('Content-Type: application/json; charset=utf-8');
    $json = json_encode(
        $response['body'],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION
    );
    if ($json === false) {
        http_response_code(500);
        $json = '{"error":{"code":"internal_error","message":"The response could not be encoded."}}';
    }
    echo $json, "\n";
}

/** Logs the exception type and location only: messages can carry SQL values or PII. */
function api_log_exception(Throwable $e): void
{
    error_log(sprintf('[api] %s at %s:%d', $e::class, basename($e->getFile()), $e->getLine()));
}

// =================================================================================================
// CORS (optional, API_ALLOWED_ORIGINS)
// =================================================================================================

/** @return list<string> */
function api_allowed_origins(): array
{
    $raw = getenv('API_ALLOWED_ORIGINS');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $o): bool => $o !== ''));
}

function api_send_cors_headers(): void
{
    $origin  = $_SERVER['HTTP_ORIGIN'] ?? null;
    $allowed = api_allowed_origins();
    if (!is_string($origin) || $origin === '' || $allowed === []) {
        return;
    }

    if (in_array('*', $allowed, true)) {
        // Bearer tokens only, no cookies: a wildcard does not expose credentials.
        header('Access-Control-Allow-Origin: *');
    } elseif (in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    } else {
        return;
    }
    header('Access-Control-Expose-Headers: Location, Retry-After, WWW-Authenticate');
}

/**
 * CORS preflight / OPTIONS: lists the methods available on the path.
 *
 * @param list<array{method: string, path: string, handler: string, public: bool}> $routes
 * @return array{status: int, headers: array<string, string>}
 */
function api_preflight(array $routes, string $path): array
{
    $methods = [];
    foreach ($routes as $route) {
        if (preg_match(api_route_pattern($route['path']), $path) === 1) {
            $methods[] = $route['method'];
        }
    }
    if ($methods === []) {
        throw new ApiError(404, 'not_found', 'No API route matches this path.');
    }

    $methods = implode(', ', array_unique([...$methods, 'OPTIONS']));
    return ['status' => 204, 'headers' => [
        'Allow'                        => $methods,
        'Access-Control-Allow-Methods' => $methods,
        'Access-Control-Allow-Headers' => 'Authorization, Content-Type',
        'Access-Control-Max-Age'       => '600',
    ]];
}

// =================================================================================================
// Resource views (whitelists: national_id, clinical_notes, card data are never returned)
// =================================================================================================

function api_nullable_int(mixed $value): ?int
{
    return $value === null || $value === '' ? null : (int) $value;
}

/**
 * @param array<string, mixed> $p
 * @return array<string, mixed>
 */
function api_patient_view(array $p, bool $detail = false): array
{
    $view = [
        'id'                 => (int) $p['id'],
        'mrn'                => (string) $p['mrn'],
        'first_name'         => (string) $p['first_name'],
        'last_name'          => (string) $p['last_name'],
        'full_name'          => $p['first_name'] . ' ' . $p['last_name'],
        'dob'                => $p['dob'] ?? null,
        'gender'             => $p['gender'] ?? null,
        'phone'              => $p['phone'] ?? null,
        'email'              => $p['email'] ?? null,
        'insurance_provider' => $p['insurance_provider'] ?? null,
        'status'             => (string) $p['status'],
    ];
    if ($detail) {
        $view['address']    = $p['address'] ?? null;
        $view['created_at'] = $p['created_at'] ?? null;
        $view['updated_at'] = $p['updated_at'] ?? null;
    }
    return $view;
}

/**
 * @param array<string, mixed> $a
 * @return array<string, mixed>
 */
function api_appointment_view(array $a): array
{
    return [
        'id'               => (int) $a['id'],
        'appointment_date' => (string) $a['appointment_date'],
        'duration_minutes' => (int) $a['duration_minutes'],
        'visit_type'       => (string) $a['visit_type'],
        'status'           => (string) $a['status'],
        'chief_complaint'  => $a['chief_complaint'] ?? null,
        'consultation_fee' => (float) $a['consultation_fee'],
        'patient'          => [
            'id'        => (int) $a['patient_id'],
            'mrn'       => (string) $a['mrn'],
            'full_name' => $a['first_name'] . ' ' . $a['last_name'],
        ],
        'doctor'           => [
            'id'        => (int) $a['doctor_id'],
            'full_name' => (string) $a['doctor_name'],
        ],
    ];
}

/**
 * @param array<string, mixed> $i
 * @return array<string, mixed>
 */
function api_invoice_view(array $i): array
{
    $totalDue   = (float) $i['total_due'];
    $amountPaid = (float) $i['amount_paid'];

    return [
        'id'                 => (int) $i['id'],
        'invoice_no'         => (string) $i['invoice_no'],
        'appointment_id'     => api_nullable_int($i['appointment_id'] ?? null),
        'subtotal'           => (float) $i['subtotal'],
        'discount_percent'   => (float) $i['discount_percent'],
        'insurance_coverage' => (float) $i['insurance_coverage'],
        'tax_amount'         => (float) $i['tax_amount'],
        'total_due'          => $totalDue,
        'amount_paid'        => $amountPaid,
        'balance'            => round($totalDue - $amountPaid, 2),
        'payment_method'     => $i['payment_method'] ?? null,
        'status'             => (string) $i['status'],
        'issued_date'        => (string) $i['issued_date'],
        'paid_at'            => $i['paid_at'] ?? null,
        'patient'            => [
            'id'        => (int) $i['patient_id'],
            'mrn'       => (string) $i['mrn'],
            'full_name' => $i['first_name'] . ' ' . $i['last_name'],
        ],
    ];
}

// =================================================================================================
// Handlers - public
// =================================================================================================

/** GET /api/health - same contract as public/health.php (no tenant data, no internals). */
function api_health(array $ctx): array
{
    $healthy = false;
    try {
        $healthy = db_connect()->query('SELECT 1')->fetchColumn() !== false;
    } catch (Throwable) {
        // Already logged without PII by config/db.php.
    }

    return api_json($healthy ? 200 : 503, [
        'status'   => $healthy ? 'ok' : 'unavailable',
        'database' => db_circuit_breaker()->state(),
    ]);
}

/**
 * POST /api/login {"username": "...", "password": "..."}
 *
 * Credentials are checked by includes/auth.php (same lookup, Argon2id verify, rehash and timing
 * equalisation as the HTML login); the token comes from config/jwt.php.
 */
function api_login(array $ctx): array
{
    $body     = api_body();
    $username = api_str($body, 'username', 64, true);
    $password = $body['password'] ?? null;
    if (!is_string($password) || $password === '') {
        throw api_invalid('password', 'is required');
    }
    if (strlen($password) > 1024) {
        throw api_invalid('password', 'must be at most 1024 bytes');
    }

    $result = authenticate_api_user($username, $password);
    if ($result === null) {
        throw new ApiError(401, 'invalid_credentials', 'Invalid clinic credentials.');
    }

    return api_json(200, [
        'token_type'   => 'Bearer',
        'access_token' => $result['token'],
        'expires_in'   => max(0, $result['expires'] - time()),
        'expires_at'   => gmdate('Y-m-d\TH:i:s\Z', $result['expires']),
        'user'         => $result['user'],
    ]);
}

// =================================================================================================
// Handlers - authenticated ($ctx['auth'] comes from api_authenticate())
// =================================================================================================

/** GET /api/me */
function api_me(array $ctx): array
{
    $auth = $ctx['auth'];

    return api_json(200, ['data' => [
        'id'         => $auth['user_id'],
        'tenant_id'  => $auth['tenant_id'],
        'username'   => $auth['username'],
        'full_name'  => $auth['full_name'],
        'role'       => $auth['role'],
        'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $auth['expires']),
    ]]);
}

/** GET /api/patients?q=&status= (PatientManager::searchPatients) */
function api_patients_index(array $ctx): array
{
    $keyword = api_str($_GET, 'q', 100);
    $status  = api_enum(api_str($_GET, 'status', 16), API_PATIENT_STATUSES, 'status');

    $manager  = new PatientManager($ctx['auth']['tenant_id']);
    $patients = array_map(
        static fn (array $p): array => api_patient_view($p),
        $manager->searchPatients($keyword, $status)
    );

    $counts = array_count_values(array_column($patients, 'status'));

    return api_json(200, [
        'data' => $patients,
        'meta' => [
            'count'   => count($patients),
            'active'  => $counts['active'] ?? 0,
            'pending' => $counts['pending'] ?? 0,
        ],
    ]);
}

/** GET /api/patients/{id} (PatientManager::getPatientById) */
function api_patients_show(array $ctx): array
{
    $manager = new PatientManager($ctx['auth']['tenant_id']);
    $patient = $manager->getPatientById($ctx['params']['id']);
    if ($patient === null) {
        throw new ApiError(404, 'not_found', 'Patient not found.');
    }

    return api_json(200, ['data' => api_patient_view($patient, true)]);
}

/** POST /api/patients (PatientManager::createPatient). tenant_id in the body is ignored. */
function api_patients_store(array $ctx): array
{
    $tenantId = $ctx['auth']['tenant_id'];
    $body     = api_body();

    $input = [
        'mrn'                 => api_str($body, 'mrn', 32, true),
        'first_name'          => api_str($body, 'first_name', 80, true),
        'last_name'           => api_str($body, 'last_name', 80, true),
        'dob'                 => api_str($body, 'dob', 10),
        'gender'              => strtoupper(api_str($body, 'gender', 1)),
        'national_id'         => api_str($body, 'national_id', 32), // stored, never returned
        'phone'               => api_str($body, 'phone', 32),
        'email'               => api_str($body, 'email', 150),
        'address'             => api_str($body, 'address', 1000),
        'insurance_provider'  => api_str($body, 'insurance_provider', 100),
        'insurance_policy_no' => api_str($body, 'insurance_policy_no', 64),
    ];

    // Stricter than the HTML form, which silently stores invalid values as NULL / 'O'.
    if ($input['dob'] !== '' && !api_is_date($input['dob'])) {
        throw api_invalid('dob', 'must be a date in YYYY-MM-DD format');
    }
    api_enum($input['gender'], ['M', 'F', 'O'], 'gender');

    $duplicate = db_fetch_one(db_query(
        'SELECT id FROM patients WHERE tenant_id = ? AND mrn = ? LIMIT 1',
        [$tenantId, $input['mrn']]
    ));
    if ($duplicate !== null) {
        throw new ApiError(409, 'conflict', 'A patient with this MRN already exists.', ['field' => 'mrn']);
    }

    $manager = new PatientManager($tenantId);
    $result  = $manager->createPatient($input);

    if (isset($result['error'])) {
        if ($result['error'] === 'Invalid email format') {
            throw api_invalid('email', 'is not a valid email address');
        }
        if ($result['error'] === 'Invalid phone format') {
            throw api_invalid('phone', 'is not a valid phone number');
        }
        throw new ApiError(500, 'create_failed', 'The patient could not be created.');
    }

    $patient = $manager->getPatientById($result['id']);

    return api_json(
        201,
        ['data' => $patient !== null ? api_patient_view($patient, true) : ['id' => $result['id']]],
        ['Location' => '/api/patients/' . $result['id']]
    );
}

/**
 * Tenant-scoped appointment query shared by index/store (same joins as public/appointments.php).
 *
 * @return list<array<string, mixed>>
 */
function api_fetch_appointments(int $tenantId, string $status = '', ?int $appointmentId = null): array
{
    $sql = 'SELECT a.id, a.patient_id, a.doctor_id, a.appointment_date, a.duration_minutes, a.visit_type, '
         . 'a.status, a.chief_complaint, a.consultation_fee, '
         . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
         . 'FROM appointments a '
         . 'JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id '
         . 'JOIN users u ON u.id = a.doctor_id AND u.tenant_id = a.tenant_id '
         . 'WHERE a.tenant_id = ?';
    $params = [$tenantId];

    if ($status !== '') {
        $sql .= ' AND a.status = ?';
        $params[] = $status;
    }
    if ($appointmentId !== null) {
        $sql .= ' AND a.id = ?';
        $params[] = $appointmentId;
    }
    $sql .= ' ORDER BY a.appointment_date DESC';

    return db_fetch_all(db_query($sql, $params));
}

/** GET /api/appointments?status= */
function api_appointments_index(array $ctx): array
{
    $status = api_enum(api_str($_GET, 'status', 16), API_APPOINTMENT_STATUSES, 'status');
    $rows   = api_fetch_appointments($ctx['auth']['tenant_id'], $status);

    return api_json(200, [
        'data' => array_map('api_appointment_view', $rows),
        'meta' => ['count' => count($rows)],
    ]);
}

/**
 * POST /api/appointments
 * {"patient_id": 1, "doctor_id": 2, "appointment_date": "2026-12-02T09:30",
 *  "visit_type": "consultation", "chief_complaint": "...", "consultation_fee": 80}
 *
 * Same rules as public/appointments.php (MED-102): patient and doctor must belong to the caller's
 * tenant; single-table insert.
 */
function api_appointments_store(array $ctx): array
{
    $tenantId = $ctx['auth']['tenant_id'];
    $body     = api_body();

    $patientId = api_id($body, 'patient_id');
    $doctorId  = api_id($body, 'doctor_id');
    $apptDate  = api_datetime(api_str($body, 'appointment_date', 19, true));
    if ($apptDate === null) {
        throw api_invalid('appointment_date', 'must be a date/time such as 2026-12-02T09:30');
    }
    $visitType = api_str($body, 'visit_type', 32, true);
    api_enum($visitType, API_APPOINTMENT_VISIT_TYPES, 'visit_type');
    $complaint = sanitize_input(api_str($body, 'chief_complaint', 255));
    $fee       = round(api_number($body, 'consultation_fee', 0.0, API_MONEY_MAX, 0.0), 2);

    $patientOk = db_fetch_one(db_query(
        'SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1',
        [$patientId, $tenantId]
    ));
    if ($patientOk === null) {
        throw api_invalid('patient_id', 'does not match a patient of this clinic');
    }
    $doctorOk = db_fetch_one(db_query(
        'SELECT id FROM users WHERE id = ? AND tenant_id = ? LIMIT 1',
        [$doctorId, $tenantId]
    ));
    if ($doctorOk === null) {
        throw api_invalid('doctor_id', 'does not match a doctor of this clinic');
    }

    $stmt = db_query(
        'INSERT INTO appointments '
        . '(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) '
        . "VALUES (?, ?, ?, ?, ?, 'scheduled', ?, ?)",
        [$tenantId, $patientId, $doctorId, $apptDate, $visitType, $complaint, number_format($fee, 2, '.', '')]
    );
    if ($stmt === false) {
        throw new ApiError(500, 'create_failed', 'The appointment could not be scheduled.');
    }

    $id   = db_last_insert_id();
    $rows = api_fetch_appointments($tenantId, '', $id);

    return api_json(201, ['data' => $rows !== [] ? api_appointment_view($rows[0]) : ['id' => $id]]);
}

/** GET /api/invoices?status= (BillingManager::listInvoices) */
function api_invoices_index(array $ctx): array
{
    $status   = api_enum(api_str($_GET, 'status', 16), API_INVOICE_STATUSES, 'status');
    $billing  = new BillingManager($ctx['auth']['tenant_id']);
    $invoices = $billing->listInvoices($status === '' ? null : $status);

    return api_json(200, [
        'data' => array_map('api_invoice_view', $invoices),
        'meta' => ['count' => count($invoices)],
    ]);
}

/**
 * POST /api/invoices/preview-total {"subtotal": 200, "discount_percent": 10, "insurance_coverage": 50}
 *
 * Uses calculate_invoice_total() unchanged, so the known MED-103 behaviour (tax applied before the
 * insurance deduction, total_due not floored at zero) is the same as on public/billing.php.
 */
function api_invoices_preview(array $ctx): array
{
    $body = api_body();

    $calc = calculate_invoice_total(
        api_number($body, 'discount_percent', 0.0, 100.0, 0.0),
        api_number($body, 'subtotal', 0.0, API_MONEY_MAX),
        api_number($body, 'insurance_coverage', 0.0, API_MONEY_MAX, 0.0)
    );

    return api_json(200, ['data' => $calc + ['tax_rate' => TAX_RATE]]);
}

/**
 * POST /api/invoices/{id}/payments {"amount": 50.00, "payment_method": "cash"}
 *
 * Delegates to BillingManager::recordPayment() (tenant-scoped, transactional, overpayment check).
 * Card data is refused outright: the API never receives a PAN, so it can never log or store one.
 */
function api_payments_store(array $ctx): array
{
    $auth      = $ctx['auth'];
    $invoiceId = $ctx['params']['id'];
    $body      = api_body();

    foreach (API_CARD_DATA_KEYS as $key) {
        if (array_key_exists($key, $body)) {
            throw new ApiError(422, 'card_data_not_accepted', 'Card data must not be sent to this API.', ['field' => $key]);
        }
    }

    $amount = round(api_number($body, 'amount', 0.01, API_MONEY_MAX), 2);
    $method = strtolower(api_str($body, 'payment_method', 32, true));
    if (preg_match('/\A[a-z][a-z_]{1,31}\z/', $method) !== 1) {
        throw api_invalid('payment_method', 'must be a payment method code such as cash or card');
    }

    $billing = new BillingManager($auth['tenant_id']);
    $result  = $billing->recordPayment($invoiceId, $amount, $method, $auth['user_id'], '');

    if (isset($result['error'])) {
        $error = (string) $result['error'];
        if ($error === 'Invoice not found') {
            throw new ApiError(404, 'not_found', 'Invoice not found.');
        }
        if (str_starts_with($error, 'Payment amount')) {
            throw new ApiError(422, 'validation_failed', $error, ['field' => 'amount']);
        }
        throw new ApiError(500, 'payment_failed', 'The payment was not recorded.');
    }

    return api_json(201, ['data' => [
        'invoice_id'   => $invoiceId,
        'reference_no' => (string) $result['reference_no'],
        'amount'       => $amount,
        'amount_paid'  => round((float) $result['new_paid'], 2),
        'status'       => (string) $result['status'],
    ]]);
}

/**
 * GET /api/reports/revenue?from=YYYY-MM-DD&to=YYYY-MM-DD[&format=csv]
 *
 * Same query and aggregation as public/reports.php: void invoices skipped, grouped by doctor,
 * highest billed first.
 */
function api_reports_revenue(array $ctx): array
{
    $tenantId = $ctx['auth']['tenant_id'];
    $from     = api_str($_GET, 'from', 10);
    $to       = api_str($_GET, 'to', 10);
    $format   = api_str($_GET, 'format', 8);
    api_enum($format, ['json', 'csv'], 'format');

    if (($from === '') !== ($to === '')) {
        throw api_invalid($from === '' ? 'from' : 'to', 'is required when filtering by date range');
    }
    if ($from !== '' && (!api_is_date($from) || !api_is_date($to))) {
        throw api_invalid(api_is_date($from) ? 'to' : 'from', 'must be a date in YYYY-MM-DD format');
    }
    if ($from !== '' && $from > $to) {
        throw api_invalid('from', 'must not be after to');
    }

    $where  = 'i.tenant_id = ?';
    $params = [$tenantId];
    if ($from !== '') {
        $where   .= ' AND i.issued_date BETWEEN ? AND ?';
        $params[] = $from;
        $params[] = $to;
    }

    $sql = 'SELECT i.invoice_no, i.status, i.total_due, i.amount_paid, i.issued_date, '
         . 'u.full_name AS doctor_name '
         . 'FROM invoices i '
         . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
         . 'LEFT JOIN appointments a ON a.id = i.appointment_id AND a.tenant_id = i.tenant_id '
         . 'LEFT JOIN users u ON u.id = a.doctor_id AND u.tenant_id = i.tenant_id '
         . "WHERE $where "
         . 'ORDER BY i.issued_date DESC';

    $byDoctor  = [];
    $billed    = 0.0;
    $collected = 0.0;

    foreach (db_fetch_all(db_query($sql, $params)) as $row) {
        if (!in_array($row['status'], ['paid', 'partial', 'unpaid'], true)) {
            continue; // void (and anything unexpected) is excluded, as on reports.php
        }
        $doc = !empty($row['doctor_name']) ? (string) $row['doctor_name'] : 'Unassigned';
        $byDoctor[$doc] ??= ['doctor' => $doc, 'billed' => 0.0, 'collected' => 0.0, 'invoices' => []];
        $byDoctor[$doc]['billed']     += (float) $row['total_due'];
        $byDoctor[$doc]['collected']  += (float) $row['amount_paid'];
        $byDoctor[$doc]['invoices'][]  = (string) $row['invoice_no'];
        $billed    += (float) $row['total_due'];
        $collected += (float) $row['amount_paid'];
    }

    $doctors = array_values($byDoctor);
    usort($doctors, static fn (array $a, array $b): int => $b['billed'] <=> $a['billed']);
    foreach ($doctors as &$d) {
        $d['billed']    = round($d['billed'], 2);
        $d['collected'] = round($d['collected'], 2);
    }
    unset($d);

    if ($format === 'csv') {
        // Quote a CSV field: double embedded quotes, neutralise spreadsheet formula prefixes.
        $csv = static function (string $v): string {
            if ($v !== '' && strpbrk($v[0], '=+-@') !== false) {
                $v = "'" . $v;
            }
            return '"' . str_replace('"', '""', $v) . '"';
        };

        $out = "Doctor,Billed,Collected,Invoices\n";
        foreach ($doctors as $item) {
            $out .= sprintf(
                "%s,%.2f,%.2f,%s\n",
                $csv($item['doctor']),
                $item['billed'],
                $item['collected'],
                $csv(implode('; ', $item['invoices']))
            );
        }

        return ['status' => 200, 'raw' => $out, 'headers' => [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="clinic_report.csv"',
        ]];
    }

    return api_json(200, ['data' => [
        'from'            => $from !== '' ? $from : null,
        'to'              => $to !== '' ? $to : null,
        'total_billed'    => round($billed, 2),
        'total_collected' => round($collected, 2),
        'outstanding'     => round($billed - $collected, 2),
        'doctors'         => $doctors,
    ]]);
}
