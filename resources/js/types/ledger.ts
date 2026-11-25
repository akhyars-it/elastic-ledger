export type BudgetStatus = 'BALANCED' | 'SURPLUS' | 'DEFICIT' | 'RESOLVED_DEFICIT';

export type ResolutionStrategy =
    | 'ABSORB_SAVINGS'
    | 'SPREAD_NEXT_MONTHS'
    | 'ROLLOVER_DEFICIT'
    | 'MANUAL_ADJUST';

export interface AllocationRuleEntry {
    category_name: string;
    percentage: number;
    priority: number;
}

export interface AllocationRule {
    id: number;
    name: string;
    is_active: boolean;
    rules_json: AllocationRuleEntry[];
    created_at?: string | null;
    updated_at?: string | null;
}

export interface Expense {
    id: number;
    category_budget_id: number;
    recurring_expense_id: number | null;
    loan_id: number | null;
    loan_installment_number: number | null;
    is_loan_extra_payment: boolean;
    amount_cents: number;
    description: string;
    expense_date: string;
    is_shock: boolean;
    created_at?: string | null;
    updated_at?: string | null;
}

export interface RecurringExpense {
    id: number;
    category_name: string;
    description: string;
    amount_cents: number;
    day_of_month: number;
    is_active: boolean;
    created_at?: string | null;
    updated_at?: string | null;
}

export interface PendingBudgetAdjustment {
    id: number;
    shock_absorber_log_id: number;
    target_month_year: string;
    category_name: string;
    delta_cents: number;
    is_applied: boolean;
    created_at?: string | null;
    updated_at?: string | null;
}

export interface ShockAbsorberLog {
    id: number;
    category_budget_id: number;
    deficit_cents: number;
    resolution_strategy: ResolutionStrategy;
    parameters_json: Record<string, unknown> | null;
    pending_budget_adjustments?: PendingBudgetAdjustment[];
    created_at?: string | null;
    updated_at?: string | null;
}

export interface CategoryBudget {
    id: number;
    salary_income_id: number;
    category_name: string;
    base_allocated_cents: number;
    adjusted_allocated_cents: number;
    actual_spent_cents: number;
    unapplied_adjustment_cents: number;
    is_retired: boolean;
    status: BudgetStatus;
    unabsorbed_deficit_cents: number;
    expenses?: Expense[];
    shock_absorber_logs?: ShockAbsorberLog[];
    created_at?: string | null;
    updated_at?: string | null;
}

export interface AdditionalIncome {
    id: number;
    salary_income_id: number;
    amount_cents: number;
    description: string;
    received_date: string;
    created_at?: string | null;
    updated_at?: string | null;
}

export interface SalarySetting {
    id: number;
    default_net_amount_cents: number;
    payday_day: number;
    weekend_rule: string;
    default_notes: string | null;
    created_at?: string | null;
    updated_at?: string | null;
}

export interface SalaryIncome {
    id: number;
    month_year: string;
    net_amount_cents: number;
    base_salary_cents: number;
    additional_income_cents: number;
    payday_date: string | null;
    notes: string | null;
    category_budgets: CategoryBudget[];
    additional_incomes?: AdditionalIncome[];
    created_at?: string | null;
    updated_at?: string | null;
}

export interface DashboardProps {
    selectedMonth: string;
    currentSalary: SalaryIncome | null;
    allocationRules: AllocationRule[];
    historicalSalaries: SalaryIncome[];
    pendingAdjustments: PendingBudgetAdjustment[];
    recurringExpenses: RecurringExpense[];
    salarySetting: SalarySetting | null;
    computedPaydayDate: string;
    loans: Loan[];
    unmatchedLoanWarnings: string[];
}

export type LoanCalculationMode = 'monthly_amount' | 'flat_rate' | 'reducing_balance';

