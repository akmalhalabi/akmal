# MED-101 — Fixing Output

**Ticket:** `tickets/MED-101_bug_patient_search_tenant_leak.md`
**Scope:** Bug fix only. No new logic, no refactoring, no PHP 8 compatibility clean-up.
**Status:** Code changed. **Not executed or tested** — verification steps are listed below for the developer to run.

---

## 1. Files reviewed

| File | Role in MED-101 | Changed? |
|------|-----------------|----------|
| `public/patients.php` | Entry point. Reads `$_GET['q']` / `$_GET['status']` (lines 30–31) and calls `PatientManager::searchPatients()` (line 33) | No |
| `classes/PatientManager.php` | Builds the search SQL. **Both bugs are here** | **Yes** |
| `public/appointments.php` | Not part of patient search | No |
| `public/billing.php` | Not part of patient search | No |
| `public/reports.php` | Not part of patient search | No |

The request flows `public/patients.php:33` → `classes/PatientManager.php:searchPatients()` → `db_query()`.
`patients.php` only passes the values through, so the fix goes in `PatientManager.php`.

---

## 2. Confirmed findings

### Bug 1 — Cross-tenant leak (`classes/PatientManager.php:38`)

**Cause:** The `OR` conditions were not in parentheses. SQL evaluates `AND` before `OR`, so

```sql
WHERE tenant_id = 1 AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua'
```

is read as

```sql
WHERE (tenant_id = 1 AND first_name LIKE '%Chua%') OR last_name LIKE '%Chua%' OR mrn = 'Chua'
```

Any patient with last name `Chua` matches, whatever their tenant. That is why `MRN-2001` Liam Chua
(`tenant_id = 2`) appeared for Sunrise Family Clinic.

**Fix:**

```diff
-            $sql .= " AND first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "'";
+            $sql .= " AND (first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "')";
```

### Bug 2 — `status=pending` ignored (`classes/PatientManager.php:46`)

**Cause:** `$status != 0` compares a string with the integer `0`.

| `$status` | PHP 5.6: `$status != 0` | PHP 8.3: `$status != 0` |
|-----------|-------------------------|-------------------------|
| `'pending'` | `false` → filter **skipped** (bug) | `true` → filter applied |
| `'active'` | `false` → filter **skipped** (bug) | `true` → filter applied |
| `'0'` | `false` → skipped (intended) | `false` → skipped (intended) |

In PHP 5.6, any non-numeric string equals `0`, so every status filter was dropped. PHP 8.0 changed
this, so the same code behaves differently on the two versions.

**Fix:** Compare as strings with strict comparison:

```diff
-        if ($status != '' && $status != 0) {
+        if ((string)$status !== '' && (string)$status !== '0') {
```

| `$status` | Result (same on PHP 5.6 and 8.3) |
|-----------|----------------------------------|
| `'pending'` / `'active'` / `'inactive'` | Filter applied |
| `''` | All statuses (legacy behaviour kept) |
| `'0'` | All statuses (legacy bookmarks kept) |
| `null` (no `status` in URL) | All statuses — `(string)null` is `''` |

### Comments

The two inline comments that said "INTENTIONAL BUG" were changed to `MED-101 FIX` notes, so they
no longer describe a bug that has been fixed. Lines 37 and 45 (the fixed code is on lines 38 and 46).

---

## 3. Full diff

```diff
--- a/training/classes/PatientManager.php
+++ b/training/classes/PatientManager.php
@@ -35,14 +35,15 @@ class PatientManager {
         if ($keyword != '') {
             $safe = db_escape($keyword);
-            // INTENTIONAL BUG: Missing parentheses around OR conditions -> cross-tenant leak!
-            $sql .= " AND first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "'";
+            // MED-101 FIX: OR conditions wrapped in parentheses so they stay inside the tenant_id filter.
+            $sql .= " AND (first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "')";
         }
 
         // INTENTIONAL PHP 8.0 COMPARISON TRAP:
         // Legacy callers sometimes pass '0' or '' meaning "all statuses", or pass 'pending'/'active'.
         // In PHP 5.6: ('pending' == 0) is TRUE, so filtering by status='pending' was accidentally skipped!
         // In PHP 8.0: ('pending' == 0) is FALSE, changing runtime behaviour!
-        if ($status != '' && $status != 0) {
+        // MED-101 FIX: strict string comparison -> '' / '0' / null mean "all statuses" on both PHP 5.6 and 8.3.
+        if ((string)$status !== '' && (string)$status !== '0') {
             $sql .= " AND status = '" . db_escape($status) . "'";
         }
```

---

## 4. Expected results (from `database/seed.sql`)

| Request (as `admin_sunrise`, `tenant_id = 1`) | Before | After (expected) |
|------------------------------------------------|--------|------------------|
| `patients.php?q=Chua` | `MRN-1001`, `MRN-2001` | `MRN-1001` only |
| `patients.php?status=pending` | All tenant-1 patients | `MRN-1003` (Raymond Koh) only |
| `patients.php?status=0` | All tenant-1 patients | All tenant-1 patients (unchanged) |
| `patients.php` (no params) | All tenant-1 patients | All tenant-1 patients (unchanged) |

---

## 5. Verification to run (not done)

The code has **not** been run, linted or tested. To verify:

1. Log in as `admin_sunrise` and open each URL in section 4, on both the PHP 5.6 and PHP 8.3 containers.
2. Run `php -l classes/PatientManager.php` on both versions.
3. Add PHPUnit regression tests for tenant isolation and status filtering. The ticket requires these, but none were written here because the scope was limited to the bug fix.

---

## 6. Out of scope (noticed, not changed)

These are real issues, but they belong to other tickets or to the PHP 8 migration. They were left
alone so this change stays a bug fix only.

| Location | Issue | Belongs to |
|----------|-------|------------|
| `public/patients.php:30-31` | `$_GET['q']` / `$_GET['status']` read without `isset()` → "Undefined array key" warning on PHP 8 | PHP 8 compatibility / MED-105 |
| `classes/PatientManager.php:21` | PHP 4-style constructor `PatientManager()` → not called on PHP 8, so `tenant_id` is never set | PHP 8 compatibility / MED-105 |
| `classes/PatientManager.php:53` | Dynamic property `$this->last_query` (deprecated PHP 8.2) | PHP 8 compatibility / MED-105 |
| `classes/PatientManager.php:61` | `each()` (removed PHP 8.0) | PHP 8 compatibility / MED-105 |
| `classes/PatientManager.php` (`createPatient`) | Logs full `$data`, including `national_id`, to `logs/app.log` | PII / MED-105 |
| `public/appointments.php:23-26` | `patient_id` / `doctor_id` not checked against `tenant_id` | MED-102 |
| `public/billing.php` | Payment not atomic; card data logged | MED-103 |
| `public/reports.php` | `each()`, `create_function()`, `switch`/`continue`, reversed `implode()` | MED-104 |

> **Note on PHP 8.3:** This fix corrects the SQL and the comparison. But `searchPatients()` still
> cannot run on PHP 8.3 because of the PHP 4 constructor, `each()` and `mysql_*`. The ticket's
> "identical on PHP 5.6 and PHP 8.3" criterion can only be fully checked once those are migrated.
