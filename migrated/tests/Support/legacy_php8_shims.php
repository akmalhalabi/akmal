<?php

declare(strict_types=1);

/**
 * TEST-ONLY compatibility shims.
 *
 * The production code under test still calls APIs removed from PHP 8
 * (mysql_* removed in 7.0, each() removed in 8.0). These shims let the characterisation /
 * regression tests exercise that code unchanged on PHP 8.3, so the tests can guard the
 * upcoming PDO migration. They must NEVER be loaded by the application itself.
 */

if (!function_exists('mysql_connect')) {
    mysqli_report(MYSQLI_REPORT_OFF); // Legacy mysql_* returned false instead of throwing.

    function mysql_connect(string $server, string $username, string $password): mysqli|false
    {
        $port = 3306;
        if (str_contains($server, ':')) {
            [$server, $p] = explode(':', $server, 2);
            $port = (int) $p;
        }
        $conn = mysqli_init();
        if ($conn === false) {
            return false;
        }
        $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        if (!@$conn->real_connect($server, $username, $password, null, $port)) {
            $GLOBALS['__legacy_mysql_connect_error'] = mysqli_connect_error();
            return false;
        }
        $GLOBALS['__legacy_mysql_link'] = $conn;
        return $conn;
    }

    function __legacy_mysql_link(?mysqli $link): mysqli
    {
        $link ??= $GLOBALS['__legacy_mysql_link'] ?? null;
        if (!$link instanceof mysqli) {
            throw new RuntimeException('No legacy mysql link available.');
        }
        return $link;
    }

    function mysql_select_db(string $db, ?mysqli $link = null): bool
    {
        return __legacy_mysql_link($link)->select_db($db);
    }

    function mysql_query(string $sql, ?mysqli $link = null): mysqli_result|bool
    {
        return __legacy_mysql_link($link)->query($sql);
    }

    function mysql_error(?mysqli $link = null): string
    {
        if ($link === null && !isset($GLOBALS['__legacy_mysql_link'])) {
            return (string) ($GLOBALS['__legacy_mysql_connect_error'] ?? '');
        }
        return __legacy_mysql_link($link)->error;
    }

    function mysql_fetch_assoc(mysqli_result $result): array|false
    {
        return $result->fetch_assoc() ?? false;
    }

    function mysql_num_rows(mysqli_result $result): int
    {
        return (int) $result->num_rows;
    }

    function mysql_real_escape_string(mixed $value, ?mysqli $link = null): string
    {
        return __legacy_mysql_link($link)->real_escape_string((string) $value);
    }

    function mysql_insert_id(?mysqli $link = null): int
    {
        return (int) __legacy_mysql_link($link)->insert_id;
    }

    function mysql_affected_rows(?mysqli $link = null): int
    {
        return (int) __legacy_mysql_link($link)->affected_rows;
    }
}

if (!function_exists('each')) {
    /** Faithful each(): returns [1, 'value', 0, 'key'] and advances the pointer; false at the end. */
    function each(array &$array): array|false
    {
        $key = key($array);
        if ($key === null) {
            return false;
        }
        $value = current($array);
        next($array);
        return [1 => $value, 'value' => $value, 0 => $key, 'key' => $key];
    }
}
