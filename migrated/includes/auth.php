<?php

declare(strict_types=1);
/**
 * Authentication & Multi-Tenant Session Helpers (PHP 8.3, PDO, bcrypt)
 */

if (!isset($_SESSION)) {
    session_start();
}

require_once dirname(__FILE__) . '/../config/db.php';

function authenticate_user(string $username, string $password): bool {
    // Look up by username only (prepared statement), then verify the bcrypt hash in PHP.
    $sql = "SELECT id, tenant_id, username, full_name, role, email, password_hash "
         . "FROM users "
         . "WHERE username = ? AND is_active = 1 LIMIT 1";

    $user = db_fetch_one(db_query($sql, [$username]));
    if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
        return false;
    }

    // Transparently upgrade the hash if the cost/algorithm defaults have changed.
    if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
        db_query("UPDATE users SET password_hash = ? WHERE id = ?",
                 [password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
    }

    // Prevent session fixation.
    session_regenerate_id(true);

    $_SESSION['user_id']   = $user['id'];
    $_SESSION['tenant_id'] = $user['tenant_id'];
    $_SESSION['username']  = $user['username'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['role']      = $user['role'];

    db_query("UPDATE users SET last_login = NOW() WHERE id = ?", [(int) $user['id']]);
    return true;
}

function require_login() {
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['tenant_id'])) {
        header('Location: index.php');
        exit;
    }
}

function current_tenant_id() {
    return isset($_SESSION['tenant_id']) ? (int)$_SESSION['tenant_id'] : 0;
}

function current_user_id() {
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
}

function current_user_role() {
    return isset($_SESSION['role']) ? $_SESSION['role'] : '';
}