export interface LoanExtraPayment {
    id: number;
    loan_id: number;
    expense_id: number | null;
    payment_month_year: string;
    payment_date: string;
    amount_cents: number;
    notes: string | null;
    created_at?: string | null;
    updated_at?: string | null;
}

/** A loan as the dashboard receives it: stored fields plus its schedule summarised for the selected month. */
export interface Loan {
    id: number;
    name: string;
    category_name: string;
    principal_cents: number;
    calculation_mode: LoanCalculationMode;
    interest_rate_bps: number | null;
    monthly_payment_cents: number;
    final_payment_cents: number;
    total_payable_cents: number;
    term_months: number;
    start_month_year: string;
    day_of_month: number;
    is_active: boolean;
    notes: string | null;
    extra_payments: LoanExtraPayment[];
    projected_end_month_year: string | null;
    original_end_month_year: string;
    months_saved: number;
    interest_saved_cents: number;
    remaining_balance_cents: number;
    installments_completed: number;
    projected_total_installments: number;
    total_extra_paid_cents: number;
    is_completed: boolean;
    month_scheduled_cents: number;
    month_installment_number: number | null;
    max_extra_payment_cents: number;
    created_at?: string | null;
    updated_at?: string | null;
}

export function formatRM(cents: number): string {
    const negative = cents < 0;
    const absoluteCents = Math.abs(Math.trunc(cents));
    const ringgit = Math.floor(absoluteCents / 100).toLocaleString('en-MY');
    const sen = (absoluteCents % 100).toString().padStart(2, '0');
    const formatted = `RM ${ringgit}.${sen}`;

    return negative ? `-${formatted}` : formatted;
}

export function rmToCents(rmInput: string | number): number {
    const normalized = String(rmInput).replace(/,/g, '').trim();

    if (normalized === '') {
        return 0;
    }

    return Math.round(Number(normalized) * 100);
}

export function shiftMonth(monthYear: string, offset: number): string {
    const [yearText, monthText] = monthYear.split('-');
    const year = Number(yearText);
    const month = Number(monthText);
    const shifted = new Date(Date.UTC(year, month - 1 + offset, 1));

    return `${shifted.getUTCFullYear()}-${String(shifted.getUTCMonth() + 1).padStart(2, '0')}`;
}

/** Spread range shared with ShockAbsorberService::MIN_SPREAD_MONTHS / MAX_SPREAD_MONTHS. */
export const SPREAD_MONTHS_MIN = 2;
export const SPREAD_MONTHS_MAX = 12;

/** Category names of a rule, ordered by priority (priority 1 first). */
export function categoryNamesByPriority(rule: AllocationRule | null): string[] {
    return [...(rule?.rules_json ?? [])].sort((left, right) => left.priority - right.priority).map((entry) => entry.category_name);
}

export function centsToRm(cents: number): string {
    return (cents / 100).toFixed(2);
}

