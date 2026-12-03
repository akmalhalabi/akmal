<?php

declare(strict_types=1);

/**
 * MedCare CRM - JSON Web Token (HS256) issuing & verification (PHP 8.3, no third-party library).
 *
 * Configuration (environment, see .env / docker-compose.yml / docker/Dockerfile.php83):
 *   JWT_SECRET  HMAC-SHA256 signing secret. Falls back to the legacy key name JWT.
 *               Empty/missing => fail closed: no token is ever issued or accepted.
 *   JWT_EXP     Token lifetime in seconds (positive int). Defaults to 300.
 *
 * Security notes
 *   - The algorithm is pinned: only the exact header {"alg":"HS256","typ":"JWT"} is accepted, so
 *     "alg":"none" and algorithm-confusion tokens are rejected before the signature is checked.
 *   - Signatures are compared with hash_equals() (constant time).
 *   - The payload is only base64url-encoded, NOT encrypted: anyone holding the token can read it.
 *     Claims are therefore limited to ids and role - never names, national_id or other PII
 *     (CLAUDE.md rule 2).
 *   - The token is delivered in an HttpOnly cookie (not readable from JavaScript) with the same
 *     Secure/SameSite policy as the session cookie in includes/auth.php.
 */

const JWT_ALGORITHM          = 'HS256';
const JWT_HEADER             = ['alg' => 'HS256', 'typ' => 'JWT'];
const JWT_DEFAULT_TTL        = 300;
const JWT_COOKIE_NAME        = 'medcare_token';
const JWT_ISSUER             = 'medcare-crm';
const JWT_MIN_SECRET_BYTES   = 32;
const JWT_PLACEHOLDER_SECRET = 'YOUR_SECRET_TOKEN';

/**
 * Signing secret from JWT_SECRET (or legacy JWT). Returns '' when unset - callers fail closed.
 */
function jwt_secret(): string
{
    static $secret = null;
    if ($secret !== null) {
        return $secret;
    }

    $value = getenv('JWT_SECRET');
    if ($value === false || $value === '') {
        $value = getenv('JWT');
    }
    $secret = is_string($value) ? trim($value) : '';

    // Never log the secret itself - only that it is weak.
    if ($secret === '') {
        error_log('[jwt] JWT_SECRET is not set - all authenticated pages will deny access.');
    } elseif ($secret === JWT_PLACEHOLDER_SECRET || strlen($secret) < JWT_MIN_SECRET_BYTES) {
        error_log(sprintf(
            '[jwt] WARNING: JWT_SECRET is a placeholder or shorter than %d bytes; tokens are forgeable. '
            . 'Generate one with: openssl rand -base64 48',
            JWT_MIN_SECRET_BYTES
        ));
    }

    return $secret;
}

/**
 * Token lifetime in seconds from JWT_EXP; falls back to JWT_DEFAULT_TTL when missing or invalid.
 */
