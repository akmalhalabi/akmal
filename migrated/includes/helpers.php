<?php

declare(strict_types=1);

/**
 * Utility Functions — PHP 8.3 compatible.
 *
 * Ported from the PHP 5.x legacy helpers. Only PHP 8 compatibility was changed here;
 * business logic (incl. the known MED-103 invoice maths) is intentionally preserved.
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Trim user input.
 * PHP 8: get_magic_quotes_gpc() was removed in 8.0 (magic quotes were always off since 5.4),
 * so the stripslashes() branch was dead code and has been dropped.
 * Null is accepted and treated as '' to match legacy trim(null) behaviour (deprecated since 8.1).
 */
function sanitize_input(?string $value): string
{
    return trim($value ?? '');
}

/**
 * Validate email.
 * PHP 7: eregi() removed — replaced with preg_match() + /i (case-insensitive).
 * /D makes $ match only at the very end, mirroring POSIX ereg semantics.
 */
function validate_email_legacy(string $email): bool
{
    return preg_match('/^[a-z0-9._-]+@[a-z0-9.-]+\.[a-z]{2,6}$/iD', $email) === 1;
}

/**
 * Validate phone number.
 * PHP 7: ereg() removed — replaced with preg_match().
 */
function validate_phone_legacy(string $phone): bool
{
    return preg_match('/^\+?[0-9\-]{7,18}$/D', $phone) === 1;
}

/**
 * Parse comma-separated tags.
 * PHP 7: split() removed — the pattern was a literal comma, so explode() is equivalent.
 *
 * @return list<string>
 */
function parse_tags_legacy(?string $tag_string): array
{
    if (empty($tag_string)) {
        return [];
    }
    return explode(',', $tag_string);
}

/**
 * Format tags list.
 * PHP 8: implode($pieces, $glue) argument order removed — now implode($glue, $pieces).
 *
 * @param array<int|string, scalar|null> $tags
 */
function format_tags_legacy(array $tags): string
{
    return implode(', ', $tags);
}

/**
 * Calculate invoice totals.
 * PHP 8: an optional parameter ($discount_percent) before a required one ($subtotal) is deprecated
 * and its default was already ignored, so the "= 0" default has been removed. Argument order is
 * unchanged, so existing positional callers are unaffected.
 *
 * BUSINESS BUG (Ticket MED-103) — INTENTIONALLY PRESERVED, pinned by tests/BaselineInvoiceHelperTest.php:
 * tax is applied BEFORE deducting insurance coverage, and total_due is not guarded against going negative.
 *
 * @return array{subtotal: float, discount_amount: float, insurance_coverage: float, tax_amount: float, total_due: float}
 */
function calculate_invoice_total(
    float $discount_percent,
    float $subtotal,
    float $insurance_coverage = 0.0,
    float $tax_rate = TAX_RATE
): array {
    $discount_amount = $subtotal * ($discount_percent / 100);
    $after_discount  = $subtotal - $discount_amount;
    $tax_amount      = round($after_discount * $tax_rate, 2);
    $total_due       = round($after_discount - $insurance_coverage + $tax_amount, 2);

    return [
        'subtotal'           => round($subtotal, 2),
        'discount_amount'    => round($discount_amount, 2),
        'insurance_coverage' => round($insurance_coverage, 2),
        'tax_amount'         => $tax_amount,
        'total_due'          => $total_due,
    ];
}

/**
 * Encrypt sensitive patient note.
 * PHP 7.2: the bundled mcrypt extension was removed. The function_exists() guard keeps this file
 * loadable on PHP 8; without the PECL mcrypt extension the insecure base64 fallback is ALWAYS used.
 * SECURITY: static key + MD5-derived IV + base64 fallback — needs a dedicated fix (not a syntax issue).
 */
function encrypt_note_legacy(string $plaintext): string
{
    if (function_exists('mcrypt_encrypt')) {
        $iv = substr(md5(LEGACY_CRYPTO_KEY), 0, 16);
        return base64_encode(mcrypt_encrypt(MCRYPT_RIJNDAEL_128, LEGACY_CRYPTO_KEY, $plaintext, MCRYPT_MODE_CBC, $iv));
    }
    // Fallback used only if mcrypt missing (insecure!)
    return base64_encode($plaintext);
}

/**
 * Application logger.
 * PCI DSS / PII HAZARD (Module 2): Logs raw context arrays directly to disk without redacting
 * national_id, card_number, or clinical notes. Not changed here (compliance fix, not PHP 8 syntax).
 *
 * @param array<string, mixed> $context
 */
function log_crm_event(string $level, string $message, array $context = []): void
{
    $timestamp = date('Y-m-d H:i:s');
    // Legacy rows may hold non-UTF-8 bytes; without the flag json_encode() returns false and the context is lost.
    $json = json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $line = sprintf("[%s] [%s] %s %s\n", $timestamp, strtoupper($level), $message, $json === false ? '{}' : $json);
    @file_put_contents(LOG_FILE, $line, FILE_APPEND);
}
