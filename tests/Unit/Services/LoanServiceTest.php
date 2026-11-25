<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\LoanCalculationMode;
use App\Services\LoanService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LoanServiceTest extends TestCase
{
    /**
     * @return array<string, array{int, int, LoanCalculationMode, ?int, ?int, array{monthly_payment_cents: int, final_payment_cents: int, total_payable_cents: int}}>
     */
    public static function baselineCases(): array
    {
        return [
            'known monthly deduction' => [
                100000, 12, LoanCalculationMode::MONTHLY_AMOUNT, null, 9000,
                ['monthly_payment_cents' => 9000, 'final_payment_cents' => 9000, 'total_payable_cents' => 108000],
            ],
            'blank monthly splits principal evenly with remainder on the final installment' => [
                100000, 3, LoanCalculationMode::MONTHLY_AMOUNT, null, null,
                ['monthly_payment_cents' => 33333, 'final_payment_cents' => 33334, 'total_payable_cents' => 100000],
            ],
            'flat rate hire purchase puts leftover sen on the final installment' => [
                5000000, 60, LoanCalculationMode::FLAT_RATE, 350, null,
                ['monthly_payment_cents' => 97916, 'final_payment_cents' => 97956, 'total_payable_cents' => 5875000],
            ],
            'flat rate at 0% is an equal split' => [
                100000, 3, LoanCalculationMode::FLAT_RATE, 0, null,
                ['monthly_payment_cents' => 33333, 'final_payment_cents' => 33334, 'total_payable_cents' => 100000],
            ],
            'reducing balance amortises with an exact final installment' => [
                1200000, 12, LoanCalculationMode::REDUCING_BALANCE, 1200, null,
                ['monthly_payment_cents' => 106619, 'final_payment_cents' => 106614, 'total_payable_cents' => 1279423],
            ],
            'reducing balance at 0% falls back to principal over term' => [
                100000, 3, LoanCalculationMode::REDUCING_BALANCE, 0, null,
                ['monthly_payment_cents' => 33333, 'final_payment_cents' => 33334, 'total_payable_cents' => 100000],
            ],
        ];
    }

    /**
     * @param  array{monthly_payment_cents: int, final_payment_cents: int, total_payable_cents: int}  $expected
     */
    #[DataProvider('baselineCases')]
    public function test_baseline_schedule_is_exact_in_integer_sen(
        int $principalCents,
        int $termMonths,
        LoanCalculationMode $mode,
        ?int $rateBps,
        ?int $monthlyCents,
        array $expected,
    ): void {
        $baseline = (new LoanService)->calculateBaselineSchedule($principalCents, $termMonths, $mode, $rateBps, $monthlyCents);

        $this->assertSame($expected, $baseline);
        $this->assertSame(
            $baseline['total_payable_cents'],
            $baseline['monthly_payment_cents'] * ($termMonths - 1) + $baseline['final_payment_cents'],
        );
    }

    public function test_monthly_amount_that_cannot_repay_the_principal_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Monthly payment × term is less than the principal.');

        (new LoanService)->calculateBaselineSchedule(100000, 10, LoanCalculationMode::MONTHLY_AMOUNT, null, 9999);
    }

    public function test_term_outside_one_to_six_hundred_months_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new LoanService)->calculateBaselineSchedule(100000, 601, LoanCalculationMode::FLAT_RATE, 350, null);
    }
}
