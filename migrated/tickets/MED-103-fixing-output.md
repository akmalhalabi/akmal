# MED-103 — Fixing Output

**Ticket:** `tickets/MED-103_bug_billing_discount_calculation.md`
**Scope:** Bug fix only. No refactoring, no PHP 8 compatibility clean-up, no PDO migration.
**Status:** Code changed. **Not executed or tested.** Verification steps are listed below for the developer to run.

---

## 1. Files reviewed

| File | Role in MED-103 | Changed? |
|------|-----------------|----------|
| `public/billing.php` | Calls `recordPayment()` (line 16) and `calculate_invoice_total()` (line 31) | No |
| `classes/BillingManager.php` | `recordPayment()` holds bugs 1, 2 and 4 | **Yes** |
| `includes/helpers.php:56-69` | `calculate_invoice_total()`: bug 3 | **No (needs Finance clarification)** |
| `includes/helpers.php:88-92` | `log_crm_event()` writes context as JSON to `logs/app.log` | No |
| `config/db.php` | `db_query()` wrapper used for the transaction statements | No |
| `database/schema.sql` | `payments` and `invoices` are both `ENGINE=InnoDB`, so transactions are supported | No |
| `logs/app.log` | Evidence for the deadlock (line 5) and card logging (line 1) | No |

---

## 2. Confirmed findings and fixes

### Bug 1: Orphaned payment after deadlock (`classes/BillingManager.php`, before: lines 71–86)

**Cause:** `INSERT INTO payments` and `UPDATE invoices` ran as two separate auto-committed statements.
The `UPDATE`'s return value was never checked. `logs/app.log:5` shows the `UPDATE` for invoice 2
failing with a deadlock. By then the payment row was already committed, so it stayed in `payments` while
`invoices.amount_paid` and `status` were never updated.

**Fix:**
- Wrap the invoice read, payment insert and invoice update in `START TRANSACTION` … `COMMIT`.
- Every failure path (invoice not found, overpayment, insert failure, update failure, commit failure)
  issues `ROLLBACK` before returning an error.
- The `UPDATE` result is now checked. On a deadlock MySQL rolls back the transaction, the code issues
  `ROLLBACK` too, and the user sees "payment was not recorded". No orphan row is left.
- The invoice `SELECT` now uses `FOR UPDATE`, which locks the row until commit. Without it, two
  payments submitted at the same time could both pass the balance check in bug 2.

**Why SQL `START TRANSACTION` rather than PDO:** The ticket names `PDO::beginTransaction()`. But this
class still runs on the legacy `mysql_*` connection in `config/db.php`, and moving it to PDO is
migration work (MED-105). The SQL statements give the same atomicity on the existing connection.
When the class moves to PDO they map one-to-one to `beginTransaction()` / `commit()` / `rollBack()`.

### Bug 2: Negative payments and overpayment accepted (`classes/BillingManager.php`, before: line 58 onwards)

**Cause:** `$amount` was cast to `float` and used without any range check.

**Fix:**
- `$amount <= 0` → rejected with "Payment amount must be greater than zero". This check runs before
  the transaction starts, so the database isn't touched.
- `round($amount, 2) > round(total_due - amount_paid, 2)` → rejected with "Payment amount exceeds
  remaining balance of X". Both sides are rounded to 2 decimals, so float noise such as
  `17.700000000001` doesn't wrongly reject an exact payment.

### Bug 4: Raw card number logged (PCI DSS) (`classes/BillingManager.php`, before: lines 88–94)

**Cause:** `'card_input' => $card_number` was written as-is into `logs/app.log` (see `logs/app.log:1`).

**Fix:** The `card_input` key is removed from the log context. Only `invoice_id`, `amount` and `method`
are logged. Omitting it is safer than masking: the log doesn't need card data at all, and masking code can be
done wrong. The `$card_number` parameter stays in the function signature so the caller
(`public/billing.php:21`) doesn't need to change. It is simply no longer used.

### Bug 3: GST before insurance / negative total (`includes/helpers.php:56-69`): **not changed**

As the ticket instructs, this is a **clarification question for Finance**, not a code change.

Current formula:

```
after_discount = subtotal − discount
tax            = after_discount × 9%
total_due      = after_discount − insurance + tax      ← can go negative
```

**Evidence that the seed data uses a different rule.** The stored invoices in `database/seed.sql:39-42`
match "tax after insurance", not the current function:

