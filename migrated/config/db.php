<?php

declare(strict_types=1);

/**
 * MedCare CRM - Database access layer (PDO, PHP 8.3, MySQL 5.7 / MariaDB).
 *
 * Replaces the legacy mysql_* extension (removed in PHP 7.0) with PDO.
 *
 * The legacy function names are kept so existing callers keep working while they
 * are migrated, but new code MUST use parameter binding:
 *
 *     $stmt = db_query('SELECT * FROM patients WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
 *     $row  = db_fetch_one($stmt);
 *
 * Multi-table writes MUST be wrapped with db_transaction() (or db_begin/db_commit/db_rollback).
 *
 * Resilience (config/CircuitBreaker.php): connecting goes through the shared "db" circuit breaker
 * with a bounded connect timeout and jittered retries for transient network errors. While the
 * circuit is open, db_connect() throws CircuitOpenException (a RuntimeException) immediately
 * instead of tying up a worker on a dead host. Only the CONNECT is retried - queries and writes
 * are never replayed, so a payment can never be recorded twice.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

/**
 * MySQL client error codes meaning "the server could not be reached or the link dropped".
 * These are worth retrying and are counted by the breaker when seen on an open connection.
 * (Auth/unknown-database errors are not here: retrying them cannot succeed.)
 */
const DB_TRANSIENT_ERROR_CODES = [
    1040, // ER_CON_COUNT_ERROR: too many connections
    1053, // ER_SERVER_SHUTDOWN
    2002, // CR_CONNECTION_ERROR: refused / socket
    2003, // CR_CONN_HOST_ERROR: cannot connect (timeout)
    2005, // CR_UNKNOWN_HOST: DNS (often transient in containers)
    2006, // CR_SERVER_GONE_ERROR
    2013, // CR_SERVER_LOST
];

/**
 * Driver error code of a PDOException.
 *
 * Observed with pdo_mysql on PHP 8.3: a failed `new PDO()` has getCode() === driver code (int);
 * a failed query has getCode() === SQLSTATE string. errorInfo[1] holds the driver code in both.
 */
function db_driver_error_code(PDOException $e): ?int
{
    if (isset($e->errorInfo[1]) && is_int($e->errorInfo[1])) {
        return $e->errorInfo[1];
    }
    return is_int($e->getCode()) ? $e->getCode() : null;
}

function db_is_transient_error(Throwable $e): bool
{
    return $e instanceof PDOException
        && in_array(db_driver_error_code($e), DB_TRANSIENT_ERROR_CODES, true);
}

/**
 * The shared breaker guarding the database (state is shared by all PHP workers).
 */
function db_circuit_breaker(): CircuitBreaker
{
    static $breaker = null;
    return $breaker ??= CircuitBreaker::fromEnvironment('db');
}

/**
 * Returns the shared PDO connection, creating it on first use.
 */
function db_connect(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = (string) DB_HOST;
    $port = (string) DB_PORT;

    // Legacy configs sometimes carried the port inside DB_HOST ("host:3307").
    if (str_contains($host, ':')) {
        [$host, $hostPort] = explode(':', $host, 2);
        if ($port === '') {
            $port = $hostPort;
        }
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $host,
        $port !== '' ? (int) $port : 3306,
        (string) DB_NAME
    );

    $connect = static function () use ($dsn): PDO {
        $conn = new PDO($dsn, (string) DB_USER, (string) DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            // mysql_* always returned strings; keep that so strict_types callers
            // (e.g. htmlspecialchars($row['id'])) do not start throwing TypeErrors.
            PDO::ATTR_STRINGIFY_FETCHES  => true,
            // Bound the connect so a dead host cannot hang an Apache worker.
            PDO::ATTR_TIMEOUT            => env_positive_int('DB_CONNECT_TIMEOUT', 3),
        ]);

        // Preserve legacy session behaviour (legacy data relies on non-strict mode,
        // e.g. '0000-00-00' dates). Tighten this once the data has been cleaned.
        $conn->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

        return $conn;
    };

    try {
        $pdo = db_circuit_breaker()->call(
            static fn (): PDO => RetryPolicy::fromEnvironment()->run($connect, 'db_is_transient_error')
        );
    } catch (CircuitOpenException $e) {
        // Already logged on the transition to open; do not flood the log once per request.
        throw $e;
    } catch (PDOException $e) {
        // Do not echo/log the driver message: it can contain host and user names.
        error_log('[DB ERROR] Connection failed (driver code ' . (db_driver_error_code($e) ?? 'n/a') . ')');
        throw new RuntimeException('Database connection failed.', 0, $e);
    }

    return $pdo;
}

