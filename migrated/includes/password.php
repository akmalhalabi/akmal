<?php

declare(strict_types=1);

/**
 * Password hashing policy — Argon2id (PHP 8.3).
 *
 * The single place that decides how passwords are hashed. All code that creates or checks a
 * password hash (login, user creation, password reset) must go through these helpers instead of
 * calling password_hash()/password_needs_rehash() directly.
 *
 * Existing bcrypt ($2y$) hashes keep working: password_verify() reads the algorithm from the hash,
 * and auth_password_needs_rehash() reports them so authenticate_user() upgrades them to Argon2id on
 * the user's next successful login. No bulk migration or password reset is required.
 *
 * Parameters are pinned explicitly (rather than relying on PHP's defaults) so a future PHP release
 * cannot silently change the policy — as happened with bcrypt's default cost in PHP 8.4.
 */

if (!defined('PASSWORD_ARGON2ID')) {
    // Fail loudly: a silent bcrypt fallback would leave servers producing different hash types.
    throw new RuntimeException('PHP was built without Argon2 support (--with-password-argon2).');
}

const AUTH_PASSWORD_ALGO    = PASSWORD_ARGON2ID;
const AUTH_PASSWORD_OPTIONS = [
    'memory_cost' => 65536, // KiB = 64 MiB
    'time_cost'   => 4,     // iterations
    'threads'     => 1,     // must stay 1: the libsodium Argon2 backend only supports a single thread
];

/**
 * Argon2id hash (same parameters as AUTH_PASSWORD_OPTIONS) of a random value nobody knows.
 * authenticate_user() verifies against it when the username does not exist, so "unknown user" and
 * "wrong password" take the same time (prevents username enumeration by timing).
 * Regenerate it whenever AUTH_PASSWORD_OPTIONS changes — tests/AuthPasswordPolicyTest.php enforces this.
 */
const AUTH_DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$OHRSLkZROWJPWmhBVDFaZQ$h3jlV1JfMERZ0SGjRhnTSgBvK0/l+1OH/fR1otIf1UY';

function auth_hash_password(string $plain): string
{
    return password_hash($plain, AUTH_PASSWORD_ALGO, AUTH_PASSWORD_OPTIONS);
}

/**
 * True when $hash was made with a different algorithm or parameters than the current policy
 * (e.g. a legacy bcrypt hash) and should be replaced after a successful verify.
 */
function auth_password_needs_rehash(string $hash): bool
{
    return password_needs_rehash($hash, AUTH_PASSWORD_ALGO, AUTH_PASSWORD_OPTIONS);
}
