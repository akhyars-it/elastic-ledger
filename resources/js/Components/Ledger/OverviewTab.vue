<script setup lang="ts">
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import {
    categoryAccent,
    categoryNamesByPriority,
    daysFromToday,
    defaultExpenseDate,
    formatDayMonth,
    formatPayday,
    formatRM,
    lastDayOfMonth,
    NEAR_CAP_PERCENT,
    ordinal,
    resolvePaydayDate,
    rmToCents,
    shiftMonth,
    utilizationPercent,
    type AllocationRule,
    type CategoryBudget,
    type SalarySetting,
} from '@/types/ledger';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type CardTone = 'over' | 'near' | 'healthy';

const props = defineProps<{
    selectedMonth: string;
    budgets: CategoryBudget[];
    activeRule: AllocationRule | null;
    salarySetting: SalarySetting | null;
    computedPaydayDate: string;
}>();

const emit = defineEmits<{
    openShock: [budget: CategoryBudget];
}>();

const expenseAmountRm = ref('');
const expenseFilter = ref('All');

const expenseForm = useForm({
    category_budget_id: 0,
    amount_cents: 0,
    description: '',
    expense_date: '',
});

const categoryOrder = computed(() => categoryNamesByPriority(props.activeRule));

/**
 * The lowest-priority category in the active rule is treated as the discretionary one for the
 * per-day allowance.
 */
const discretionaryBudget = computed(() => {
    const discretionaryName = categoryOrder.value.at(-1);

    return props.budgets.find((budget) => budget.category_name === discretionaryName) ?? null;
});

const totalCeilingCents = computed(() => props.budgets.reduce((sum, budget) => sum + budget.adjusted_allocated_cents, 0));

const paydayCountdown = computed(() => {
    const paydayDay = props.salarySetting?.payday_day ?? 26;
    const weekendRule = props.salarySetting?.weekend_rule ?? 'SAT_BEFORE_SUN_AFTER';
    let paydayDate = props.computedPaydayDate;
    let paydayMonth = props.selectedMonth;

    if (daysFromToday(paydayDate) < 0) {
        paydayMonth = shiftMonth(props.selectedMonth, 1);
        paydayDate = resolvePaydayDate(paydayMonth, paydayDay, weekendRule);
    }

    const daysUntilPayday = daysFromToday(paydayDate);
    const divisor = Math.max(1, daysUntilPayday);
    const totalRemainingCents = props.budgets.reduce(
        (sum, budget) => sum + (budget.adjusted_allocated_cents - budget.actual_spent_cents),
        0,
    );
    const discretionary = discretionaryBudget.value;
    const discretionaryRemainingCents = discretionary ? discretionary.adjusted_allocated_cents - discretionary.actual_spent_cents : 0;

    return {
        dateText: formatPayday(paydayDate),
        when: daysUntilPayday === 0 ? 'today' : daysUntilPayday === 1 ? 'in 1 day' : `in ${daysUntilPayday} days`,
        shiftedFrom: shiftedFromLabel(paydayDate, paydayMonth, paydayDay),
        daysUntilPayday,
        totalRemainingCents,
        unspentPercent: totalCeilingCents.value > 0 ? Math.round((totalRemainingCents / totalCeilingCents.value) * 100) : 0,
        safeDailyCents: Math.trunc(totalRemainingCents / divisor),
        discretionaryDailyCents: Math.trunc(discretionaryRemainingCents / divisor),
    };
});

const expenseFilters = computed(() => ['All', ...props.budgets.map((budget) => budget.category_name)]);

const transactions = computed(() =>
    props.budgets
        .flatMap((budget) =>
            (budget.expenses ?? []).map((expense) => ({
                ...expense,
                category_name: budget.category_name,
            })),
        )
        .sort((left, right) => right.expense_date.localeCompare(left.expense_date)),
);

const filteredTransactions = computed(() =>
    expenseFilter.value === 'All'
        ? transactions.value
        : transactions.value.filter((expense) => expense.category_name === expenseFilter.value),
);

function resetExpenseForm(): void {
    expenseForm.category_budget_id = props.budgets[0]?.id ?? 0;
    expenseForm.expense_date = defaultExpenseDate(props.selectedMonth);
    expenseForm.description = '';
    expenseAmountRm.value = '';
}

watch(() => [props.selectedMonth, props.budgets[0]?.id ?? null] as const, resetExpenseForm, { immediate: true });

watch(expenseFilters, (filters) => {
    if (!filters.includes(expenseFilter.value)) {
        expenseFilter.value = 'All';
    }
});

