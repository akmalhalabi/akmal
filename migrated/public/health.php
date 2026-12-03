<?php

declare(strict_types=1);

/**
 * MedCare CRM - container health probe (used by the docker-compose healthcheck).
 *
 *   200 {"status":"ok","database":"closed"}          database reachable
 *   503 {"status":"unavailable","database":"open"}   circuit open, or database unreachable
 *
 * Unauthenticated by design, so it reveals nothing beyond the breaker state: no host, database
 * name, SQLSTATE, driver message or version. It runs `SELECT 1` only - no tenant data is read.
 *
 * Connecting goes through the same circuit breaker as the application. While the circuit is open
 * this returns 503 instantly without touching the database; once the open period has elapsed the
 * health check can act as the half-open probe, so the circuit recovers even with no user traffic.
 */

require_once __DIR__ . '/../config/db.php';

ini_set('display_errors', '0');
header('Content-Type: application/json');
header('Cache-Control: no-store');

$healthy = false;
try {
    $healthy = db_connect()->query('SELECT 1')->fetchColumn() !== false;
} catch (Throwable) {
    // Details are already logged (without PII) by config/db.php.
}

http_response_code($healthy ? 200 : 503);
echo json_encode([
    'status'   => $healthy ? 'ok' : 'unavailable',
    'database' => db_circuit_breaker()->state(),
]), "\n";