| Invoice | Subtotal | Disc % | Insurance | Stored tax | Stored total | `calculate_invoice_total()` gives |
|---------|----------|--------|-----------|------------|--------------|-----------------------------------|
| INV-2026-0001 | 80.00 | 10 | 20.00 | 4.68 (= 9% × 52.00) | 56.68 | tax 6.48, total **58.48** |
| INV-2026-0002 | 60.00 | 0 | 30.00 | 2.70 (= 9% × 30.00) | 32.70 | tax 5.40, total **35.40** |

**Questions for Finance:**
1. Is GST charged on the amount **after** insurance coverage (what the stored invoices show), or before it (what the code does)?
2. When insurance exceeds the discounted subtotal, should `total_due` be clamped to `0.00`? And should the extra
   coverage be ignored, or recorded somewhere?
3. Are existing issued invoices to be recalculated, or left as issued?

Once these are answered, the change is a small edit to `calculate_invoice_total()` plus tests.

---

## 3. Diff

```diff
--- a/training/classes/BillingManager.php
+++ b/training/classes/BillingManager.php
@@ -59,38 +59,67 @@ class BillingManager {
         $method     = db_escape($payment_method);
         $user_id    = (int)$recorded_by;
 
-        $sql = "SELECT * FROM invoices WHERE id = $invoice_id AND tenant_id = " . $this->tenant_id . " LIMIT 1";
+        // MED-103 FIX: reject zero or negative amounts.
+        if ($amount <= 0) {
+            return array('error' => 'Payment amount must be greater than zero');
+        }
+
+        // MED-103 FIX: INSERT payments + UPDATE invoices run in one transaction (both tables are InnoDB).
+        if (!db_query("START TRANSACTION")) {
+            return array('error' => 'Could not start transaction; payment was not recorded');
+        }
+
+        // FOR UPDATE locks the invoice row so the balance check below can't race another payment.
+        $sql = "SELECT * FROM invoices WHERE id = $invoice_id AND tenant_id = " . $this->tenant_id . " LIMIT 1 FOR UPDATE";
         $res = db_query($sql);
         if (!$res || mysql_num_rows($res) == 0) {
+            db_query("ROLLBACK");
             return array('error' => 'Invoice not found');
         }
         $invoice = mysql_fetch_assoc($res);
 
+        // MED-103 FIX: reject overpayment (amount above the remaining balance).
+        $remaining = round($invoice['total_due'] - $invoice['amount_paid'], 2);
+        if (round($amount, 2) > $remaining) {
+            db_query("ROLLBACK");
+            return array('error' => 'Payment amount exceeds remaining balance of ' . number_format($remaining, 2));
+        }
+
         $ref = 'PAY-' . date('YmdHis') . '-' . rand(100, 999);
 
-        // Step 1: Insert payment (no transaction!)
+        // Step 1: Insert payment
         $insert_sql = "INSERT INTO payments (tenant_id, invoice_id, amount, payment_method, reference_no, recorded_by) "
                     . "VALUES (" . $this->tenant_id . ", $invoice_id, $amount, '$method', '$ref', $user_id)";
         $ok1 = db_query($insert_sql);
         if (!$ok1) {
+            db_query("ROLLBACK");
             return array('error' => 'Failed to insert payment');
         }
 
-        // Step 2: Update invoice totals (if this fails, payment is orphaned!)
+        // Step 2: Update invoice totals
         $new_paid = $invoice['amount_paid'] + $amount;
         $new_status = ($new_paid >= $invoice['total_due']) ? 'paid' : 'partial';
         $paid_at_sql = ($new_status == 'paid') ? "NOW()" : "NULL";
 
         $update_sql = "UPDATE invoices SET amount_paid = $new_paid, status = '$new_status', paid_at = $paid_at_sql "
                     . "WHERE id = $invoice_id AND tenant_id = " . $this->tenant_id;
-        db_query($update_sql);
+        // MED-103 FIX: if the update fails (e.g. deadlock), roll back so the payment row is not orphaned.
+        $ok2 = db_query($update_sql);
+        if (!$ok2) {
+            db_query("ROLLBACK");
+            return array('error' => 'Failed to update invoice; payment was not recorded');
+        }
+
+        if (!db_query("COMMIT")) {
+            db_query("ROLLBACK");
+            return array('error' => 'Failed to commit payment; payment was not recorded');
+        }
 
-        // Step 3: PCI DSS HAZARD: Logs raw $card_number if provided!
+        // Step 3: MED-103 FIX (PCI DSS): card_input is no longer logged.
         log_crm_event('info', 'Payment recorded', array(
             'invoice_id' => $invoice_id,
             'amount'     => $amount,
-            'method'     => $payment_method,
-            'card_input' => $card_number
+            'method'     => $payment_method
         ));
 
         return array(
```