/** When the weekend rule moved payday, describe the original date; otherwise null. */
function shiftedFromLabel(date: string, monthYear: string, paydayDay: number): string | null {
    if (Number(date.slice(8, 10)) === paydayDay) {
        return null;
    }

    const original = new Date(Date.UTC(Number(monthYear.slice(0, 4)), Number(monthYear.slice(5, 7)) - 1, paydayDay));
    const originalWeekday = original.toLocaleDateString('en-GB', { weekday: 'short', timeZone: 'UTC' });

    return `Shifted from ${originalWeekday} ${ordinal(paydayDay)}`;
}

function submitExpense(): void {
    expenseForm.amount_cents = rmToCents(expenseAmountRm.value);
    expenseForm.post(route('expenses.store'), {
        preserveScroll: true,
        onSuccess: () => {
            expenseAmountRm.value = '';
            expenseForm.reset('description', 'amount_cents');
        },
    });
}

function deleteExpense(expenseId: number): void {
    router.delete(route('expenses.destroy', expenseId), { preserveScroll: true });
}

function percentageFor(categoryName: string): number | null {
    const entry = props.activeRule?.rules_json.find((rule) => rule.category_name === categoryName);

    return entry?.percentage ?? null;
}

function cardTone(budget: CategoryBudget): CardTone {
    if (budget.unabsorbed_deficit_cents > 0) {
        return 'over';
    }

    return utilizationPercent(budget) >= NEAR_CAP_PERCENT ? 'near' : 'healthy';
}

function accentFor(budget: CategoryBudget) {
    return categoryAccent(budget.is_retired ? -1 : categoryOrder.value.indexOf(budget.category_name));
}

function barClass(budget: CategoryBudget): string {
    const tone = cardTone(budget);

    if (tone === 'over') {
        return 'bg-rose-400';
    }

    return tone === 'near' ? 'bg-amber-300' : accentFor(budget).bar;
}

const cardBorder: Record<CardTone, string> = {
    over: 'border-rose-500/30',
    near: 'border-amber-500/25',
    healthy: 'border-white/[0.08]',
};

function statusLabel(budget: CategoryBudget): string {
    return budget.status.charAt(0) + budget.status.slice(1).toLowerCase().replaceAll('_', ' ');
}
</script>

