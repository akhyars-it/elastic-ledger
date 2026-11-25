<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Exports the whole ledger as a versioned JSON payload and restores it.
 *
 * Rows are copied verbatim with their original IDs, so every foreign key in the backup points at
 * the same row after a restore. Users, sessions and other framework tables are never touched.
 */
class LedgerBackupService
{
    public const int SCHEMA_VERSION = 1;

    /**
     * Ledger tables in dependency order: every table appears after the tables it references.
     * Restores insert in this order and clear in reverse.
     */
    public const array TABLES = [
        'allocation_rules',
        'salary_settings',
        'salary_incomes',
        'category_budgets',
        'recurring_expenses',
        'loans',
        'expenses',
        'shock_absorber_logs',
        'pending_budget_adjustments',
        'additional_incomes',
        'dismissed_recurring_expenses',
        'loan_extra_payments',
        'dismissed_loan_payments',
    ];

    /**
     * Foreign keys between ledger tables: [table => [column => [referenced table, nullable]]].
     */
    private const array FOREIGN_KEYS = [
        'category_budgets' => ['salary_income_id' => ['salary_incomes', false]],
        'expenses' => [
            'category_budget_id' => ['category_budgets', false],
            'recurring_expense_id' => ['recurring_expenses', true],
            'loan_id' => ['loans', true],
        ],
        'shock_absorber_logs' => ['category_budget_id' => ['category_budgets', false]],
        'pending_budget_adjustments' => ['shock_absorber_log_id' => ['shock_absorber_logs', false]],
        'additional_incomes' => ['salary_income_id' => ['salary_incomes', false]],
        'dismissed_recurring_expenses' => [
            'salary_income_id' => ['salary_incomes', false],
            'recurring_expense_id' => ['recurring_expenses', false],
        ],
        'loan_extra_payments' => [
            'loan_id' => ['loans', false],
            'expense_id' => ['expenses', true],
        ],
        'dismissed_loan_payments' => [
            'salary_income_id' => ['salary_incomes', false],
            'loan_id' => ['loans', false],
        ],
    ];

    /**
     * @return array<string, mixed>
     */
    public function export(): array
    {
        $payload = [
            'schema_version' => self::SCHEMA_VERSION,
            'exported_at' => now()->toIso8601String(),
        ];

        foreach (self::TABLES as $table) {
            $payload[$table] = DB::table($table)
                ->orderBy('id')
                ->get()
                ->map(fn (object $row): array => (array) $row)
                ->all();
        }

        return $payload;
    }

    /**
     * Replace the ledger with a backup. The payload is fully validated before anything is
     * written, and the replacement runs in one transaction, so a bad backup leaves the current
     * ledger exactly as it was.
     *
     * @param  array<mixed>  $payload
     * @return array<string, int> Restored row count per table.
     */
    public function import(array $payload): array
    {
        $tables = $this->validatedTables($payload);

        try {
            DB::transaction(function () use ($tables): void {
                foreach (array_reverse(self::TABLES) as $table) {
                    DB::table($table)->delete();
                }

                foreach (self::TABLES as $table) {
                    foreach (array_chunk($tables[$table], 100) as $rows) {
                        DB::table($table)->insert($rows);
                    }
                }
            });
        } catch (QueryException $exception) {
            throw new InvalidArgumentException('The backup could not be restored, so nothing was changed. '.$exception->getPrevious()?->getMessage());
        }

        return array_map(count(...), $tables);
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<string, list<array<string, scalar|null>>>
     */
    private function validatedTables(array $payload): array
    {
        if (($payload['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw new InvalidArgumentException('This is not an Elastic Ledger backup, or it was made by an unsupported version.');
        }

        $tables = [];
        $idsByTable = [];

        foreach (self::TABLES as $table) {
            $rows = $payload[$table] ?? null;

            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new InvalidArgumentException("The backup is missing the [{$table}] list.");
            }

            $columns = array_flip(Schema::getColumnListing($table));
            $ids = [];

            foreach ($rows as $index => $row) {
                $position = $index + 1;

                if (! is_array($row) || array_is_list($row)) {
                    throw new InvalidArgumentException("Row {$position} of [{$table}] is not a record.");
                }

                if (! is_int($row['id'] ?? null) || $row['id'] < 1) {
                    throw new InvalidArgumentException("Row {$position} of [{$table}] has no valid id.");
                }

                if (isset($ids[$row['id']])) {
                    throw new InvalidArgumentException("[{$table}] has duplicate id {$row['id']}.");
                }

                foreach ($row as $column => $value) {
                    if (! isset($columns[$column])) {
                        throw new InvalidArgumentException("[{$table}] has an unknown column [{$column}].");
                    }

                    if ($value !== null && ! is_scalar($value)) {
                        throw new InvalidArgumentException("[{$table}.{$column}] in row {$position} is not a plain value.");
                    }
                }

                $ids[$row['id']] = true;
            }

            $tables[$table] = $rows;
            $idsByTable[$table] = $ids;
        }

        $this->assertReferencesResolve($tables, $idsByTable);

        return $tables;
    }

    /**
     * Every foreign key in the backup must point at a row in the same backup.
     *
     * @param  array<string, list<array<string, scalar|null>>>  $tables
     * @param  array<string, array<int, true>>  $idsByTable
     */
    private function assertReferencesResolve(array $tables, array $idsByTable): void
    {
        foreach (self::FOREIGN_KEYS as $table => $foreignKeys) {
            foreach ($tables[$table] as $row) {
                foreach ($foreignKeys as $column => [$referencedTable, $nullable]) {
                    $value = $row[$column] ?? null;

                    if ($value === null && $nullable) {
                        continue;
                    }

                    if (! is_int($value) || ! isset($idsByTable[$referencedTable][$value])) {
                        throw new InvalidArgumentException("[{$table}] row {$row['id']} points at a missing [{$referencedTable}] record.");
                    }
                }
            }
        }
    }
}
