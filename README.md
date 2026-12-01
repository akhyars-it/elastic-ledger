# ElasticLedger

Local-first, single-user budgeting ledger for a monthly salary, in Malaysian ringgit. Each salary is split into category budgets by an allocation rule. When spending exceeds a category ceiling (a "shock"), you choose how to absorb it and the ledger carries any payback into later months.

> Local only. The routes have no login and the data model has no per-user ownership. Do not expose it on a network.

## Tech stack

- PHP 8.3+, Laravel 13, Inertia 2, Ziggy
- Vue 3, TypeScript, Vite 8, Tailwind CSS, Chart.js
- SQLite (database-backed sessions, cache, queue)
- NativePHP Mobile for an offline Android build
- PHPUnit (25 test files), Pint

## Key features

- Allocation rules (percentages and priorities); leftover sen go to the priority-1 category
- Salary settings with payday day and a weekend rule; extra income entries
- Shock resolution: absorb from another category, spread over 2-12 months, roll into next month, or raise the ceiling; undo supported
- Recurring expense templates synced into each allocated month, with per-month dismissal
- Loans with extra payments
- Dashboard with budget status, a health meter and cash-flow charts
- JSON backup export/import, including saving a backup to the device in the Android app

## Architecture notes

- Laravel monolith rendering one Inertia dashboard. Each change is a form request, validated, run in a service inside `DB::transaction()`, then redirected back.
- Services: `SalaryAllocationService`, `ShockAbsorberService`, `ExpenseService`, `RecurringExpenseService`, `LoanService`, `LedgerBackupService`.
- `CategoryBudget::statusForAmounts()` is the single source of truth for budget status.
- Money is integer sen on the server; no floats.

## Local setup

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite
php artisan migrate && php artisan db:seed
composer dev
```

Back up `database/database.sqlite` before any database command. Checks: `php artisan test --compact`, `npx vue-tsc --noEmit`, `npm run build`, `vendor/bin/pint --dirty`.

## Screenshots

Add images to `docs/screenshots/`: overview, shock resolution modal, salary tab, analytics.