---

## 4. Expected results (from `database/seed.sql`)

Logged in as `admin_sunrise` (`tenant_id = 1`), `POST billing.php` with `action=record_payment`:

| Invoice | Remaining | `amount` | Before | After (expected) |
|---------|-----------|----------|--------|------------------|
| 2 (INV-2026-0002) | 17.70 | `-50.00` | Accepted, `amount_paid` decreases | Rejected: "must be greater than zero" |
| 2 | 17.70 | `0` | Accepted | Rejected: "must be greater than zero" |
| 2 | 17.70 | `100.00` | Accepted, overpaid | Rejected: "exceeds remaining balance of 17.70" |
| 2 | 17.70 | `17.70` | Accepted, `paid` | Accepted, status `paid` |
| 3 (INV-2026-0003) | 98.37 | `50.00` | Accepted, `partial` | Accepted, status `partial` |
| 1 (already paid) | 0.00 | `10.00` | Accepted, overpaid | Rejected: "exceeds remaining balance of 0.00" |
| 4 (tenant 2) | — | `10.00` | "Invoice not found" | "Invoice not found" (unchanged) |

**Atomicity:** If the `UPDATE invoices` fails (for example a deadlock), the transaction rolls back and
neither the `payments` row nor the invoice change remains.

**Logging:** New `Payment recorded` lines in `logs/app.log` no longer contain `card_input`.

---

## 5. Verification to run (not done)

The code has **not** been run, linted or tested.

1. `php -l classes/BillingManager.php` on the PHP 5.6 container.
2. Submit each row of the table in section 4 and check `payments` and `invoices` afterwards.
3. **Atomicity test:** force the `UPDATE` to fail and confirm no new `payments` row remains. One way is to
   hold a lock on the invoice row from a second MySQL session (`START TRANSACTION; SELECT * FROM invoices WHERE id = 2 FOR UPDATE;`)
   and set a short `innodb_lock_wait_timeout`.
4. Confirm `logs/app.log` has no `card_input` key after a card payment.
5. Add PHPUnit tests for the negative, zero and overpayment cases and the rollback path. The coding standards require these.

---

## 6. Out of scope (noticed, not changed)

| Location | Issue | Belongs to |
|----------|-------|------------|
| `logs/app.log:1` | Existing log line still contains a `card_input` value. It looks like test data (`TEST-…-4242`), but confirm, and purge or rotate the log if real data was ever written | Ops / PCI follow-up |
| `logs/app.log:3`, `PatientManager::createPatient()` | `national_id` logged in plain text | MED-105 |
| `config/db.php:40` | `db_query()` writes the failing SQL to `error_log`. Not card data today, but any future query containing PII would be logged | Follow-up |
| `classes/BillingManager.php` | Payments are accepted on `void` invoices if they have a remaining balance | Business rule to confirm |
| `classes/BillingManager.php:20` | PHP 4 constructor (removed in PHP 8.0) | PHP 8 compatibility / MED-105 |
| `classes/BillingManager.php:39` | `create_function()` (removed in PHP 8.0) | PHP 8 compatibility / MED-105 |
| `classes/BillingManager.php:135` | `count(null)` → `TypeError` on PHP 8 | PHP 8 compatibility / MED-105 |
| `includes/helpers.php:56` | Required parameter `$subtotal` after optional `$discount_percent` (deprecated PHP 8.0) | PHP 8 compatibility |
| `public/billing.php:15, 30` | `$_POST['action']` read without `isset()` | PHP 8 compatibility |
| Entire class | String-interpolated SQL instead of prepared statements; `mysql_*` | PHP 8 migration / MED-105 |
| Ticket mentions `audit_logs` | `recordPayment()` doesn't write audit logs. `audit_logs` is MyISAM (`database/schema.sql:135`), so it couldn't take part in the transaction anyway | Follow-up |
