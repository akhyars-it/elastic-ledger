<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Enums\BudgetStatus;
use App\Models\CategoryBudget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CategoryBudgetTest extends TestCase
{
    /**
     * @return array<string, array{int, int, bool, BudgetStatus}>
     */
    public static function statusCases(): array
    {
        return [
            'untouched budget' => [0, 15000, false, BudgetStatus::BALANCED],
            'zero ceiling with no spend' => [0, 0, false, BudgetStatus::BALANCED],
            'partly spent' => [5000, 15000, false, BudgetStatus::SURPLUS],
            'exactly spent' => [15000, 15000, false, BudgetStatus::BALANCED],
            'over the ceiling' => [15001, 15000, false, BudgetStatus::DEFICIT],
            'resolved and no longer over' => [16000, 16000, true, BudgetStatus::RESOLVED_DEFICIT],
            'resolved and spending later dropped' => [0, 16000, true, BudgetStatus::RESOLVED_DEFICIT],
            'resolved but over again' => [17000, 16000, true, BudgetStatus::DEFICIT],
        ];
    }

    #[DataProvider('statusCases')]
    public function test_status_follows_spending_ceiling_and_resolution_history(
        int $actualSpentCents,
        int $adjustedAllocatedCents,
        bool $hasResolvedShock,
        BudgetStatus $expected,
    ): void {
        $this->assertSame($expected, CategoryBudget::statusForAmounts($actualSpentCents, $adjustedAllocatedCents, $hasResolvedShock));
    }
}
