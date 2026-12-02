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
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/password.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'use_strict_mode' => true,   // reject uninitialised (attacker-supplied) session ids
        'cookie_httponly' => true,   // session cookie not readable from JavaScript
        'cookie_samesite' => 'Lax',
        // Secure flag only when served over HTTPS, so local HTTP (Herd) logins keep working.
        'cookie_secure'   => !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off',
    ]);
}

function authenticate_user(string $username, string $password): bool
{
    if ($username === '' || $password === '') {
        return false;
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
        return false;
    }

    $hash = (string) $user['password_hash'];
    if (!password_verify($password, $hash)) {
        return false;
    }

    $userId   = (int) $user['id'];
    $tenantId = (int) $user['tenant_id'];

    // Fail closed: a user without a valid tenant must never get a session.
    if ($userId <= 0 || $tenantId <= 0) {
        return false;
    }

    // Transparently upgrade legacy bcrypt (or outdated Argon2id parameters) to the current policy.
    if (auth_password_needs_rehash($hash)) {
        db_query(
            'UPDATE users SET password_hash = ? WHERE id = ? AND tenant_id = ?',
            [auth_hash_password($password), $userId, $tenantId]
        );
    }

    // Prevent session fixation.
    session_regenerate_id(true);

    $_SESSION['user_id']   = $userId;
    $_SESSION['tenant_id'] = $tenantId;
    $_SESSION['username']  = (string) $user['username'];
    $_SESSION['full_name'] = (string) $user['full_name'];
    $_SESSION['role']      = (string) $user['role'];

    db_query(
        'UPDATE users SET last_login = NOW() WHERE id = ? AND tenant_id = ?',
        [$userId, $tenantId]
    );

    return true;
}

/**
 * Fully ends the session: clears data, expires the cookie, destroys server-side storage.
 */
function logout_user(): void
{
    $_SESSION = [];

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

function require_login(): void
{
    if (current_user_id() <= 0 || current_tenant_id() <= 0) {
        header('Location: index.php');
        exit;
    }
}

function current_tenant_id(): int
{
    return isset($_SESSION['tenant_id']) ? (int) $_SESSION['tenant_id'] : 0;
}

function current_user_id(): int
{
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
}

function current_user_role(): string
{
    return isset($_SESSION['role']) && is_scalar($_SESSION['role']) ? (string) $_SESSION['role'] : '';
}
