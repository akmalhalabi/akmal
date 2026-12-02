<?php

declare(strict_types=1);

/**
 * MedCare CRM - Appointments Page (PHP 8.3, PDO)
 * Used in Module 3 Change Request (MED-102): Follow-up scheduling & consultation fee summary.
 *
 * PHP 5.6 -> 8.3 migration:
 *  - string-built SQL + db_escape() -> server-side prepared statements (CLAUDE.md rule 3)
 *  - undefined $_POST/$_GET keys ("Undefined array key" warnings) -> ?? with type checks
 *  - non-string request input (e.g. visit_type[]=x) rejected instead of TypeError
 *  - appointment_date / visit_type / status validated against the DATETIME / ENUM columns, so
 *    invalid input is refused here instead of silently coerced ('0000-00-00 00:00:00', '') by
 *    the non-strict sql_mode in config/db.php, or rejected once that mode is tightened
 *  - number_format() on PDO's stringified DECIMAL -> explicit (float) (TypeError under strict_types)
 *  - joins to patients/users scoped to the appointment's tenant (CLAUDE.md rule 1)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

const APPOINTMENT_VISIT_TYPES = ['consultation', 'follow_up', 'lab_review', 'vaccination'];
const APPOINTMENT_STATUSES    = ['scheduled', 'completed', 'cancelled', 'no_show'];

/** Escape for HTML; null (nullable DB columns) renders as ''. */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/** String request value, or '' when missing / not a string (e.g. field[]=x). */
function request_string(array $source, string $key): string
{
    $value = $source[$key] ?? null;
    return is_string($value) ? trim($value) : '';
}

/** Positive integer id, or 0. */
function request_id(array $source, string $key): int
{
    $id = filter_var(request_string($source, $key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $id === false ? 0 : $id;
}

/**
 * Normalises an HTML datetime-local value ("2026-12-02T09:30") or SQL-style datetime to
 * 'Y-m-d H:i:s'. Returns null for anything that is not a real calendar date/time.
 */
function appointment_datetime(string $value): ?string
{
    foreach (['!Y-m-d\TH:i', '!Y-m-d\TH:i:s', '!Y-m-d H:i', '!Y-m-d H:i:s'] as $format) {
        $dt = DateTimeImmutable::createFromFormat($format, $value);
        if ($dt !== false && $dt->format(substr($format, 1)) === $value) {
            return $dt->format('Y-m-d H:i:s');
        }
    }
    return null;
}

require_login();
$tenant_id = current_tenant_id();
$notice    = '';

$is_post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if ($is_post && request_string($_POST, 'action') === 'schedule') {
    $patient_id = request_id($_POST, 'patient_id');
    $doctor_id  = request_id($_POST, 'doctor_id');
    $appt_date  = appointment_datetime(request_string($_POST, 'appointment_date'));
    $visit_type = request_string($_POST, 'visit_type');
    $complaint  = sanitize_input(request_string($_POST, 'chief_complaint'));
    $fee_raw    = request_string($_POST, 'consultation_fee');
    $fee        = is_numeric($fee_raw) ? round((float) $fee_raw, 2) : 0.0;

    if ($appt_date === null) {
        $notice = 'Could not schedule appointment: invalid date/time.';
    } elseif (!in_array($visit_type, APPOINTMENT_VISIT_TYPES, true)) {
        $notice = 'Could not schedule appointment: invalid visit type.';
    } elseif (preg_match('/\A.{0,255}\z/us', $complaint) !== 1) {
        // chief_complaint is VARCHAR(255); also rejects invalid UTF-8.
        $notice = 'Could not schedule appointment: chief complaint must be at most 255 characters.';
    } elseif (($fee_raw !== '' && !is_numeric($fee_raw)) || $fee < 0 || $fee > 99999999.99) {
        // consultation_fee is DECIMAL(10,2) NOT NULL; empty means 0.00 as before.
        $notice = 'Could not schedule appointment: invalid consultation fee.';
    } else {
        // MED-102 FIX: patient_id and doctor_id must both belong to the logged-in tenant.
        $patient_ok = db_fetch_one(db_query(
            'SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1',
            [$patient_id, $tenant_id]
        ));
        $doctor_ok = db_fetch_one(db_query(
            'SELECT id FROM users WHERE id = ? AND tenant_id = ? LIMIT 1',
            [$doctor_id, $tenant_id]
        ));

        if ($patient_ok === null || $doctor_ok === null) {
            $notice = 'Could not schedule appointment: invalid patient or doctor.';
        } else {
            // Single-table write: no transaction needed.
            $stmt = db_query(
                'INSERT INTO appointments '
                . '(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) '
                . "VALUES (?, ?, ?, ?, ?, 'scheduled', ?, ?)",
                [$tenant_id, $patient_id, $doctor_id, $appt_date, $visit_type, $complaint, number_format($fee, 2, '.', '')]
            );

            $notice = $stmt !== false ? 'Appointment scheduled.' : 'Could not schedule appointment.';
        }
    }
}

// Unknown status values mean "all statuses" (legacy behaviour returned no rows for them).
$filter_status = request_string($_GET, 'status');
if (!in_array($filter_status, APPOINTMENT_STATUSES, true)) {
    $filter_status = '';
}

$sql = 'SELECT a.*, p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
     . 'FROM appointments a '
     . 'JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id '
     . 'JOIN users u ON u.id = a.doctor_id AND u.tenant_id = a.tenant_id '
     . 'WHERE a.tenant_id = ?';
$params = [$tenant_id];

if ($filter_status !== '') {
    $sql .= ' AND a.status = ?';
    $params[] = $filter_status;
}
$sql .= ' ORDER BY a.appointment_date DESC';

$appointments = db_fetch_all(db_query($sql, $params));
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Appointments - <?php echo e(APP_NAME); ?></title>
</head>
<body>
    <h1>Appointments (Clinic Tenant #<?php echo $tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="billing.php">Billing</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice !== ''): ?>
        <p><strong><?php echo e($notice); ?></strong></p>
    <?php endif; ?>

    <table border="1" cellpadding="6">
        <tr>
            <th>Date</th>
            <th>MRN</th>
            <th>Patient</th>
            <th>Doctor</th>
            <th>Type</th>
            <th>Fee</th>
            <th>Status</th>
        </tr>
        <?php foreach ($appointments as $a): ?>
        <tr>
            <td><?php echo e($a['appointment_date']); ?></td>
            <td><?php echo e($a['mrn']); ?></td>
            <td><?php echo e($a['first_name'] . ' ' . $a['last_name']); ?></td>
            <td><?php echo e($a['doctor_name']); ?></td>
            <td><?php echo e($a['visit_type']); ?></td>
            <td>$<?php echo number_format((float) $a['consultation_fee'], 2); ?></td>
            <td><?php echo e($a['status']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
