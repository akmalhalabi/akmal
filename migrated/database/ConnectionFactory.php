<?php

declare(strict_types=1);

/**
 * MedCare CRM - PDO connection factory (PHP 8.3, MySQL 5.7 / MariaDB).
 *
 * Builds a PDO handle with the project's mandatory options (CLAUDE.md rule 3):
 *   - PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION
 *   - PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
 *   - PDO::ATTR_EMULATE_PREPARES   => false   (real server-side prepared statements)
 *   - charset=utf8mb4 in the DSN
 *
 * Mirrors config/db.php::db_connect() (same options, same "host:port" handling) so a connection
 * made here behaves exactly like the one the application uses. config/db.php is intentionally NOT
 * refactored onto this class yet: that is a structural change and belongs in its own commit.
 *
 * Errors never expose the driver message (it can contain host and user names): callers only ever
 * see the SQLSTATE (CLAUDE.md rule 2).
 */
final class ConnectionFactory
{
    private const DEFAULT_PORT = 3306;

    /**
     * @param array<int, mixed> $extraOptions Merged over the mandatory options (mandatory ones win).
     */
    public static function create(
        string $host,
        string $port,
        string $user,
        #[\SensitiveParameter] string $password,
        string $database,
        int $connectTimeoutSeconds = 5,
        array $extraOptions = [],
    ): PDO {
        if ($host === '' || $database === '') {
            throw new InvalidArgumentException('Database host and name must be configured.');
        }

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
            $port !== '' ? (int) $port : self::DEFAULT_PORT,
            $database,
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            // mysql_* always returned strings; keep parity with config/db.php.
            PDO::ATTR_STRINGIFY_FETCHES  => true,
            PDO::ATTR_TIMEOUT            => $connectTimeoutSeconds,
        ];

        try {
            // `+` keeps the mandatory options when $extraOptions tries to override them.
            return new PDO($dsn, $user, $password, $options + $extraOptions);
        } catch (PDOException $e) {
            throw new RuntimeException(
                'Database connection failed (SQLSTATE ' . (string) $e->getCode() . ').',
                0,
                $e,
            );
        }
    }

    /**
     * Builds a connection from DB_* environment variables (as set by docker-compose / .env).
     *
     * $databaseName overrides DB_NAME, e.g. to target DB_NAME_MIGRATED or TEST_DB_NAME.
     */
    public static function fromEnvironment(?string $databaseName = null, int $connectTimeoutSeconds = 5): PDO
    {
        return self::create(
            self::env('DB_HOST'),
            self::env('DB_PORT'),
            self::env('DB_USER'),
            self::env('DB_PASS'),
            $databaseName ?? self::env('DB_NAME'),
            $connectTimeoutSeconds,
        );
    }

    private static function env(string $key): string
    {
        $value = getenv($key);
        return $value === false ? '' : trim($value);
    }
}
