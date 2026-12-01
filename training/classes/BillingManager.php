<?php
/**
 * Legacy BillingManager (PHP 5.6 style)
 *
 * Intentional issues for training:
 *  - PHP 4-style constructor (removed in PHP 8.0)
 *  - create_function() for sorting invoices (deprecated PHP 7.2, removed PHP 8.0)
 *  - count() called on possibly-null variable (TypeError in PHP 8.0)
 *  - Missing database transaction in recordPayment() (Module 8 exercise)
 *  - Ticket MED-103: Partial payment status & overpayment edge cases
 */

require_once dirname(__FILE__) . '/../config/db.php';
require_once dirname(__FILE__) . '/../includes/helpers.php';

class BillingManager {
    var $tenant_id;

    // PHP 4-style constructor
    function BillingManager($tenant_id) {
        $this->tenant_id = (int)$tenant_id;
    }

    function listInvoices($status = null) {
        $sql = "SELECT i.*, p.first_name, p.last_name, p.mrn "
             . "FROM invoices i "
             . "JOIN patients p ON p.id = i.patient_id "
             . "WHERE i.tenant_id = " . $this->tenant_id;

        if ($status !== null && $status !== '') {
            $sql .= " AND i.status = '" . db_escape($status) . "'";
        }

        $res = db_query($sql);
        $invoices = db_fetch_all($res);

        // Removed in PHP 8.0: create_function()
        if (count($invoices) > 1) {
            usort($invoices, create_function('$a, $b', '
                if ($a["total_due"] == $b["total_due"]) return 0;
                return ($a["total_due"] < $b["total_due"]) ? 1 : -1;
            '));
        }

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
    function recordPayment($invoice_id, $amount, $payment_method, $recorded_by, $card_number = '') {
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
        if (!$res || mysql_num_rows($res) == 0) {
            db_query("ROLLBACK");
            return array('error' => 'Invoice not found');
        }
        $invoice = mysql_fetch_assoc($res);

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
     * Count line items (PHP 8.0 TypeError when $items is null).
     */
    function countBillableItems($items = null) {
        return count($items);
    }
}
