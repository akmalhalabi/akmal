# MED-102 — Fixing Output

**Ticket:** `tickets/MED-102_change_request_appointment_reminder.md`
**Scope agreed:** Security bug fix only (cross-tenant validation on scheduling). The summary bar
(business requirement 1–3) is **not built**. It depends on open questions the business has to answer first. See section 6.
**Status:** Code changed. **Not executed or tested**. Verification steps are listed below for the developer to run.

---

## 1. Files reviewed

| File | Role in MED-102 | Changed? |
|------|-----------------|----------|
| `public/appointments.php` | Schedule handler (`POST action=schedule`) and appointment list | **Yes** |
| `includes/auth.php:45-47` | `current_tenant_id()` returns `(int)$_SESSION['tenant_id']` | No |
| `config/db.php` | `db_query()` / `db_fetch_all()` wrappers used by the fix | No |
| `public/patients.php`, `public/billing.php`, `public/reports.php` | Not involved in scheduling | No |

---

## 2. Confirmed finding

### Cross-tenant IDs accepted when scheduling (`public/appointments.php`, before: lines 23–26)

**Cause:** The handler cast `patient_id` and `doctor_id` to `int` and inserted them straight into
`appointments` with the session's `tenant_id`. It never checked that the patient or doctor belongs to
that tenant. A user at Sunrise Family Clinic (`tenant_id = 1`) could post `patient_id=5` (Liam Chua,
tenant 2) or `doctor_id=5` (Dr. Priya Patel, tenant 2). That would create a tenant-1 appointment pointing at
another clinic's patient or doctor.

The appointment list query joins `patients` and `users` by ID only (lines 47–51). So such a row would
then show the other clinic's patient name and MRN on Sunrise's screen, which is a PII leak.

**Fix:** Before the `INSERT`, look up the patient in `patients` and the doctor in `users`, both scoped
to the logged-in `tenant_id`. If either is missing, refuse to schedule and show an error notice.
The `INSERT` itself is unchanged.

---

## 3. Diff

```diff
--- a/training/public/appointments.php
+++ b/training/public/appointments.php
@@ -20,15 +20,26 @@ if ($_SERVER['REQUEST_METHOD'] == 'POST' && $_POST['action'] == 'schedule') {
     $complaint   = db_escape(sanitize_input($_POST['chief_complaint']));
     $fee         = (float)$_POST['consultation_fee'];
 
-    // Note: Missing check that $patient_id and $doctor_id belong to $tenant_id!
-    $sql = "INSERT INTO appointments "
-         . "(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) "
-         . "VALUES ($tenant_id, $patient_id, $doctor_id, '$appt_date', '$visit_type', 'scheduled', '$complaint', $fee)";
+    // MED-102 FIX: patient_id and doctor_id must both belong to the logged-in tenant.
+    $patient_ok = db_fetch_all(db_query(
+        "SELECT id FROM patients WHERE id = $patient_id AND tenant_id = $tenant_id LIMIT 1"
+    ));
+    $doctor_ok = db_fetch_all(db_query(
+        "SELECT id FROM users WHERE id = $doctor_id AND tenant_id = $tenant_id LIMIT 1"
+    ));
 
-    if (db_query($sql)) {
-        $notice = 'Appointment scheduled.';
+    if (count($patient_ok) != 1 || count($doctor_ok) != 1) {
+        $notice = 'Could not schedule appointment: invalid patient or doctor.';
     } else {
-        $notice = 'Could not schedule appointment.';
+        $sql = "INSERT INTO appointments "
+             . "(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) "
+             . "VALUES ($tenant_id, $patient_id, $doctor_id, '$appt_date', '$visit_type', 'scheduled', '$complaint', $fee)";
+
+        if (db_query($sql)) {
+            $notice = 'Appointment scheduled.';
+        } else {
+            $notice = 'Could not schedule appointment.';
+        }
     }
 }
```

### Notes on the fix
- **SQL injection:** the new queries interpolate only integers. `$patient_id` and `$doctor_id` are
  cast with `(int)` at lines 16–17, and `$tenant_id` comes from `current_tenant_id()`, which returns
  `(int)` (`includes/auth.php:46`).
- **Existing style kept:** the fix uses the existing `db.php` wrapper, not PDO. Moving to PDO is
  migration work, and the ticket lists it as an open question.
- **`db_fetch_all()` returns `[]` on query failure**, so a DB error also blocks the insert (fails closed).
- **Error message:** it doesn't say whether the patient or the doctor failed. That avoids revealing which
  IDs exist in other tenants.

---

## 4. Expected results (from `database/seed.sql`)

Logged in as `admin_sunrise` (`tenant_id = 1`), `POST appointments.php` with `action=schedule`:

| `patient_id` | `doctor_id` | Before | After (expected) |
|--------------|-------------|--------|------------------|
| 1 (Daniel Chua, T1) | 2 (Dr. Kevin Lim, T1) | Scheduled | Scheduled |
| 5 (Liam Chua, **T2**) | 2 (T1) | Scheduled (leak) | Rejected: "invalid patient or doctor" |
| 1 (T1) | 5 (Dr. Priya Patel, **T2**) | Scheduled (leak) | Rejected |
| 999 (doesn't exist) | 2 (T1) | Scheduled (orphan row) | Rejected |

---

## 5. Verification to run (not done)

The code has **not** been run, linted or tested.

1. `php -l public/appointments.php` on the PHP 5.6 container.
2. Log in as `admin_sunrise` and submit each row of the table in section 4, for example with `curl` or a
   small HTML form, since the page has no scheduling form.
3. Check that no new rows with tenant-2 `patient_id`/`doctor_id` appear in `appointments` for `tenant_id = 1`.
4. Add regression tests for the cross-tenant rejection.

---

## 6. Not done: summary bar (needs business answers)

Business requirements 1–3 (scheduled count, projected consultation fees, `follow_up` quick filter)
are new features. They were left out on purpose. The ticket's own open questions affect how they would be built:

1. Should `cancelled` / `no_show` appointments be excluded from the projected fee summary?
   (If the summary counts only `status = 'scheduled'`, they are excluded automatically. Confirm this is the intent.)
2. Should doctors see only their own appointments, or all clinic appointments?
3. Should this be built with PDO now, or stay on `db.php` until the migration?

Additional question raised by this fix:

4. Should `doctor_id` also be restricted to `users.role = 'doctor'`? The fix currently accepts any user
   in the same tenant (for example a receptionist), because the ticket asks only for a tenant check.

---

## 7. Out of scope (noticed, not changed)

| Location | Issue | Belongs to |
|----------|-------|------------|
| `public/appointments.php:15` | `$_POST['action']` read without `isset()` → warning on PHP 8 for requests without it | PHP 8 compatibility / MED-105 |
| `public/appointments.php:47-51` | List query joins `patients` / `users` by ID only, so rows inserted before this fix with cross-tenant IDs still display the other clinic's data. A data clean-up query may be needed | Follow-up / data audit |
| `public/appointments.php:18-20` | `appointment_date` and `visit_type` aren't validated (format / allowed values) | Follow-up |
| `public/appointments.php` | Uses `mysql_*` via `db.php` (removed in PHP 7) | PHP 8 migration |
