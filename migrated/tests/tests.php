<?php

declare(strict_types=1);

/**
 * MedCare CRM - pre-launch test gate.
 *
 *     php tests/tests.php
 *
 * Run by docker/entrypoint-php83.sh BEFORE Apache starts: if anything below fails, the script
 * exits non-zero and the container never starts serving traffic.
 *
 * Gate stages
 *   1. Runtime   - PHP version and ext-* requirements read from composer.json (require + require-dev).
 *   2. Suite     - the mandatory test files exist (deleting one cannot make the gate pass) and PHPUnit
 *                  is installed.
 *   3. Database  - the PHP 8 database (TEST_DB_NAME or DB_NAME_MIGRATED, never the legacy one) is
 *                  reachable through ConnectionFactory, and the schema still satisfies the
 *                  docs/architecture.md boundaries: every tenant-scoped table has `tenant_id`, and
 *                  `invoices` / `payments` are transactional (InnoDB) so payment recording is atomic.
 *   4. PHPUnit   - the full suite from phpunit.xml.dist, including BaselineInvoiceHelperTest and
 *                  PatientSearchRegressionTest, with SKIPPED/RISKY/WARNING treated as failures.
 *                  (PatientSearchRegressionTest skips itself when the DB is down; a skip must never
 *                  count as "tenant isolation verified".)
 *
 * Compliance (CLAUDE.md / docs/architecture.md)
 *   - Only metadata is queried (information_schema); no patient, invoice or payment row is read.
 *   - Credentials, host names and driver messages are never printed; DB errors show SQLSTATE only.
 *   - PHPUnit is started via proc_open() with an argv array (no shell, no interpolation).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

const GATE_EXIT_OK       = 0;
const GATE_EXIT_FAILED   = 1;
const GATE_ROOT          = __DIR__ . '/..';

/** Tests that must exist and run before go-live. */
const GATE_REQUIRED_TESTS = [
    'tests/BaselineInvoiceHelperTest.php',   // pins billing maths (MED-103 baseline)
    'tests/PatientSearchRegressionTest.php', // multi-tenant isolation (MED-101)
];

/** docs/architecture.md boundary 1: tables that MUST be scoped by tenant_id. */
const GATE_TENANT_SCOPED_TABLES = ['patients', 'appointments', 'invoices', 'payments', 'audit_logs'];

/** docs/architecture.md boundary 3: payments insert + invoices update must be atomic. */
const GATE_TRANSACTIONAL_TABLES = ['invoices', 'payments'];

require_once GATE_ROOT . '/database/ConnectionFactory.php';

// ---------------------------------------------------------------------------------------------
// Output helpers
// ---------------------------------------------------------------------------------------------

function gate_line(string $status, string $message): void
{
    fwrite(STDOUT, sprintf("[%-4s] %s\n", $status, $message));
}

function gate_stage(string $title): void
{
    fwrite(STDOUT, "\n== {$title} ==\n");
}

/** @param list<string> $errors */
function gate_abort(array $errors): never
{
    foreach ($errors as $error) {
        gate_line('FAIL', $error);
    }
    fwrite(STDERR, "\nPre-launch gate FAILED - the application must not go live.\n");
    exit(GATE_EXIT_FAILED);
}

// ---------------------------------------------------------------------------------------------
// Environment (same rules as tests/bootstrap.php: real env vars win over .env)
// ---------------------------------------------------------------------------------------------

function gate_load_env(string $envFile): void
{
    if (!is_file($envFile)) {
        return;
    }
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false) {
            putenv("{$key}={$value}");
        }
    }
}

function gate_env(string $key): string
{
    $value = getenv($key);
    return $value === false ? '' : trim($value);
}

// ---------------------------------------------------------------------------------------------
// Stage 1: runtime requirements from composer.json
// ---------------------------------------------------------------------------------------------

/**
 * Minimal check for the constraint forms used in composer.json ("^8.3", ">=8.3", "8.3.*").
 * Unknown forms fail closed so a composer.json change cannot silently disable the check.
 */
