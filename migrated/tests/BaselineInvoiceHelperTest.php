<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Characterisation (baseline) tests for calculate_invoice_total() in includes/helpers.php.
 *
 * These pin the CURRENT billing maths so that the PHP 8 migration cannot silently change it.
 * NOTE: the current formula is the MED-103 bug (tax charged BEFORE insurance is deducted, and no
 * floor on a negative total_due). When MED-103 is fixed these expectations must be changed
 * deliberately, in the same commit as the fix — that is the point of a characterisation test.
 *
 * All arguments are passed positionally: on PHP 8 the optional $discount_percent declared before the
 * required $subtotal is implicitly required.
 */
final class BaselineInvoiceHelperTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/includes/helpers.php';
    }

    /**
     * @return array<string, array{0: float|int, 1: float|int, 2: float|int, 3: array<string, float>}>
     */
    public static function currentBehaviourProvider(): array
    {
        return [
            // Seed INV-2026-0001 inputs. MED-103 policy expects tax 4.68 / total 56.68.
            'discount + insurance (seed INV-0001)' => [10, 80.00, 20.00, [
                'subtotal' => 80.00, 'discount_amount' => 8.00, 'insurance_coverage' => 20.00,
                'tax_amount' => 6.48, 'total_due' => 58.48,
            ]],
            // Seed INV-2026-0002 inputs. MED-103 policy expects tax 2.70 / total 32.70.
            'insurance only (seed INV-0002)' => [0, 60.00, 30.00, [
                'subtotal' => 60.00, 'discount_amount' => 0.00, 'insurance_coverage' => 30.00,
                'tax_amount' => 5.40, 'total_due' => 35.40,
            ]],
            // Seed INV-2026-0003 inputs: no insurance, so current and policy agree.
            'discount only, rounding (seed INV-0003)' => [5, 95.00, 0, [
                'subtotal' => 95.00, 'discount_amount' => 4.75, 'insurance_coverage' => 0.00,
                'tax_amount' => 8.12, 'total_due' => 98.37,
            ]],
            // Seed INV-2026-0004 inputs. MED-103 policy expects tax 5.40 / total 65.40.
            'insurance only (seed INV-0004)' => [0, 110.00, 50.00, [
                'subtotal' => 110.00, 'discount_amount' => 0.00, 'insurance_coverage' => 50.00,
                'tax_amount' => 9.90, 'total_due' => 69.90,
            ]],
            'no discount, no insurance' => [0, 100.00, 0, [
                'subtotal' => 100.00, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00,
                'tax_amount' => 9.00, 'total_due' => 109.00,
            ]],
            'full discount' => [100, 80.00, 0, [
                'subtotal' => 80.00, 'discount_amount' => 80.00, 'insurance_coverage' => 0.00,
                'tax_amount' => 0.00, 'total_due' => 0.00,
            ]],
            // Current behaviour allows a NEGATIVE amount due (MED-103: no guard).
            'insurance exceeds subtotal -> negative total' => [0, 50.00, 100.00, [
                'subtotal' => 50.00, 'discount_amount' => 0.00, 'insurance_coverage' => 100.00,
                'tax_amount' => 4.50, 'total_due' => -45.50,
            ]],
        ];
    }

    /**
     * @param array<string, float> $expected
     */
    #[DataProvider('currentBehaviourProvider')]
    public function testCurrentInvoiceTotalsArePinned(float|int $discountPercent, float|int $subtotal, float|int $insurance, array $expected): void
    {
        $actual = calculate_invoice_total($discountPercent, $subtotal, $insurance, TAX_RATE);

        $this->assertSame(array_keys($expected), array_keys($actual), 'Result shape changed');
        foreach ($expected as $key => $value) {
            $this->assertEqualsWithDelta($value, $actual[$key], 0.001, "Field '{$key}' drifted");
        }
    }

    public function testDefaultTaxRateIsNinePercentGst(): void
    {
        $this->assertEqualsWithDelta(0.09, TAX_RATE, 0.0000001);
    }

    public function testCustomTaxRateIsHonoured(): void
    {
        $actual = calculate_invoice_total(0, 100.00, 0, 0.07);

        $this->assertEqualsWithDelta(7.00, $actual['tax_amount'], 0.001);
        $this->assertEqualsWithDelta(107.00, $actual['total_due'], 0.001);
    }

    public function testMonetaryFieldsAreRoundedToTwoDecimals(): void
    {
        $actual = calculate_invoice_total(33, 99.99, 12.345, TAX_RATE);

        foreach ($actual as $key => $value) {
            $this->assertEqualsWithDelta(round((float) $value, 2), $value, 0.0000001, "Field '{$key}' is not rounded to 2dp");
        }
    }
}
