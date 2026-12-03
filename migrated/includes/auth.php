<?php

declare(strict_types=1);

/**
 * Authentication & Multi-Tenant Session Helpers (PHP 8.3, PDO, Argon2id)
 *
 * Session values are stored with normalised scalar types because PDO is configured with
 * ATTR_STRINGIFY_FETCHES (see config/db.php): ids arrive as strings and are cast to int here,
 * so every caller of current_tenant_id()/current_user_id() gets a real int under strict_types.
 *
 * Password hashing policy (Argon2id, 64 MiB / t=4 / p=1) lives in includes/password.php.
 *
 * JWT protection (config/jwt.php): a successful login also issues an HS256 token (lifetime JWT_EXP
 * seconds) in an HttpOnly cookie. require_login() - called by every protected page - admits a
 * request only while that token is valid AND names the same user/tenant as the session. Once the
 * token expires (or is missing/tampered with) the session is destroyed and the user must log in
 * again. Only public/index.php (login) and public/health.php (container probe) are unprotected.
 *
 * API gateway (routes/api.php): API clients log in through authenticate_api_user(), which shares
 * the credential check below but returns the token instead of starting a session. The gateway
 * defines MEDCARE_STATELESS_API before including this file, so no PHP session is started for it.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/password.php';
require_once __DIR__ . '/../config/jwt.php';

if (session_status() === PHP_SESSION_NONE && !defined('MEDCARE_STATELESS_API')) {
    session_start([
        'use_strict_mode' => true,   // reject uninitialised (attacker-supplied) session ids
        'cookie_httponly' => true,   // session cookie not readable from JavaScript
        'cookie_samesite' => 'Lax',
        // Secure flag only when served over HTTPS, so local HTTP (Herd) logins keep working.
        'cookie_secure'   => !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off',
    ]);
}

/**
 * Credential check shared by the browser login and the API login: looks the user up, verifies the
 * password (timing-equalised for unknown users) and upgrades outdated hashes.
 *
 * @return array{id: int, tenant_id: int, username: string, full_name: string, role: string}|null
 */
function auth_verify_credentials(string $username, string $password): ?array
{
    if ($username === '' || $password === '') {
        return null;
    }

    // Look up by username only (prepared statement), then verify the hash in PHP.
    // password_verify() handles both Argon2id and not-yet-upgraded bcrypt hashes.
    // `users` is not one of the tenant-scoped tables in CLAUDE.md; username is globally unique
    // (uq_username) and the user's own tenant_id is what scopes the session.
    $sql = 'SELECT id, tenant_id, username, full_name, role, password_hash '
         . 'FROM users '
         . 'WHERE username = ? AND is_active = 1 LIMIT 1';

    $user = db_fetch_one(db_query($sql, [$username]));
    if ($user === null) {
        password_verify($password, AUTH_DUMMY_HASH); // equalise timing with the "wrong password" path
        return null;
    }

    $hash = (string) $user['password_hash'];
    if (!password_verify($password, $hash)) {
        return null;
    }

    $userId   = (int) $user['id'];
    $tenantId = (int) $user['tenant_id'];

    // Fail closed: a user without a valid tenant must never get a session or a token.
    if ($userId <= 0 || $tenantId <= 0) {
        return null;
    }

    // Transparently upgrade legacy bcrypt (or outdated Argon2id parameters) to the current policy.
    if (auth_password_needs_rehash($hash)) {
        db_query(
            'UPDATE users SET password_hash = ? WHERE id = ? AND tenant_id = ?',
            [auth_hash_password($password), $userId, $tenantId]
        );
    }

    return [
        'id'        => $userId,
        'tenant_id' => $tenantId,
        'username'  => (string) $user['username'],
        'full_name' => (string) $user['full_name'],
        'role'      => (string) $user['role'],
    ];
}

function auth_record_login(int $userId, int $tenantId): void
{
    db_query(
        'UPDATE users SET last_login = NOW() WHERE id = ? AND tenant_id = ?',
        [$userId, $tenantId]
    );
}

