# Elastic Ledger

A local-first, single-user budgeting ledger for a monthly salary, in Malaysian ringgit (stored as sen).

Each month's salary is split into category budgets by an allocation rule. When spending in a category goes over its ceiling (a "shock"), you choose how to absorb it, and the ledger records the choice and carries any payback into future months.

> **Local only.** The ledger routes have no login and the data model has no per-user ownership. Do not expose this app on a network until the deployment hardening phase is done.

## Concepts

| Term | Meaning |
|---|---|
| Allocation rule | A set of categories with percentages (summing to 100) and priorities. One rule is active. Leftover sen from the split go to the priority-1 category. |
| Category budget | One category in one month. `base_allocated_cents` comes straight from the rule; `adjusted_allocated_cents` is the live ceiling after shock resolutions and paybacks. |
| Deficit / shock | Spending above the adjusted ceiling. The expense that crossed it is flagged as a shock. |
| Resolution | Absorb from another category, spread over the next 2–12 months, roll the whole deficit into next month, or raise the ceiling manually. |
| Pending adjustment | A scheduled payback (negative delta) for a future month. It is applied as soon as that month is allocated, or immediately if it already is. Paybacks larger than a ceiling are recorded as `unapplied_adjustment_cents` instead of vanishing. |
| Recurring template | A commitment logged automatically into every allocated month. Deleting its expense from a month dismisses it for that month only. |
| Retired category | A category that left the active rule but still holds expenses or shock history. It keeps its records, gets no share of the split, and is labelled on the dashboard. Empty ones are removed on rule switch. |

Budget status is computed in one place, `CategoryBudget::statusForAmounts()`: `DEFICIT` when spent > ceiling, `RESOLVED_DEFICIT` when a shock resolution exists and it is no longer over, `SURPLUS` when some spending is below the ceiling, otherwise `BALANCED`.

## Stack

- PHP 8.4 (≥ 8.3), Laravel 13, Inertia v2, Ziggy
- Vue 3 + TypeScript, Vite 8, Tailwind CSS v3 (via PostCSS), Chart.js
- SQLite (`database/database.sqlite`), with database-backed sessions, cache and queue
- PHPUnit 12, Laravel Pint, Laravel Boost (AI tooling)
- Timezone: `Asia/Kuala_Lumpur` (override with `APP_TIMEZONE`)

## Architecture

A Laravel monolith that renders one Inertia page. Every change is a form post that validates in a FormRequest, runs in a service inside `DB::transaction()`, and redirects back so the dashboard re-renders.

```
app/Services/SalaryAllocationService.php   Split, ceiling recalculation, rule switching, month deletion
app/Services/ShockAbsorberService.php      The four resolution strategies and undo
app/Services/ExpenseService.php            Log and delete expenses (with recurring dismissal)
app/Services/RecurringExpenseService.php   Idempotent recurring sync into a month
app/Models/CategoryBudget.php              Single source of truth for budget status
routes/web.php                             All ledger routes (/ redirects to /dashboard)
resources/js/Pages/Dashboard.vue           Page shell: header, tabs, flash, shock banner
resources/js/Components/Ledger/            OverviewTab, RecurringRulesTab, SalaryTab, AnalyticsTab,
                                           ShockResolutionModal, ElasticHealthMeter, CashFlowChart
resources/js/types/ledger.ts               Domain types and money/date helpers
```

Money is always an integer number of sen on the server. Never use floats for amounts.

## Running locally

Requirements: PHP ≥ 8.3 with the SQLite extension, Composer, Node 22+.

First-time setup:

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan db:seed
npm install
```

`db:seed` creates the three allocation rules and, only when the ledger is empty, demo months for 2026-09 and 2026-10. It also creates `test@example.com` / `password` for the (currently unused) Breeze login.

Start everything (server, queue, logs and Vite):

```bash
composer dev
```

Then open http://127.0.0.1:8000.

## Protecting your data

`database/database.sqlite` is gitignored and holds your real ledger. Back it up before any database command:

```bash
cp database/database.sqlite "database/database.sqlite.backup-$(date +%F)"
```

- Schema changes must be additive migrations applied with `php artisan migrate`.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `db:wipe` against it.

## Checks

```bash
php artisan test --compact
npx vue-tsc --noEmit
npm run build
vendor/bin/pint --dirty
```

Tests run against in-memory SQLite (see `phpunit.xml`) and never touch `database/database.sqlite`.
