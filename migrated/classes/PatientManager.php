<?php

declare(strict_types=1);

/**
 * PatientManager — PHP 8.3 / PDO.
 *
 * Migrated from the PHP 5.6 legacy class:
 *  - PHP 4-style constructor PatientManager() -> __construct() with constructor promotion (PHP 8.0)
 *  - `var $tenant_id` -> typed, readonly property (PHP 8.1)
 *  - dynamic $this->last_query (deprecated 8.2) -> declared `private ?string $lastQuery`
 *  - each() loop (removed 8.0) -> foreach
 *  - mysql_num_rows()/mysql_fetch_assoc() (removed 7.0) -> db_fetch_one()
 *  - string-built SQL + db_escape() -> server-side prepared statements (ATTR_EMULATE_PREPARES=false)
 *
 * Tenant isolation (MED-101): every query is scoped with `tenant_id = ?` taken ONLY from the
 * constructor, never from request data, and every OR group is parenthesised.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

final class PatientManager
{
    /** Last SQL text executed by searchPatients() — placeholders only, never bound values/PII. */
    private ?string $lastQuery = null;

    public function __construct(private readonly int $tenantId)
    {
        // Fail closed: current_tenant_id() returns 0 when the session has no tenant.
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('A valid tenant id is required.');
        }
    }

    public function getTenantId(): int
    {
        return $this->tenantId;
    }

    public function getLastQuery(): ?string
    {
        return $this->lastQuery;
    }

    /**
     * Search patients by keyword (first name / last name partial, or exact MRN) and optional status.
     *
     * '' / '0' / null status means "all statuses" (MED-101 business rule, strict comparison).
     *
     * @return list<array<string, mixed>>
     */
    public function searchPatients(?string $keyword = '', ?string $status = ''): array
    {
        $keyword = $keyword ?? '';
        $status  = $status ?? '';

        $sql = 'SELECT id, tenant_id, mrn, first_name, last_name, dob, gender, phone, email, insurance_provider, status '
             . 'FROM patients WHERE tenant_id = ?';
        $params = [$this->tenantId];

        if ($keyword !== '') {
            // MED-101: OR conditions stay inside the tenant_id filter.
            $sql .= ' AND (first_name LIKE ? OR last_name LIKE ? OR mrn = ?)';
            $like = '%' . $keyword . '%';
            array_push($params, $like, $like, $keyword);
        }

        if ($status !== '' && $status !== '0') {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }

        $sql .= ' ORDER BY last_name ASC, first_name ASC';

        $this->lastQuery = $sql;

        $rows = db_fetch_all(db_query($sql, $params));

        $formatted = [];
        foreach ($rows as $patient) {
            $patient['full_name'] = $patient['first_name'] . ' ' . $patient['last_name'];
            $formatted[] = $patient;
        }

        return $formatted;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPatientById(int $patientId): ?array
    {
        $stmt = db_query(
            'SELECT * FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1',
            [$patientId, $this->tenantId]
        );

        return db_fetch_one($stmt);
    }

    /**
     * @param array<string, mixed> $data Raw form input (e.g. $_POST). tenant_id in $data is ignored.
     * @return array{id: int}|array{error: string}
     */
    public function createPatient(array $data): array
    {
        $mrn        = sanitize_input(self::field($data, 'mrn'));
        $first_name = sanitize_input(self::field($data, 'first_name'));
        $last_name  = sanitize_input(self::field($data, 'last_name'));
        $dob        = self::dateOrNull(self::field($data, 'dob'));   // column is DATE NULL
        $gender     = self::gender(self::field($data, 'gender'));    // column is ENUM('M','F','O') NOT NULL
        $national_id = sanitize_input(self::field($data, 'national_id'));
        $phone      = sanitize_input(self::field($data, 'phone'));
        $email      = sanitize_input(self::field($data, 'email'));
        $address    = sanitize_input(self::field($data, 'address'));
        $insurance  = sanitize_input(self::field($data, 'insurance_provider'));
        $policy_no  = sanitize_input(self::field($data, 'insurance_policy_no'));

        if ($email !== '' && !validate_email_legacy($email)) {
            return ['error' => 'Invalid email format'];
        }
        if ($phone !== '' && !validate_phone_legacy($phone)) {
            return ['error' => 'Invalid phone format'];
        }

        $sql = 'INSERT INTO patients '
             . '(tenant_id, mrn, first_name, last_name, dob, gender, national_id, phone, email, address, insurance_provider, insurance_policy_no, status) '
             . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')";

        $stmt = db_query($sql, [
            $this->tenantId, $mrn, $first_name, $last_name, $dob, $gender,
            $national_id, $phone, $email, $address, $insurance, $policy_no,
        ]);

        if ($stmt !== false) {
            $new_id = db_last_insert_id();
            // PII: log identifiers only — never the submitted payload (national_id, address, phone, email).
            log_crm_event('info', 'Patient created', ['patient_id' => $new_id, 'tenant_id' => $this->tenantId]);
            return ['id' => $new_id];
        }
        return ['error' => 'Failed to create patient'];
    }

    /**
     * Reads a scalar form field as a string. Missing keys and non-scalar values (e.g. `mrn[]=x`)
     * become null instead of raising "Undefined array key" warnings or TypeErrors.
     *
     * @param array<string, mixed> $data
     */
    private static function field(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * A real calendar date in Y-m-d form, otherwise null.
     *
     * Previously any non-empty string was bound as-is. Under the legacy non-strict sql_mode
     * (config/db.php) MariaDB silently stores an invalid value as '0000-00-00'; once sql_mode is
     * tightened (STRICT_TRANS_TABLES, MariaDB's default) the INSERT fails instead.
     */
    private static function dateOrNull(?string $value): ?string
    {
        $value = trim($value ?? '');
        if ($value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return ($date !== false && $date->format('Y-m-d') === $value) ? $value : null;
    }

    /**
     * Normalises gender to the ENUM('M','F','O') domain; anything else becomes the column default 'O'.
     *
     * Previously a missing value was bound as '' — which non-strict MariaDB stores as the invalid
     * ENUM index 0 (displayed as '') and strict mode rejects outright.
     */
    private static function gender(?string $value): string
    {
        $value = strtoupper(trim($value ?? ''));
        return in_array($value, ['M', 'F', 'O'], true) ? $value : 'O';
    }
}