/** Today's date as YYYY-MM-DD in the browser's local timezone. */
export function todayIso(): string {
    const now = new Date();

    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

/** Today's local date when viewing the current month, otherwise the first day of the month. */
export function defaultExpenseDate(monthYear: string): string {
    const today = todayIso();

    return today.startsWith(`${monthYear}-`) ? today : `${monthYear}-01`;
}

export function ordinal(day: number): string {
    const mod100 = day % 100;

    if (mod100 >= 11 && mod100 <= 13) {
        return `${day}th`;
    }

    switch (day % 10) {
        case 1:
            return `${day}st`;
        case 2:
            return `${day}nd`;
        case 3:
            return `${day}rd`;
        default:
            return `${day}th`;
    }
}

export function daysFromToday(date: string): number {
    const [todayYear, todayMonth, todayDay] = todayIso().split('-').map(Number);
    const [year, month, day] = date.split('-').map(Number);

    return Math.round((Date.UTC(year, month - 1, day) - Date.UTC(todayYear, todayMonth - 1, todayDay)) / 86400000);
}

export function resolvePaydayDate(monthYear: string, paydayDay: number, weekendRule: string): string {
    const day = Math.min(28, Math.max(1, paydayDay));
    const [year, month] = monthYear.split('-').map(Number);
    const date = new Date(Date.UTC(year, month - 1, day));

    if (weekendRule === 'SAT_BEFORE_SUN_AFTER') {
        if (date.getUTCDay() === 6) {
            date.setUTCDate(date.getUTCDate() - 1);
        } else if (date.getUTCDay() === 0) {
            date.setUTCDate(date.getUTCDate() + 1);
        }
    }

    return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}-${String(date.getUTCDate()).padStart(2, '0')}`;
}

export function formatPayday(date: string): string {
    const [year, month, day] = date.split('-').map(Number);
    const utc = new Date(Date.UTC(year, month - 1, day));
    const weekday = utc.toLocaleDateString('en-GB', { weekday: 'short', timeZone: 'UTC' });
    const monthName = utc.toLocaleDateString('en-GB', { month: 'short', timeZone: 'UTC' });

    return `${weekday}, ${day} ${monthName} ${year}`;
}

export function displayDate(value: string): string {
    return value.slice(0, 10);
}

/** The last calendar day of a YYYY-MM month as YYYY-MM-DD. */
export function lastDayOfMonth(monthYear: string): string {
    const [year, month] = monthYear.split('-').map(Number);
    const day = new Date(Date.UTC(year, month, 0)).getUTCDate();

    return `${monthYear}-${String(day).padStart(2, '0')}`;
}

/** "2026-11" → "November 2026". */
export function formatMonthLabel(monthYear: string): string {
    const [year, month] = monthYear.split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, 1)).toLocaleDateString('en-GB', { month: 'long', year: 'numeric', timeZone: 'UTC' });
}

/** "2026-11" → "Nov 2026". */
export function formatMonthShort(monthYear: string): string {
    const [year, month] = monthYear.split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, 1)).toLocaleDateString('en-GB', { month: 'short', year: 'numeric', timeZone: 'UTC' });
}

/** "2026-11-05" → "5 Nov". */
export function formatDayMonth(date: string): string {
    const [year, month, day] = date.slice(0, 10).split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, day)).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' });
}

export interface CategoryAccent {
    bar: string;
    dot: string;
    text: string;
}

/** Calm per-category accents, assigned by rule priority so a category keeps its colour. */
const CATEGORY_ACCENTS: CategoryAccent[] = [
    { bar: 'bg-sky-400', dot: 'bg-sky-400', text: 'text-sky-300' },
    { bar: 'bg-emerald-400', dot: 'bg-emerald-400', text: 'text-emerald-300' },
    { bar: 'bg-indigo-400', dot: 'bg-indigo-400', text: 'text-indigo-300' },
    { bar: 'bg-violet-400', dot: 'bg-violet-400', text: 'text-violet-300' },
    { bar: 'bg-teal-400', dot: 'bg-teal-400', text: 'text-teal-300' },
    { bar: 'bg-cyan-400', dot: 'bg-cyan-400', text: 'text-cyan-300' },
];

const NEUTRAL_ACCENT: CategoryAccent = { bar: 'bg-zinc-500', dot: 'bg-zinc-500', text: 'text-zinc-400' };

export function categoryAccent(index: number): CategoryAccent {
    return index < 0 ? NEUTRAL_ACCENT : CATEGORY_ACCENTS[index % CATEGORY_ACCENTS.length];
}

/** Share of the ceiling already spent, as a whole percentage (can exceed 100). */
export function utilizationPercent(budget: CategoryBudget): number {
    if (budget.adjusted_allocated_cents <= 0) {
        return budget.actual_spent_cents > 0 ? 100 : 0;
    }

    return Math.round((budget.actual_spent_cents / budget.adjusted_allocated_cents) * 100);
}

/** Utilization at or above this is flagged "Near cap". */
export const NEAR_CAP_PERCENT = 85;
