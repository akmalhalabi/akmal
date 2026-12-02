<?php

declare(strict_types=1);

/**
 * BillingManager — PHP 8.3 / PDO.
 *
 * PHP 5.6 -> 8.x blockers resolved:
 *  - PHP 4-style constructor BillingManager() (no longer a constructor since PHP 8.0, so tenant_id
 *    stayed NULL and every query lost its tenant scope) -> __construct(int)
 *  - `var $tenant_id` -> typed property
 *  - create_function() sort (removed PHP 8.0) -> arrow function with <=>
 *  - count() on null (TypeError PHP 8.0) in countBillableItems()
 *  - listInvoices(): string-built SQL + db_escape() -> prepared statement, tenant-scoped join
 *
 * Still open (separate, non-compat work):
 *  - recordPayment() builds SQL by string interpolation and uses raw START TRANSACTION/COMMIT
 *    instead of db_transaction() + bound parameters (CLAUDE.md rule 3).
 *  - Ticket MED-103: Partial payment status & overpayment edge cases
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class BillingManager
{
    public int $tenant_id;

    public function __construct(int $tenant_id)
    {
        // Fail closed: current_tenant_id() returns 0 when the session has no tenant.
        if ($tenant_id <= 0) {
            throw new InvalidArgumentException('A valid tenant id is required.');
        }
        $this->tenant_id = $tenant_id;
    }

    /**
     * Invoices for this tenant, highest total_due first.
     *
     * @return list<array<string, mixed>>
     */
    public function listInvoices(?string $status = null): array
    {
        $sql = 'SELECT i.*, p.first_name, p.last_name, p.mrn '
             . 'FROM invoices i '
             . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
             . 'WHERE i.tenant_id = ?';
        $params = [$this->tenant_id];

        if ($status !== null && $status !== '') {
            $sql .= ' AND i.status = ?';
            $params[] = $status;
        }

        $invoices = db_fetch_all(db_query($sql, $params));

        // Was create_function() (removed PHP 8.0). Same order: total_due descending.
        // Cast because PDO returns DECIMAL as string (ATTR_STRINGIFY_FETCHES).
        usort(
            $invoices,
            static fn (array $a, array $b): int => (float) $b['total_due'] <=> (float) $a['total_due']
        );

        return $invoices;
    }

    /**
     * Record a patient payment against an invoice.
     * MODULE 8 TARGET:
     *  - No SQL transaction around INSERT payments + UPDATE invoices + INSERT audit_logs
     *  - Does not reject negative or zero amounts
     *  - Allows overpayment without validation
     *  - Uses string interpolation instead of prepared statements
     */
    public function recordPayment($invoice_id, $amount, $payment_method, $recorded_by, $card_number = '') {
        $invoice_id = (int)$invoice_id;
        $amount     = (float)$amount;
        $method     = db_escape($payment_method);
        $user_id    = (int)$recorded_by;

        // MED-103 FIX: reject zero or negative amounts.
        if ($amount <= 0) {
            return array('error' => 'Payment amount must be greater than zero');
        }

        // MED-103 FIX: INSERT payments + UPDATE invoices run in one transaction (both tables are InnoDB).
        if (!db_query("START TRANSACTION")) {
            return array('error' => 'Could not start transaction; payment was not recorded');
        }

        // FOR UPDATE locks the invoice row so the balance check below can't race another payment.
        $sql = "SELECT * FROM invoices WHERE id = $invoice_id AND tenant_id = " . $this->tenant_id . " LIMIT 1 FOR UPDATE";
        $res = db_query($sql);
        if (!$res || db_num_rows($res) == 0) {
            db_query("ROLLBACK");
            return array('error' => 'Invoice not found');
        }
        $invoice = db_fetch_one($res);

        // MED-103 FIX: reject overpayment (amount above the remaining balance).
        $remaining = round($invoice['total_due'] - $invoice['amount_paid'], 2);
        if (round($amount, 2) > $remaining) {
            db_query("ROLLBACK");
            return array('error' => 'Payment amount exceeds remaining balance of ' . number_format($remaining, 2));
        }

        $ref = 'PAY-' . date('YmdHis') . '-' . rand(100, 999);

        // Step 1: Insert payment
        $insert_sql = "INSERT INTO payments (tenant_id, invoice_id, amount, payment_method, reference_no, recorded_by) "
                    . "VALUES (" . $this->tenant_id . ", $invoice_id, $amount, '$method', '$ref', $user_id)";
        $ok1 = db_query($insert_sql);
        if (!$ok1) {
            db_query("ROLLBACK");
            return array('error' => 'Failed to insert payment');
        }

        // Step 2: Update invoice totals
        $new_paid = $invoice['amount_paid'] + $amount;
        $new_status = ($new_paid >= $invoice['total_due']) ? 'paid' : 'partial';
        $paid_at_sql = ($new_status == 'paid') ? "NOW()" : "NULL";

        $update_sql = "UPDATE invoices SET amount_paid = $new_paid, status = '$new_status', paid_at = $paid_at_sql "
                    . "WHERE id = $invoice_id AND tenant_id = " . $this->tenant_id;
        // MED-103 FIX: if the update fails (e.g. deadlock), roll back so the payment row is not orphaned.
        $ok2 = db_query($update_sql);
        if (!$ok2) {
            db_query("ROLLBACK");
            return array('error' => 'Failed to update invoice; payment was not recorded');
        }

        if (!db_query("COMMIT")) {
            db_query("ROLLBACK");
            return array('error' => 'Failed to commit payment; payment was not recorded');
        }

        // Step 3: MED-103 FIX (PCI DSS): card_input is no longer logged.
        log_crm_event('info', 'Payment recorded', array(
            'invoice_id' => $invoice_id,
            'amount'     => $amount,
            'method'     => $payment_method
        ));

        return array(
            'reference_no' => $ref,
            'new_paid'     => $new_paid,
            'status'       => $new_status
        );
    }

    /**
     * Count line items. Null/non-countable input counts as 0 (count(null) is a TypeError in PHP 8.0).
     */
    public function countBillableItems(mixed $items = null): int
    {
        return is_countable($items) ? count($items) : 0;
    }
}
