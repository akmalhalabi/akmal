<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * MED-101 regression tests for PatientManager::searchPatients().
 *
 * Isolation strategy
 * ------------------
 * Connects with the trainee credentials in .env to DB_NAME_MIGRATED (or TEST_DB_NAME), then creates
 * TEMPORARY `tenants`/`patients` tables on the SAME connection that db_connect() returns. Temporary
 * tables shadow the real ones for that session only, so:
 *   - the shared medcare_php8_XX data is never read or modified;
 *   - nothing is left behind (temporary tables vanish when the connection closes);
 *   - fixtures reproduce the standard medcare_php8_XX seed (database/seed_php8_tables.sql).
 *
 * PII: national_id / address / phone / email are left NULL in fixtures, and assertions compare MRN
 * lists only, so a failure diff can never print personal data (CLAUDE.md rule 2).
 */
final class PatientSearchRegressionTest extends TestCase
{
    private static ?string $skipReason = null;
    private static ?PDO $conn = null;

    public static function setUpBeforeClass(): void
    {
        // Preflight: db_connect() calls die() on failure, which would kill the whole PHPUnit run.
        $host = (string) getenv('DB_HOST');
        $name = (string) getenv('DB_NAME');
        if ($host === '' || $name === '') {
            self::$skipReason = 'DB_HOST / DB_NAME_MIGRATED not configured in .env';
            return;
        }
        $probe = mysqli_init();
        $probe->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        if (!@$probe->real_connect($host, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), $name, (int) (getenv('DB_PORT') ?: 3306))) {
            self::$skipReason = 'Test database unreachable: ' . mysqli_connect_error();
            return;
        }
        $probe->close();

