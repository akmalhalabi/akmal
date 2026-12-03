<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap.
 *
 * ORDER MATTERS: config/config.php defines DB_* constants from getenv() exactly once,
 * so .env must be loaded into the process environment BEFORE any production file
 * (helpers.php, db.php, classes/*) is required.
 */

(static function (): void {
    $envFile = dirname(__DIR__) . '/.env';
    if (!is_file($envFile)) {
        return;
    }
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        // Split on the FIRST '=' only; do not treat '#' as a comment (passwords may contain it).
        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        // Real environment variables win over .env (lets CI override).
        if (getenv($key) === false) {
            putenv("{$key}={$value}");
        }
    }
})();

// Tests run against the PHP 8 database (or an explicit TEST_DB_NAME), never the legacy one.
$testDb = getenv('TEST_DB_NAME') ?: getenv('DB_NAME_MIGRATED');
if ($testDb !== false && $testDb !== '') {
    putenv('DB_NAME=' . $testDb);
}

// Keep the DB circuit breaker's state private to this run, so a tripped breaker from an earlier
// run (or from the live application) can never turn into test errors, and tests never trip the
// application's breaker. docker/entrypoint-php83.sh sets its own throwaway dir for the gate.
if ((string) getenv('CB_STATE_DIR') === '') {
    putenv('CB_STATE_DIR=' . sys_get_temp_dir() . '/medcare-circuit-test-' . getmypid());
}

require __DIR__ . '/Support/legacy_php8_shims.php';
require dirname(__DIR__) . '/vendor/autoload.php';