function gate_php_satisfies(string $constraint, string $version): bool
{
    $constraint = trim($constraint);
    if (preg_match('/^\^(\d+)\.(\d+)/', $constraint, $m) === 1) {
        return version_compare($version, "{$m[1]}.{$m[2]}.0", '>=')
            && version_compare($version, ((int) $m[1] + 1) . '.0.0', '<');
    }
    if (preg_match('/^>=\s*(\d+(?:\.\d+){0,2})$/', $constraint, $m) === 1) {
        return version_compare($version, $m[1], '>=');
    }
    if (preg_match('/^(\d+)\.(\d+)\.\*$/', $constraint, $m) === 1) {
        return str_starts_with($version, "{$m[1]}.{$m[2]}.");
    }
    return false;
}

/** @return list<string> errors */
function gate_check_runtime(string $composerFile): array
{
    $errors = [];
    $json   = is_file($composerFile) ? file_get_contents($composerFile) : false;
    $data   = $json === false ? null : json_decode($json, true);
    if (!is_array($data)) {
        return ['composer.json is missing or not valid JSON.'];
    }

    // Tests need require-dev too (ext-mysqli is used by PatientSearchRegressionTest's preflight).
    $requirements = array_merge($data['require'] ?? [], $data['require-dev'] ?? []);

    if (isset($requirements['php'])) {
        if (gate_php_satisfies((string) $requirements['php'], PHP_VERSION)) {
            gate_line('OK', sprintf('PHP %s satisfies "%s"', PHP_VERSION, $requirements['php']));
        } else {
            $errors[] = sprintf('PHP %s does not satisfy composer.json "php": "%s"', PHP_VERSION, $requirements['php']);
        }
    }

    foreach (array_keys($requirements) as $package) {
        if (!str_starts_with((string) $package, 'ext-')) {
            continue;
        }
        $extension = substr((string) $package, 4);
        if (extension_loaded($extension)) {
            gate_line('OK', "extension {$extension} loaded");
        } else {
            $errors[] = "PHP extension '{$extension}' required by composer.json is not loaded.";
        }
    }

    // Legacy extensions removed from PHP 7+/8 must not be relied on (composer.json dropped them).
    foreach (['mysql', 'mcrypt'] as $legacy) {
        if (extension_loaded($legacy)) {
            gate_line('WARN', "legacy extension {$legacy} is loaded; target runtime should not provide it");
        }
    }

    return $errors;
}

// ---------------------------------------------------------------------------------------------
// Stage 2: suite presence
// ---------------------------------------------------------------------------------------------

/** @return list<string> errors */
function gate_check_suite(string $root): array
{
    $errors = [];
    foreach (GATE_REQUIRED_TESTS as $relative) {
        if (is_file("{$root}/{$relative}")) {
            gate_line('OK', "{$relative} present");
        } else {
            $errors[] = "Required test file {$relative} is missing.";
        }
    }
    foreach (['phpunit.xml.dist', 'tests/bootstrap.php', 'vendor/autoload.php', 'vendor/bin/phpunit'] as $relative) {
        if (!is_file("{$root}/{$relative}")) {
            $errors[] = "{$relative} not found" . (str_starts_with($relative, 'vendor/') ? ' (run `composer install`).' : '.');
        }
    }
    return $errors;
}

// ---------------------------------------------------------------------------------------------
// Stage 3: database reachability + architecture boundaries (metadata only)
// ---------------------------------------------------------------------------------------------