/**
 * Holds the most recently executed statement (for db_affected_rows()).
 */
function db_last_statement(PDOStatement|false|null $stmt = null, bool $set = false): PDOStatement|false|null
{
    static $last = null;
    if ($set) {
        $last = $stmt;
    }
    return $last;
}

/**
 * Executes a query. With $params, a server-side prepared statement is used.
 *
 * Returns false on failure (legacy contract: callers test `if (!$result)`).
 *
 * @param array<int|string, mixed> $params Positional (?) or named (:name) values.
 */
function db_query(string $sql, array $params = []): PDOStatement|false
{
    $pdo = db_connect();

    try {
        if ($params === []) {
            $stmt = $pdo->query($sql);
        } else {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }
    } catch (PDOException $e) {
        db_last_statement(false, true);
        db_log_error($e, $sql);
        // A dropped link counts against the breaker; ordinary SQL errors do not. Never retried here.
        if (db_is_transient_error($e)) {
            db_circuit_breaker()->recordFailure();
        }
        return false;
    }

    db_last_statement($stmt, true);
    return $stmt;
}

/**
 * Executes a statement and returns the number of affected rows (INSERT/UPDATE/DELETE).
 *
 * @param array<int|string, mixed> $params
 */
function db_execute(string $sql, array $params = []): int|false
{
    $stmt = db_query($sql, $params);
    return $stmt === false ? false : $stmt->rowCount();
}

/**
 * @return list<array<string, mixed>>
 */
function db_fetch_all(PDOStatement|false|null $result): array
{
    if (!$result instanceof PDOStatement) {
        return [];
    }
    return $result->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Replacement for mysql_fetch_assoc(): returns the next row or null.
 *
 * @return array<string, mixed>|null
 */
function db_fetch_one(PDOStatement|false|null $result): ?array
{
    if (!$result instanceof PDOStatement) {
        return null;
    }
    $row = $result->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Replacement for mysql_num_rows(). Reliable for SELECT with pdo_mysql because
 * results are buffered by default (PDO::MYSQL_ATTR_USE_BUFFERED_QUERY).
 */
function db_num_rows(PDOStatement|false|null $result): int
{
    return $result instanceof PDOStatement ? $result->rowCount() : 0;
}

/**
 * @deprecated Transitional only. Use parameter binding via db_query($sql, $params).
 *
 * Escapes a value for embedding inside an already-quoted SQL string literal,
 * matching the legacy mysql_real_escape_string() contract (no surrounding quotes).
 */
function db_escape(string|int|float|null $value): string
{
    $quoted = db_connect()->quote((string) $value);
    // PDO::quote() wraps the value in single quotes; strip them to keep the legacy contract.
    return substr($quoted, 1, -1);
}

function db_last_insert_id(): int
{
    return (int) db_connect()->lastInsertId();
}

function db_affected_rows(): int
{
    $stmt = db_last_statement();
    return $stmt instanceof PDOStatement ? $stmt->rowCount() : -1;
}

function db_begin(): void
{
    db_connect()->beginTransaction();
}

function db_commit(): void
{
    db_connect()->commit();
}

function db_rollback(): void
{
    $pdo = db_connect();
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

/**
 * Runs $work inside a transaction; commits on success, rolls back and rethrows on failure.
 *
 * @template T
 * @param callable(PDO): T $work
 * @return T
 */
function db_transaction(callable $work): mixed
{
    $pdo = db_connect();
    $pdo->beginTransaction();

    try {
        $result = $work($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Logs a query failure without leaking PII/PCI data.
 *
 * The driver message is not logged (MySQL echoes values, e.g. "Duplicate entry 'S1234567A'"),
 * and literals in the SQL are masked because legacy callers still concatenate values.
 */
function db_log_error(PDOException $e, string $sql): void
{
    $driverCode = $e->errorInfo[1] ?? 'n/a';
    $masked = preg_replace(
        ["/'(?:[^'\\\\]|\\\\.)*'/s", '/"(?:[^"\\\\]|\\\\.)*"/s', '/\b\d+(?:\.\d+)?\b/'],
        '?',
        $sql
    ) ?? '[unparseable SQL]';

    error_log(sprintf(
        '[DB ERROR] SQLSTATE %s (driver %s) | SQL: %s',
        (string) $e->getCode(),
        (string) $driverCode,
        substr(preg_replace('/\s+/', ' ', $masked) ?? $masked, 0, 500)
    ));
}