function jwt_ttl(): int
{
    $raw = getenv('JWT_EXP');
    if ($raw === false) {
        return JWT_DEFAULT_TTL;
    }
    $ttl = filter_var(trim($raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $ttl === false ? JWT_DEFAULT_TTL : $ttl;
}

function jwt_base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/** Strict base64url decode; null on any invalid character. */
function jwt_base64url_decode(string $data): ?string
{
    if ($data === '' || preg_match('/^[A-Za-z0-9_-]+$/', $data) !== 1) {
        return null;
    }
    $padded  = strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4);
    $decoded = base64_decode($padded, true);
    return $decoded === false ? null : $decoded;
}

function jwt_sign(string $signingInput, string $secret): string
{
    return jwt_base64url_encode(hash_hmac('sha256', $signingInput, $secret, true));
}

/**
 * Issues a signed token for an authenticated user.
 *
 * @return array{token: string, expires: int}
 * @throws RuntimeException when JWT_SECRET is not configured (fail closed).
 */
function jwt_issue(int $userId, int $tenantId, string $role): array
{
    $secret = jwt_secret();
    if ($secret === '') {
        throw new RuntimeException('JWT_SECRET is not configured.');
    }

    $now     = time();
    $expires = $now + jwt_ttl();

    $claims = [
        'iss'  => JWT_ISSUER,
        'sub'  => (string) $userId, // RFC 7519: sub is a string
        'tid'  => $tenantId,
        'role' => $role,
        'iat'  => $now,
        'nbf'  => $now,
        'exp'  => $expires,
        'jti'  => bin2hex(random_bytes(16)),
    ];

    $segments = [
        jwt_base64url_encode(json_encode(JWT_HEADER, JSON_THROW_ON_ERROR)),
        jwt_base64url_encode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
    ];
    $signingInput = implode('.', $segments);

    return [
        'token'   => $signingInput . '.' . jwt_sign($signingInput, $secret),
        'expires' => $expires,
    ];
}

/**
 * Verifies a token and returns its normalised claims, or null if it is invalid in any way
 * (malformed, wrong algorithm, bad signature, expired, not yet valid, wrong issuer, bad ids).
 *
 * @return array{user_id: int, tenant_id: int, role: string, exp: int}|null
 */
function jwt_verify(string $token): ?array
{
    $secret = jwt_secret();
    if ($secret === '' || $token === '' || strlen($token) > 4096) {
        return null;
    }

    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    [$headerB64, $payloadB64, $signatureB64] = $parts;

    // Signature first (constant time) - nothing from an unsigned payload is trusted.
    if (!hash_equals(jwt_sign($headerB64 . '.' . $payloadB64, $secret), $signatureB64)) {
        return null;
    }

    $headerJson  = jwt_base64url_decode($headerB64);
    $payloadJson = jwt_base64url_decode($payloadB64);
    if ($headerJson === null || $payloadJson === null) {
        return null;
    }

    try {
        $header = json_decode($headerJson, true, 4, JSON_THROW_ON_ERROR);
        $claims = json_decode($payloadJson, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }

    // Pin the algorithm: reject "none", RS*/HS384/... and any extra header parameters.
    if (!is_array($header) || $header !== JWT_HEADER || !is_array($claims)) {
        return null;
    }

    $now = time();
    if (!isset($claims['exp'], $claims['iat']) || !is_int($claims['exp']) || !is_int($claims['iat'])) {
        return null;
    }
    if ($claims['exp'] <= $now) {
        return null; // expired
    }
    if (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > $now)) {
        return null; // not yet valid
    }
    if (($claims['iss'] ?? null) !== JWT_ISSUER) {
        return null;
    }

    $sub      = $claims['sub'] ?? null;
    $userId   = is_string($sub) && ctype_digit($sub) ? (int) $sub : 0;
    $tenantId = is_int($claims['tid'] ?? null) ? $claims['tid'] : 0;
    $role     = is_string($claims['role'] ?? null) ? $claims['role'] : '';

    if ($userId <= 0 || $tenantId <= 0) {
        return null;
    }

    return [
        'user_id'   => $userId,
        'tenant_id' => $tenantId,
        'role'      => $role,
        'exp'       => $claims['exp'],
    ];
}

/** True when the current request is served over HTTPS (same rule as the session cookie). */
function jwt_request_is_https(): bool
{
    return !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
}

/** Cookie attributes shared by set and clear, so the browser treats them as the same cookie. */
function jwt_cookie_options(int $expires): array
{
    return [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => jwt_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function jwt_set_cookie(string $token, int $expires): void
{
    setcookie(JWT_COOKIE_NAME, $token, jwt_cookie_options($expires));
    $_COOKIE[JWT_COOKIE_NAME] = $token; // visible to the rest of this request
}

function jwt_clear_cookie(): void
{
    setcookie(JWT_COOKIE_NAME, '', jwt_cookie_options(time() - 42000));
    unset($_COOKIE[JWT_COOKIE_NAME]);
}

/**
 * Raw Authorization header. mod_php does not always copy it into $_SERVER, so fall back to
 * getallheaders() (available under Apache and PHP 7.3+ FPM).
 */
function jwt_authorization_header(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
    if ($header === null && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $header = $value;
                break;
            }
        }
    }
    return is_string($header) ? trim($header) : '';
}

/** True when the request carries "Authorization: Bearer ..." (API client, not a browser). */
function jwt_request_uses_bearer(): bool
{
    return stripos(jwt_authorization_header(), 'Bearer ') === 0;
}

/**
 * Token sent with the request: "Authorization: Bearer <token>" (API clients) or the
 * HttpOnly cookie (browser pages). Returns '' when none is present.
 */
function jwt_from_request(): string
{
    if (preg_match('/^Bearer\s+(\S+)$/i', jwt_authorization_header(), $m) === 1) {
        return $m[1];
    }

    $cookie = $_COOKIE[JWT_COOKIE_NAME] ?? '';
    return is_string($cookie) ? $cookie : '';
}
