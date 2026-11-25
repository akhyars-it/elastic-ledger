<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdditionalIncome;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\SalaryIncome;
use App\Models\User;
use App\Services\SalaryAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalarySettingsAndAdditionalIncomeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_payday_date_stays_on_a_weekday_and_shifts_off_the_weekend(): void
    {
        $service = new SalaryAllocationService;

        $this->assertSame('2026-10-26', $service->calculatePaydayDate('2026-10'));
        $this->assertSame('2026-12-25', $service->calculatePaydayDate('2026-12'));
        $this->assertSame('2026-07-27', $service->calculatePaydayDate('2026-07'));
    }

    public function test_adding_additional_income_expands_the_distributable_net_and_category_ceilings(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-10', 250000);

        $salary = SalaryIncome::query()->where('month_year', '2026-10')->firstOrFail();
        $wants = CategoryBudget::query()->where('category_name', 'Wants')->firstOrFail();
        $dashboard = route('dashboard', ['month' => '2026-10']);

        $this->from($dashboard)->post(route('expenses.store'), [
            'category_budget_id' => $wants->id,
            'amount_cents' => 1000,
            'description' => 'Coffee',
            'expense_date' => '2026-10-05',
        ])->assertRedirect($dashboard);

        $this->from($dashboard)->post(route('additional-incomes.store'), [
            'salary_income_id' => $salary->id,
            'amount_cents' => 30000,
            'description' => 'Overtime',
            'received_date' => '2026-10-26',
        ])->assertRedirect($dashboard)->assertSessionHas('success', 'Additional income added.');

        $salary->refresh();
        $wants->refresh();

        $this->assertSame(250000, $salary->base_salary_cents);
        $this->assertSame(30000, $salary->additional_income_cents);
        $this->assertSame(280000, $salary->net_amount_cents);
        $this->assertSame('2026-10-26', $salary->payday_date?->toDateString());
        $this->assertSame(140000, $this->budget('Fixed Needs')->base_allocated_cents);
        $this->assertSame(140000, $this->budget('Fixed Needs')->adjusted_allocated_cents);
        $this->assertSame(56000, $this->budget('Savings')->base_allocated_cents);
        $this->assertSame(42000, $this->budget('Vehicle')->base_allocated_cents);
        $this->assertSame(42000, $this->budget('Wants')->base_allocated_cents);
        $this->assertSame(42000, $wants->adjusted_allocated_cents);
        $this->assertSame(1000, $wants->actual_spent_cents);
        $this->assertSame(1, $wants->expenses()->count());
    }

    public function test_deleting_additional_income_restores_the_baseline_split(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-10', 250000);

        $salary = SalaryIncome::query()->where('month_year', '2026-10')->firstOrFail();
        $dashboard = route('dashboard', ['month' => '2026-10']);

        $this->from($dashboard)->post(route('additional-incomes.store'), [
            'salary_income_id' => $salary->id,
            'amount_cents' => 30000,
            'description' => 'Overtime',
            'received_date' => '2026-10-26',
        ])->assertRedirect($dashboard);

        $additionalIncome = AdditionalIncome::query()->firstOrFail();

        $this->from($dashboard)
            ->delete(route('additional-incomes.destroy', $additionalIncome))
            ->assertRedirect($dashboard)
            ->assertSessionHas('success', 'Additional income removed.');

        $salary->refresh();

        $this->assertSame(250000, $salary->base_salary_cents);
        $this->assertSame(0, $salary->additional_income_cents);
        $this->assertSame(250000, $salary->net_amount_cents);
        $this->assertSame(125000, $this->budget('Fixed Needs')->base_allocated_cents);
        $this->assertSame(125000, $this->budget('Fixed Needs')->adjusted_allocated_cents);
        $this->assertSame(50000, $this->budget('Savings')->base_allocated_cents);
        $this->assertSame(37500, $this->budget('Vehicle')->base_allocated_cents);
        $this->assertSame(37500, $this->budget('Wants')->base_allocated_cents);
        $this->assertSame(0, AdditionalIncome::query()->count());
    }

    private function activateBalancedRule(): void
    {
        AllocationRule::query()->create([
            'name' => 'Balanced 50/20/15/15',
            'is_active' => true,
            'rules_json' => [
                ['category_name' => 'Fixed Needs', 'percentage' => 50, 'priority' => 1],
                ['category_name' => 'Savings', 'percentage' => 20, 'priority' => 2],
                ['category_name' => 'Vehicle', 'percentage' => 15, 'priority' => 3],
                ['category_name' => 'Wants', 'percentage' => 15, 'priority' => 4],
            ],
        ]);
    }

    private function postSalary(string $monthYear, int $netAmountCents): void
    {
        $this->post(route('salary-incomes.store'), [
            'month_year' => $monthYear,
            'net_amount_cents' => $netAmountCents,
        ])->assertRedirect(route('dashboard', ['month' => $monthYear]));
    }

    private function budget(string $categoryName): CategoryBudget
    {
        return CategoryBudget::query()->where('category_name', $categoryName)->firstOrFail();
    }
}