<template>
    <div class="space-y-6">
        <section
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-500/15 bg-emerald-500/[0.05] px-4 py-2.5"
        >
            <p class="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-sm text-zinc-200">
                <span class="relative flex h-2 w-2">
                    <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-40" />
                    <span class="relative inline-flex h-2 w-2 rounded-full bg-emerald-400" />
                </span>
                <span class="text-zinc-400">Payday</span>
                <span class="font-medium tabular-nums">{{ paydayCountdown.dateText }}</span>
                <span class="el-pill-positive">{{ paydayCountdown.when }}</span>
                <span v-if="paydayCountdown.shiftedFrom" class="text-xs text-zinc-500">{{ paydayCountdown.shiftedFrom }}</span>
            </p>
            <p v-if="activeRule" class="text-xs text-zinc-500">
                Rule <span class="text-zinc-300">{{ activeRule.name }}</span>
            </p>
        </section>

        <section class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <div class="el-card p-5 sm:p-6">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-sm font-medium text-zinc-400">Total remaining buffer</p>
                    <span v-if="budgets.length > 0" class="el-pill-neutral">{{ paydayCountdown.unspentPercent }}% unspent</span>
                </div>
                <p class="mt-3 font-display text-3xl font-bold tracking-tight text-zinc-50 tabular-nums sm:text-4xl">
                    {{ formatRM(paydayCountdown.totalRemainingCents) }}
                </p>
                <p class="mt-2 text-xs text-zinc-500 tabular-nums">of {{ formatRM(totalCeilingCents) }} effective ceiling this month</p>
            </div>
            <div class="el-card p-5 sm:p-6">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-sm font-medium text-zinc-400">Safe daily spend</p>
                    <span class="el-pill-neutral">
                        {{ paydayCountdown.daysUntilPayday <= 0 ? 'Payday today' : `${paydayCountdown.daysUntilPayday} ${paydayCountdown.daysUntilPayday === 1 ? 'day' : 'days'} to payday` }}
                    </span>
                </div>
                <p class="mt-3 font-display text-3xl font-bold tracking-tight text-zinc-50 tabular-nums sm:text-4xl">
                    {{ formatRM(paydayCountdown.safeDailyCents) }}<span class="ml-1 text-base font-medium text-zinc-500">/ day</span>
                </p>
                <p v-if="discretionaryBudget" class="mt-2 text-xs text-zinc-500 tabular-nums">
                    {{ discretionaryBudget.category_name }} allowance
                    <span class="text-zinc-300">{{ formatRM(paydayCountdown.discretionaryDailyCents) }} / day</span>
                </p>
            </div>
        </section>

        <section v-if="budgets.length === 0" class="el-card border-dashed p-10 text-center">
            <p class="font-display font-semibold text-zinc-200">No ledger for this month yet</p>
            <p class="mt-1 text-sm text-zinc-500">Allocate a salary on the Salary &amp; Inflows tab to open the category ceilings.</p>
        </section>

        <section v-else class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article v-for="budget in budgets" :key="budget.id" class="el-card flex flex-col p-5" :class="cardBorder[cardTone(budget)]">
                <div class="flex items-start justify-between gap-2">
                    <h3 class="flex items-center gap-2 font-display text-sm font-semibold tracking-tight text-zinc-100">
                        <span class="h-2 w-2 rounded-full" :class="accentFor(budget).dot" />
                        {{ budget.category_name }}
                        <span v-if="percentageFor(budget.category_name) !== null" class="text-xs font-medium text-zinc-500 tabular-nums">
                            {{ percentageFor(budget.category_name) }}%
                        </span>
                    </h3>
                    <span v-if="cardTone(budget) === 'over'" class="el-pill-danger">Over budget</span>
                    <span v-else-if="cardTone(budget) === 'near'" class="el-pill-warning">Near cap</span>
                    <span v-else-if="budget.status === 'RESOLVED_DEFICIT'" class="el-pill-warning">Resolved</span>
                    <span v-else class="el-pill-neutral">{{ statusLabel(budget) }}</span>
                </div>

                <p v-if="budget.is_retired" class="mt-2 text-xs text-amber-300/90">
                    Retired: not in the active rule. Kept because it holds expenses; it gets no share of the split.
                </p>

                <p class="mt-4 text-xs text-zinc-500">Remaining buffer</p>
                <p
                    class="mt-1 font-display text-2xl font-bold tracking-tight tabular-nums"
                    :class="cardTone(budget) === 'over' ? 'text-rose-400' : 'text-zinc-50'"
                >
                    {{ formatRM(budget.adjusted_allocated_cents - budget.actual_spent_cents) }}
                </p>

                <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-white/[0.06]">
                    <div class="h-full rounded-full transition-all" :class="barClass(budget)" :style="{ width: `${Math.min(100, utilizationPercent(budget))}%` }" />
                </div>
                <p class="mt-1.5 text-xs text-zinc-500 tabular-nums">{{ utilizationPercent(budget) }}% of ceiling used</p>

                <dl class="mt-4 divide-y divide-white/[0.06] border-t border-white/[0.06] text-sm">
                    <div class="flex justify-between gap-3 py-2">
                        <dt class="text-zinc-500">Base allocation</dt>
                        <dd class="text-zinc-300 tabular-nums">{{ formatRM(budget.base_allocated_cents) }}</dd>
                    </div>
                    <div v-if="budget.adjusted_allocated_cents !== budget.base_allocated_cents" class="flex justify-between gap-3 py-2">
                        <dt class="text-zinc-500">Effective ceiling</dt>
                        <dd class="text-zinc-300 tabular-nums">{{ formatRM(budget.adjusted_allocated_cents) }}</dd>
                    </div>
                    <div class="flex justify-between gap-3 py-2">
                        <dt class="text-zinc-500">Actual spent</dt>
                        <dd class="text-zinc-300 tabular-nums">{{ formatRM(budget.actual_spent_cents) }}</dd>
                    </div>
                </dl>

                <p v-if="budget.status === 'RESOLVED_DEFICIT'" class="mt-2 text-xs text-zinc-500 tabular-nums">
                    Ceiling {{ formatRM(budget.adjusted_allocated_cents - budget.base_allocated_cents) }} from the base rule after a shock resolution.
                </p>

                <p v-if="budget.unapplied_adjustment_cents > 0" class="mt-2 flex gap-1.5 text-xs text-amber-300/90 tabular-nums">
                    <LedgerIcon name="alert" :size="14" class="mt-px" />
                    {{ formatRM(budget.unapplied_adjustment_cents) }} of scheduled paybacks exceeds this ceiling and could not be deducted.
                </p>

                <button
                    v-if="budget.unabsorbed_deficit_cents > 0"
                    type="button"
                    class="el-btn-danger mt-4 w-full"
                    @click="emit('openShock', budget)"
                >
                    Resolve {{ formatRM(budget.unabsorbed_deficit_cents) }} shock
                </button>
            </article>
        </section>

        <section class="grid grid-cols-1 items-start gap-6 lg:grid-cols-12">
            <form class="el-card p-5 sm:p-6 lg:sticky lg:top-32 lg:col-span-5 xl:top-24" @submit.prevent="submitExpense">
                <h2 class="el-heading">Log expense</h2>
                <p class="el-subtle mt-1">Spending above a ceiling is flagged as a shock.</p>

                <div class="mt-5 grid gap-4">
                    <label class="el-label">
                        Category
                        <select v-model.number="expenseForm.category_budget_id" class="el-input" :disabled="budgets.length === 0">
                            <option v-for="budget in budgets" :key="budget.id" :value="budget.id">
                                {{ budget.category_name }}
                            </option>
                        </select>
                    </label>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="el-label">
                            Amount
                            <span class="relative block">
                                <span class="pointer-events-none absolute inset-y-0 left-3 top-1.5 flex items-center text-sm text-zinc-500">RM</span>
                                <input v-model="expenseAmountRm" type="number" min="0.01" step="0.01" required placeholder="0.00" class="el-input pl-11" />
                            </span>
                        </label>
                        <label class="el-label">
                            Date
                            <input
                                v-model="expenseForm.expense_date"
                                type="date"
                                :min="`${selectedMonth}-01`"
                                :max="lastDayOfMonth(selectedMonth)"
                                required
                                class="el-input [color-scheme:dark]"
                            />
                        </label>
                    </div>
                    <label class="el-label">
                        Description
                        <input v-model="expenseForm.description" type="text" maxlength="255" required placeholder="What was it for?" class="el-input" />
                    </label>
                </div>

                <div class="mt-3 grid gap-1 text-sm text-rose-400">
                    <p v-if="expenseForm.errors.amount_cents">{{ expenseForm.errors.amount_cents }}</p>
                    <p v-if="expenseForm.errors.description">{{ expenseForm.errors.description }}</p>
                    <p v-if="expenseForm.errors.expense_date">{{ expenseForm.errors.expense_date }}</p>
                </div>

                <button type="submit" class="el-btn-primary mt-3 w-full" :disabled="expenseForm.processing || budgets.length === 0">
                    Log expense
                </button>
            </form>

            <div class="el-card lg:col-span-7">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-white/[0.06] px-5 py-4 sm:px-6">
                    <div>
                        <h2 class="el-heading">This month</h2>
                        <p class="el-subtle mt-0.5 tabular-nums">{{ filteredTransactions.length }} {{ filteredTransactions.length === 1 ? 'entry' : 'entries' }}</p>
                    </div>
                    <div class="flex max-w-full gap-1 overflow-x-auto rounded-lg border border-white/[0.07] bg-obsidian-recessed p-0.5">
                        <button
                            v-for="filter in expenseFilters"
                            :key="filter"
                            type="button"
                            class="h-7 whitespace-nowrap rounded-md px-2.5 text-xs transition"
                            :class="expenseFilter === filter ? 'bg-white/[0.09] font-semibold text-zinc-50' : 'font-medium text-zinc-500 hover:text-zinc-200'"
                            @click="expenseFilter = filter"
                        >
                            {{ filter }}
                        </button>
                    </div>
                </div>

                <p v-if="filteredTransactions.length === 0" class="px-6 py-10 text-center text-sm text-zinc-500">No expenses logged.</p>
                <ul v-else class="divide-y divide-white/[0.05]">
                    <li
                        v-for="expense in filteredTransactions"
                        :key="expense.id"
                        class="group flex items-center justify-between gap-3 px-5 py-3 transition hover:bg-white/[0.02] sm:px-6"
                    >
                        <div class="min-w-0">
                            <p class="flex flex-wrap items-center gap-1.5 text-sm font-medium text-zinc-100">
                                <span class="truncate">{{ expense.description }}</span>
                                <span v-if="expense.recurring_expense_id !== null" class="el-pill-neutral">
                                    <LedgerIcon name="repeat" :size="11" />
                                    Auto
                                </span>
                                <span v-if="expense.is_loan_extra_payment" class="el-pill-positive">Loan extra</span>
                                <span v-else-if="expense.loan_installment_number !== null" class="el-pill-neutral">
                                    Loan · {{ expense.loan_installment_number }}
                                </span>
                                <span v-if="expense.is_shock" class="el-pill-danger">Shock</span>
                            </p>
                            <p class="mt-0.5 text-xs text-zinc-500 tabular-nums">{{ expense.category_name }} · {{ formatDayMonth(expense.expense_date) }}</p>
                        </div>
                        <div class="flex shrink-0 items-center gap-1">
                            <span class="text-sm font-semibold text-zinc-100 tabular-nums">{{ formatRM(expense.amount_cents) }}</span>
                            <button
                                type="button"
                                class="el-btn-ghost-danger w-8 px-0 text-zinc-600"
                                :aria-label="`Delete ${expense.description}`"
                                title="Delete expense"
                                @click="deleteExpense(expense.id)"
                            >
                                <LedgerIcon name="trash" :size="15" />
                            </button>
                        </div>
                    </li>
                </ul>
            </div>
        </section>
    </div>
</template>