        require_once dirname(__DIR__) . '/classes/PatientManager.php';
        self::$conn = db_connect(); // Same handle searchPatients() will use.
    }

    protected function setUp(): void
    {
        if (self::$skipReason !== null) {
            $this->markTestSkipped(self::$skipReason);
        }
        $this->loadFixtures();
    }

    private function exec(string $sql): void
    {
        self::$conn->exec($sql); // ERRMODE_EXCEPTION: throws PDOException on failure.
    }

    private function loadFixtures(): void
    {
        $this->exec('DROP TEMPORARY TABLE IF EXISTS patients');
        $this->exec('DROP TEMPORARY TABLE IF EXISTS tenants');

        $this->exec(<<<'SQL'
            CREATE TEMPORARY TABLE tenants (
              id INT NOT NULL,
              clinic_code VARCHAR(32) NOT NULL,
              clinic_name VARCHAR(150) NOT NULL,
              PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // Mirrors database/schema_php8_tables.sql `patients` (FK omitted: temp tables cannot hold one).
        $this->exec(<<<'SQL'
            CREATE TEMPORARY TABLE patients (
              id INT NOT NULL AUTO_INCREMENT,
              tenant_id INT NOT NULL,
              mrn VARCHAR(32) NOT NULL,
              first_name VARCHAR(80) NOT NULL,
              last_name VARCHAR(80) NOT NULL,
              dob DATE DEFAULT NULL,
              gender ENUM('M','F','O') NOT NULL DEFAULT 'O',
              national_id VARCHAR(32) DEFAULT NULL,
              phone VARCHAR(32) DEFAULT NULL,
              email VARCHAR(150) DEFAULT NULL,
              address TEXT,
              insurance_provider VARCHAR(100) DEFAULT NULL,
              insurance_policy_no VARCHAR(64) DEFAULT NULL,
              status ENUM('active','inactive','pending','archived') NOT NULL DEFAULT 'active',
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              UNIQUE KEY uq_tenant_mrn (tenant_id, mrn),
              KEY idx_patients_tenant_status (tenant_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->exec("INSERT INTO tenants (id, clinic_code, clinic_name) VALUES
            (1, 'SUNRISE-01', 'Sunrise Family Clinic'),
            (2, 'HARBOR-02',  'Harborview Medical Centre')");

        // Same ids / tenants / MRNs / names / statuses as seed_php8_tables.sql; PII columns NULL.
        $this->exec("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, gender, status) VALUES
            (1, 1, 'MRN-1001', 'Daniel',  'Chua',  'M', 'active'),
            (2, 1, 'MRN-1002', 'Siti',    'Nadia', 'F', 'active'),
            (3, 1, 'MRN-1003', 'Raymond', 'Koh',   'M', 'pending'),
            (4, 1, 'MRN-1004', 'Grace',   'Wong',  'F', 'inactive'),
            (5, 2, 'MRN-2001', 'Liam',    'Chua',  'M', 'active'),
            (6, 2, 'MRN-2002', 'Farah',   'Aziz',  'F', 'pending')");
    }

    private function managerFor(int $tenantId): PatientManager
    {
        return new PatientManager($tenantId);
    }

    /** @return list<string> */
    private function mrns(int $tenantId, mixed $keyword = '', mixed $status = ''): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['mrn'],
            $this->managerFor($tenantId)->searchPatients($keyword, $status),
        );
    }

    /** @return list<string> tenant ids of every row returned */
    private function tenantIds(int $tenantId, mixed $keyword, mixed $status): array
    {
        return array_values(array_unique(array_map(
            static fn (array $row): string => (string) $row['tenant_id'],
            $this->managerFor($tenantId)->searchPatients($keyword, $status),
        )));
    }

    // --- Acceptance criteria from tickets/MED-101 -------------------------------------------------

    public function testSearchingChuaAsSunriseReturnsOnlyItsOwnPatient(): void
    {
        $this->assertSame(['MRN-1001'], $this->mrns(1, 'Chua'));
    }

    public function testPendingFilterAsSunriseReturnsOnlyRaymondKoh(): void
    {
        // MRN-2002 (tenant 2) is also pending, so this checks isolation as well as filtering.
        $this->assertSame(['MRN-1003'], $this->mrns(1, '', 'pending'));
    }

    /** @return array<string, array{0: mixed}> */
    public static function allStatusesProvider(): array
    {
        return [
            "empty string ''"    => [''],
            "legacy bookmark '0'" => ['0'],
            'null'               => [null],
        ];
    }

    #[DataProvider('allStatusesProvider')]
    public function testEmptyOrZeroStatusReturnsAllStatusesForCurrentTenant(mixed $status): void
    {
        // ORDER BY last_name, first_name: Chua, Koh, Nadia, Wong.
        $this->assertSame(['MRN-1001', 'MRN-1003', 'MRN-1002', 'MRN-1004'], $this->mrns(1, '', $status));
    }

    // --- Additional isolation guards -------------------------------------------------------------

    public function testSearchingChuaAsHarborviewReturnsOnlyItsOwnPatient(): void
    {
        $this->assertSame(['MRN-2001'], $this->mrns(2, 'Chua'));
    }

    public function testOtherTenantsMrnIsNotFoundByExactMrnSearch(): void
    {
        $this->assertSame([], $this->mrns(1, 'MRN-2001'));
    }

    public function testActiveFilterAsSunriseDoesNotIncludeOtherTenants(): void
    {
        $this->assertSame(['MRN-1001', 'MRN-1002'], $this->mrns(1, '', 'active'));
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function keywordStatusMatrixProvider(): array
    {
        return [
            'last name shared across tenants' => ['Chua', ''],
            'last name + active'              => ['Chua', 'active'],
            'last name + pending'             => ['Chua', 'pending'],
            'other tenant first name'         => ['Liam', ''],
            'other tenant MRN'                => ['MRN-2002', '0'],
            'partial match on many'           => ['a', ''],
            'SQL injection attempt'           => ["x' OR '1'='1", ''],
            'injection via status'            => ['', "pending' OR '1'='1"],
        ];
    }

    #[DataProvider('keywordStatusMatrixProvider')]
    public function testSunriseNeverReceivesAnotherTenantsRows(string $keyword, mixed $status): void
    {
        $tenantIds = $this->tenantIds(1, $keyword, $status);

        $this->assertSame([], array_values(array_diff($tenantIds, ['1'])), 'Rows from another tenant leaked');
    }

    public function testGeneratedSqlKeepsOrConditionsInsideTenantScope(): void
    {
        $manager = $this->managerFor(1);
        $manager->searchPatients('Chua', '');

        $this->assertMatchesRegularExpression(
            '/WHERE tenant_id = \? AND \(first_name LIKE \? OR last_name LIKE \? OR mrn = \?\)/',
            (string) $manager->getLastQuery(),
        );
    }
}