/**
 * Browser login (public/index.php): session + JWT cookie.
 */
function authenticate_user(string $username, string $password): bool
{
    $user = auth_verify_credentials($username, $password);
    if ($user === null) {
        return false;
    }

    // Issue the JWT before touching the session: if JWT_SECRET is missing this throws and the
    // user is not half-logged-in (fail closed).
    $jwt = jwt_issue($user['id'], $user['tenant_id'], $user['role']);

    // Prevent session fixation.
    session_regenerate_id(true);

    $_SESSION['user_id']   = $user['id'];
    $_SESSION['tenant_id'] = $user['tenant_id'];
    $_SESSION['username']  = $user['username'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['role']      = $user['role'];

    jwt_set_cookie($jwt['token'], $jwt['expires']);
    auth_check(true);

    auth_record_login($user['id'], $user['tenant_id']);

    return true;
}

/**
 * API login (routes/api.php, POST /api/login): stateless - no session, no cookie. The caller
 * sends the returned token as "Authorization: Bearer <token>" on every later API request.
 *
 * @return array{token: string, expires: int, user: array{id: int, tenant_id: int, username: string, full_name: string, role: string}}|null
 * @throws RuntimeException when JWT_SECRET is not configured or the database is unavailable.
 */
function authenticate_api_user(string $username, string $password): ?array
{
    $user = auth_verify_credentials($username, $password);
    if ($user === null) {
        return null;
    }

    $jwt = jwt_issue($user['id'], $user['tenant_id'], $user['role']);
    auth_record_login($user['id'], $user['tenant_id']);

    return ['token' => $jwt['token'], 'expires' => $jwt['expires'], 'user' => $user];
}

/**
 * Fully ends the session: clears data, expires the cookie, destroys server-side storage.
 */
function logout_user(): void
{
    $_SESSION = [];
    jwt_clear_cookie();
    auth_check(true);

    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'],
        ]);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * True when the request carries a valid JWT bound to the current session (same user AND tenant).
 * The result is cached for the request; pass $reset = true after login/logout to recompute.
 */
function auth_check(bool $reset = false): bool
{
    static $result = null;
    if ($reset) {
        $result = null;
        return false;
    }
    if ($result !== null) {
        return $result;
    }

    $sessionUser   = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
    $sessionTenant = isset($_SESSION['tenant_id']) ? (int) $_SESSION['tenant_id'] : 0;
    if ($sessionUser <= 0 || $sessionTenant <= 0) {
        return $result = false;
    }

    $claims = jwt_verify(jwt_from_request());

    // A token for another user or tenant must never ride on this session (tenant isolation).
    return $result = $claims !== null
        && $claims['user_id'] === $sessionUser
        && $claims['tenant_id'] === $sessionTenant;
}

/**
 * Gate for every protected page. Without a valid token the session is ended and the user is
 * sent to the login page (browsers) or gets a 401 (API clients using a Bearer token).
 */
function require_login(): void
{
    if (auth_check()) {
        return;
    }

    $isApi = jwt_request_uses_bearer();
    logout_user();

    if ($isApi) {
        http_response_code(401);
        header('WWW-Authenticate: Bearer error="invalid_token"');
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(['error' => 'unauthorized']), "\n";
        exit;
    }

    header('Location: index.php');
    exit;
}

// Identity accessors return 0 / '' unless the JWT is valid, so no code path can act on a
// session whose token has expired, even if it forgot to call require_login().
function current_tenant_id(): int
{
    return auth_check() ? (int) $_SESSION['tenant_id'] : 0;
}

function current_user_id(): int
{
    return auth_check() ? (int) $_SESSION['user_id'] : 0;
}

function current_user_role(): string
{
    return auth_check() && isset($_SESSION['role']) && is_scalar($_SESSION['role']) ? (string) $_SESSION['role'] : '';
}