/** @return list<string> errors */
function gate_check_database(string $testDb): array
{
    try {
        $pdo = ConnectionFactory::fromEnvironment($testDb);
        $pdo->query('SELECT 1')->fetchColumn();
    } catch (Throwable $e) {
        // ConnectionFactory messages carry SQLSTATE only - never host, user or driver text.
        return ['Test database unreachable: ' . $e->getMessage()];
    }
    gate_line('OK', 'PHP 8 database reachable (PDO, utf8mb4, native prepares)');

    $errors = [];
    $tables = array_values(array_unique(array_merge(GATE_TENANT_SCOPED_TABLES, GATE_TRANSACTIONAL_TABLES)));
    $marks  = implode(',', array_fill(0, count($tables), '?'));

    $stmt = $pdo->prepare(
        "SELECT t.TABLE_NAME AS name, t.ENGINE AS engine,
                SUM(c.COLUMN_NAME = 'tenant_id') AS has_tenant_id
           FROM information_schema.TABLES t
           LEFT JOIN information_schema.COLUMNS c
                  ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME
          WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME IN ({$marks})
          GROUP BY t.TABLE_NAME, t.ENGINE"
    );
    $stmt->execute($tables);

    $found = [];
    foreach ($stmt->fetchAll() as $row) {
        $found[strtolower((string) $row['name'])] = $row;
    }

    foreach (GATE_TENANT_SCOPED_TABLES as $table) {
        if (!isset($found[$table])) {
            $errors[] = "Table `{$table}` is missing from the PHP 8 database.";
        } elseif ((int) $found[$table]['has_tenant_id'] < 1) {
            $errors[] = "Table `{$table}` has no tenant_id column (multi-tenant isolation boundary).";
        } else {
            gate_line('OK', "`{$table}` is tenant-scoped");
        }
    }

    foreach (GATE_TRANSACTIONAL_TABLES as $table) {
        if (!isset($found[$table])) {
            continue; // already reported above
        }
        if (strcasecmp((string) $found[$table]['engine'], 'InnoDB') !== 0) {
            $errors[] = sprintf('Table `%s` uses %s; payment recording requires a transactional engine (InnoDB).', $table, (string) $found[$table]['engine']);
        } else {
            gate_line('OK', "`{$table}` is InnoDB (atomic payment writes)");
        }
    }

    return $errors;
}

// ---------------------------------------------------------------------------------------------
// Stage 4: PHPUnit
// ---------------------------------------------------------------------------------------------

function gate_run_phpunit(string $root): int
{
    $command = [
        PHP_BINARY,
        "{$root}/vendor/bin/phpunit",
        '--configuration', "{$root}/phpunit.xml.dist",
        '--fail-on-skipped',
        '--fail-on-risky',
        '--fail-on-warning',
        '--fail-on-empty-test-suite',
        '--do-not-cache-result',
    ];

    // Inherit STDIN/STDOUT/STDERR so the PHPUnit report streams straight to the container log.
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $root);
    if (!is_resource($process)) {
        return GATE_EXIT_FAILED;
    }
    $exitCode = proc_close($process);

    return $exitCode === 0 ? GATE_EXIT_OK : GATE_EXIT_FAILED;
}

// ---------------------------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------------------------

$root = (string) realpath(GATE_ROOT);
gate_load_env("{$root}/.env");

fwrite(STDOUT, "MedCare CRM pre-launch test gate\n");

gate_stage('1/4 Runtime (composer.json)');
$errors = gate_check_runtime("{$root}/composer.json");
if ($errors !== []) {
    gate_abort($errors);
}

gate_stage('2/4 Test suite');
$errors = gate_check_suite($root);
if ($errors !== []) {
    gate_abort($errors);
}

gate_stage('3/4 Database (PHP 8 target)');
// Same resolution as tests/bootstrap.php, but fail closed instead of falling back to DB_NAME,
// so the gate can never run against the legacy database by accident.
$testDb = gate_env('TEST_DB_NAME') !== '' ? gate_env('TEST_DB_NAME') : gate_env('DB_NAME_MIGRATED');
if ($testDb === '') {
    gate_abort(['Neither TEST_DB_NAME nor DB_NAME_MIGRATED is set.']);
}
$errors = gate_check_database($testDb);
if ($errors !== []) {
    gate_abort($errors);
}

gate_stage('4/4 PHPUnit');
if (gate_run_phpunit($root) !== GATE_EXIT_OK) {
    gate_abort(['PHPUnit reported failures, errors, warnings, risky or skipped tests.']);
}

fwrite(STDOUT, "\nPre-launch gate PASSED.\n");
exit(GATE_EXIT_OK);
