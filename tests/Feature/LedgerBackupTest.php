<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\LoanCalculationMode;
use App\Enums\ResolutionStrategy;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\Expense;
use App\Models\Loan;
use App\Services\LedgerBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Native\Mobile\System;
use Tests\TestCase;

class LedgerBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        System::rememberPlatform(null);

        parent::tearDown();
    }

    public function test_export_wipe_and_import_restores_every_ledger_table_exactly(): void
    {
        $this->buildLedgerTouchingEveryTable();
        $before = $this->snapshot();

        foreach (LedgerBackupService::TABLES as $table) {
            $this->assertNotEmpty($before[$table], "Fixture should populate [{$table}].");
        }

        $service = app(LedgerBackupService::class);
        $payload = json_decode(json_encode($service->export(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        foreach (array_reverse(LedgerBackupService::TABLES) as $table) {
            DB::table($table)->delete();
        }

        $counts = $service->import($payload);

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(array_map(count(...), $before), $counts);
    }

    public function test_download_and_upload_round_trip_through_the_routes(): void
    {
        Storage::fake('local');
        $this->buildLedgerTouchingEveryTable();
        $before = $this->snapshot();

        $download = $this->get(route('backup.export'));
        $download->assertOk()->assertDownload('elastic-ledger-backup-'.now()->format('Y-m-d').'.json');
        $json = $download->streamedContent();

        Expense::query()->delete();
        AllocationRule::query()->delete();

        $this->from(route('dashboard'))
            ->post(route('backup.import'), ['backup' => UploadedFile::fake()->createWithContent('ledger.json', $json)])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame($before, $this->snapshot());
        $this->assertCount(1, Storage::disk('local')->files('backups'));
    }

    public function test_pasted_backup_json_restores_the_ledger(): void
    {
        Storage::fake('local');
        $this->buildLedgerTouchingEveryTable();
        $before = $this->snapshot();
        $json = json_encode(app(LedgerBackupService::class)->export(), JSON_THROW_ON_ERROR);

        Expense::query()->delete();

        $this->from(route('dashboard'))
            ->post(route('backup.import'), ['backup_json' => $json])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame($before, $this->snapshot());
    }

    public function test_backup_file_is_accepted_whatever_type_the_android_picker_reports(): void
    {
        Storage::fake('local');
        $this->buildLedgerTouchingEveryTable();
        $before = $this->snapshot();
        $json = json_encode(app(LedgerBackupService::class)->export(), JSON_THROW_ON_ERROR);

        Expense::query()->delete();

        $this->from(route('dashboard'))
            ->post(route('backup.import'), ['backup' => UploadedFile::fake()->createWithContent('document', $json)->mimeType('application/octet-stream')])
            ->assertSessionHasNoErrors();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_import_without_a_file_or_pasted_json_is_rejected(): void
    {
        $this->from(route('dashboard'))
            ->post(route('backup.import'), ['backup_json' => ''])
            ->assertSessionHasErrors(['backup' => 'Choose a backup file or paste the backup JSON.']);
    }

    public function test_pasted_text_that_is_not_json_is_rejected_without_touching_the_ledger(): void
    {
        Storage::fake('local');
        $this->buildLedgerTouchingEveryTable();
        $before = $this->snapshot();

        $this->from(route('dashboard'))
            ->post(route('backup.import'), ['backup_json' => '{"schema_version": 1, "expenses": ['])
            ->assertSessionHasErrors(['backup' => 'The pasted text is not valid JSON.']);

        $this->assertSame($before, $this->snapshot());
        $this->assertCount(0, Storage::disk('local')->files('backups'));
    }

    public function test_android_app_saves_the_backup_to_the_phone_downloads_folder(): void
    {
        Storage::fake('android_downloads');
        System::rememberPlatform('android');
        $this->buildLedgerTouchingEveryTable();

        $this->from(route('dashboard'))
            ->post(route('backup.save-to-device'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $files = Storage::disk('android_downloads')->files();
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/^elastic-ledger-backup-\d{4}-\d{2}-\d{2}-\d{6}\.json$/', $files[0]);
        $this->assertSame(
            app(LedgerBackupService::class)->export()['expenses'],
            json_decode(Storage::disk('android_downloads')->get($files[0]), true, 512, JSON_THROW_ON_ERROR)['expenses'],
        );
    }

    public function test_save_to_device_is_not_available_in_a_normal_browser(): void
    {
        Storage::fake('android_downloads');

        $this->post(route('backup.save-to-device'))->assertNotFound();
        $this->assertCount(0, Storage::disk('android_downloads')->files());
    }

    public function test_dashboard_tells_the_page_whether_it_runs_inside_the_android_app(): void
    {
        $this->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page->where('nativePlatform', null));

        System::rememberPlatform('android');

        $this->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page->where('nativePlatform', 'android'));
    }

    public function test_malformed_json_is_rejected_without_touching_the_ledger(): void
    {
        Storage::fake('local');
        $this->buildLedgerTouchingEveryTable();
        $before = $this->snapshot();

        $this->from(route('dashboard'))
            ->post(route('backup.import'), ['backup' => UploadedFile::fake()->createWithContent('ledger.json', '{"schema_version": 1, "expenses": [')])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['backup' => 'That file is not valid JSON.']);

        $this->assertSame($before, $this->snapshot());
        $this->assertCount(0, Storage::disk('local')->files('backups'));
    }

    public function test_structurally_invalid_backups_are_rejected_without_touching_the_ledger(): void
    {
        $this->buildLedgerTouchingEveryTable();
        $before = $this->snapshot();
        $valid = app(LedgerBackupService::class)->export();

        $firstExpenseId = $valid['expenses'][0]['id'];
        $firstSalaryId = $valid['salary_incomes'][0]['id'];

        $cases = [
            'wrong version' => [
                ['schema_version' => 99] + $valid,
                'This is not an Elastic Ledger backup, or it was made by an unsupported version.',
            ],
            'missing table' => [array_diff_key($valid, ['loans' => true]), 'The backup is missing the [loans] list.'],
            'unknown column' => [$this->withRow($valid, 'loans', 0, ['surprise' => 1]), '[loans] has an unknown column [surprise].'],
            'dangling foreign key' => [
                $this->withRow($valid, 'expenses', 0, ['category_budget_id' => 999999]),
                "[expenses] row {$firstExpenseId} points at a missing [category_budgets] record.",
            ],
            'duplicate id' => [$this->withDuplicateFirstRow($valid, 'salary_incomes'), "[salary_incomes] has duplicate id {$firstSalaryId}."],
        ];

        foreach ($cases as $label => [$payload, $message]) {
            Storage::fake('local');

            $this->from(route('dashboard'))
                ->post(route('backup.import'), ['backup' => UploadedFile::fake()->createWithContent('ledger.json', json_encode($payload))])
                ->assertRedirect(route('dashboard'))
                ->assertSessionHasErrors(['backup' => $message]);

            $this->assertSame($before, $this->snapshot(), "{$label} must leave the ledger unchanged.");
            $this->assertCount(0, Storage::disk('local')->files('backups'), "{$label} must not keep a safety copy.");
        }
    }

    public function test_backup_that_fails_mid_restore_rolls_back_to_the_current_ledger(): void
    {
        $this->buildLedgerTouchingEveryTable();
        $before = $this->snapshot();
        $payload = app(LedgerBackupService::class)->export();
        $lastExpense = array_key_last($payload['expenses']);
        unset($payload['expenses'][$lastExpense]['description']);

        try {
            app(LedgerBackupService::class)->import($payload);
            $this->fail('A row violating NOT NULL should stop the restore.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('nothing was changed', $exception->getMessage());
        }

        $this->assertSame($before, $this->snapshot());
    }

    private function buildLedgerTouchingEveryTable(): void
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

        $this->post(route('salary-settings.update'), [
            'default_net_amount_cents' => 100000,
            'payday_day' => 26,
            'weekend_rule' => 'SAT_BEFORE_SUN_AFTER',
        ])->assertSessionHas('success');

        foreach (['2026-01', '2026-02'] as $month) {
            $this->post(route('salary-incomes.store'), ['month_year' => $month, 'net_amount_cents' => 100000])->assertSessionHasNoErrors();
        }

        $january = fn (string $category): CategoryBudget => CategoryBudget::query()
            ->whereHas('salaryIncome', fn ($query) => $query->where('month_year', '2026-01'))
            ->where('category_name', $category)
            ->firstOrFail();

        $this->post(route('additional-incomes.store'), [
            'salary_income_id' => $january('Wants')->salary_income_id,
            'amount_cents' => 5000,
            'description' => 'Bonus',
            'received_date' => '2026-01-26',
        ])->assertSessionHas('success');

        // A recurring template, logged into January, then deleted to record a dismissal.
        $this->post(route('recurring-expenses.store'), [
            'category_name' => 'Fixed Needs',
            'description' => 'Rent',
            'amount_cents' => 20000,
            'day_of_month' => 5,
            'month_year' => '2026-01',
        ])->assertSessionHas('success');
        $this->delete(route('expenses.destroy', Expense::query()->whereNotNull('recurring_expense_id')->firstOrFail()));

        // A loan with a budget-funded extra payment, and a dismissed installment in February.
        $this->post(route('loans.store'), [
            'name' => 'Car loan',
            'category_name' => 'Vehicle',
            'principal_cents' => 30000,
            'calculation_mode' => LoanCalculationMode::MONTHLY_AMOUNT->value,
            'monthly_payment_cents' => 10000,
            'term_months' => 3,
            'start_month_year' => '2026-01',
            'day_of_month' => 15,
            'month_year' => '2026-01',
        ])->assertSessionHas('success');
        $loan = Loan::query()->firstOrFail();
        $this->post(route('loans.sync'), ['month_year' => '2026-02']);
        $this->post(route('loan-extra-payments.store', $loan), [
            'amount_cents' => 2500,
            'payment_date' => '2026-01-20',
            'deduct_from_budget' => true,
            'category_name' => 'Savings',
        ])->assertSessionHas('success');
        $this->delete(route('expenses.destroy', Expense::query()->where('loan_id', $loan->id)->where('loan_installment_number', 2)->firstOrFail()));

        // An overspend resolved by spreading, which writes a shock log and pending adjustments.
        $this->post(route('expenses.store'), [
            'category_budget_id' => $january('Wants')->id,
            'amount_cents' => 20000,
            'description' => 'Overspend',
            'expense_date' => '2026-01-10',
        ])->assertSessionHas('success');
        $this->post(route('shock-absorber.resolve'), [
            'category_budget_id' => $january('Wants')->id,
            'resolution_strategy' => ResolutionStrategy::SPREAD_NEXT_MONTHS->value,
            'months' => 3,
        ])->assertSessionHas('success');
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $snapshot = [];

        foreach (LedgerBackupService::TABLES as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function withRow(array $payload, string $table, int $index, array $changes): array
    {
        $payload[$table][$index] = [...$payload[$table][$index], ...$changes];

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withDuplicateFirstRow(array $payload, string $table): array
    {
        $payload[$table][] = $payload[$table][0];

        return $payload;
    }
}
