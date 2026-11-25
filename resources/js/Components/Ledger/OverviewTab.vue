<script setup lang="ts">
import {
    categoryNamesByPriority,
    daysFromToday,
    defaultExpenseDate,
    displayDate,
    formatPayday,
    formatRM,
    lastDayOfMonth,
    ordinal,
    resolvePaydayDate,
    rmToCents,
    shiftMonth,
    type AllocationRule,
    type CategoryBudget,
    type SalarySetting,
} from '@/types/ledger';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type Tone = 'emerald' | 'sky' | 'rose' | 'amber';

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

/**
 * The lowest-priority category in the active rule is treated as the discretionary one for the
 * per-day allowance.
 */
const discretionaryBudget = computed(() => {
    const discretionaryName = categoryNamesByPriority(props.activeRule).at(-1);

    return props.budgets.find((budget) => budget.category_name === discretionaryName) ?? null;
});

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
        label: paydayStatusLabel(paydayDate, paydayMonth, paydayDay, daysUntilPayday),
        totalRemainingCents,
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

function paydayStatusLabel(date: string, monthYear: string, paydayDay: number, daysUntilPayday: number): string {
    const formatted = formatPayday(date);
    const resolvedDay = Number(date.slice(8, 10));
    const when = daysUntilPayday === 0 ? 'today' : daysUntilPayday === 1 ? 'in 1 day' : `in ${daysUntilPayday} days`;

    if (resolvedDay === paydayDay) {
        return `📅 Payday: ${formatted} (${when})`;
    }

    const original = new Date(Date.UTC(Number(monthYear.slice(0, 4)), Number(monthYear.slice(5, 7)) - 1, paydayDay));
    const originalWeekday = original.toLocaleDateString('en-GB', { weekday: 'short', timeZone: 'UTC' });

    return `📅 Payday: ${formatted} (Shifted from ${originalWeekday} ${ordinal(paydayDay)}, ${when})`;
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

function spentPercent(budget: CategoryBudget): number {
    if (budget.adjusted_allocated_cents <= 0) {
        return 0;
    }

    return Math.min(100, Math.round((budget.actual_spent_cents / budget.adjusted_allocated_cents) * 100));
}

function tone(budget: CategoryBudget): Tone {
    const ratio = budget.adjusted_allocated_cents <= 0 ? 1 : budget.actual_spent_cents / budget.adjusted_allocated_cents;

    if (budget.unabsorbed_deficit_cents > 0 || budget.status === 'DEFICIT') {
        return 'rose';
    }

    if (budget.status === 'RESOLVED_DEFICIT') {
        return 'amber';
    }

    if (budget.status === 'SURPLUS' && ratio < 0.8) {
        return 'sky';
    }

    return 'emerald';
}

const toneClass: Record<Tone, string> = {
    emerald: 'border-emerald-500/40 text-emerald-300',
    sky: 'border-sky-500/40 text-sky-300',
    rose: 'border-rose-500 text-rose-200',
    amber: 'border-amber-400/50 text-amber-200',
};

const barClass: Record<Tone, string> = {
    emerald: 'bg-emerald-400',
    sky: 'bg-sky-400',
    rose: 'bg-rose-400',
    amber: 'bg-amber-300',
};
</script>

<template>
    <div class="space-y-6">
        <section class="grid gap-3 md:grid-cols-3">
            <div class="rounded-2xl border border-emerald-500/40 bg-emerald-500/10 p-4 md:col-span-3">
                <p class="text-sm font-semibold text-emerald-100">{{ paydayCountdown.label }}</p>
            </div>
            <div class="rounded-2xl border border-slate-800 bg-slate-900 p-4">
                <p class="text-xs tracking-wide text-slate-400 uppercase">Total remaining buffer</p>
                <p class="mt-2 text-2xl font-semibold text-white">{{ formatRM(paydayCountdown.totalRemainingCents) }}</p>
            </div>
            <div class="rounded-2xl border border-slate-800 bg-slate-900 p-4 md:col-span-2">
                <p class="text-xs tracking-wide text-slate-400 uppercase">Safe daily spend</p>
                <p class="mt-2 text-2xl font-semibold text-white">{{ formatRM(paydayCountdown.safeDailyCents) }} / day</p>
                <p v-if="discretionaryBudget" class="mt-1 text-sm text-slate-400">
                    {{ discretionaryBudget.category_name }} {{ formatRM(paydayCountdown.discretionaryDailyCents) }} / day
                </p>
            </div>
        </section>

        <section v-if="budgets.length === 0" class="rounded-2xl border border-dashed border-slate-700 p-8 text-center text-slate-400">
            Allocate {{ selectedMonth }} to open the category ceilings.
        </section>

        <section v-else class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            <article
                v-for="budget in budgets"
                :key="budget.id"
                class="relative rounded-2xl border bg-slate-900 p-4"
                :class="toneClass[tone(budget)]"
            >
                <div v-if="tone(budget) === 'rose'" class="pointer-events-none absolute inset-0 animate-pulse rounded-2xl border-2 border-rose-500" />
                <div class="flex items-start justify-between gap-3">
                    <h3 class="font-semibold text-white">
                        {{ budget.category_name }}
                        <span
                            v-if="percentageFor(budget.category_name) !== null"
                            class="ml-2 rounded-full bg-slate-800 px-2 py-0.5 text-[11px] font-medium text-slate-200"
                        >
                            {{ percentageFor(budget.category_name) }}%
                        </span>
                    </h3>
                    <span class="rounded-full border px-2 py-0.5 text-[11px] tracking-wide uppercase" :class="toneClass[tone(budget)]">
                        {{ budget.status.replaceAll('_', ' ') }}
                    </span>
                </div>

                <p v-if="budget.is_retired" class="mt-2 text-xs text-amber-200">
                    Retired: not in the active rule. Kept because it holds expenses; it gets no share of the split.
                </p>

                <div class="mt-4 h-2 overflow-hidden rounded-full bg-slate-800">
                    <div class="h-full" :class="barClass[tone(budget)]" :style="{ width: `${spentPercent(budget)}%` }" />
                </div>
                <p class="mt-1 text-xs text-slate-500">{{ spentPercent(budget) }}% of effective ceiling</p>

                <dl class="mt-4 space-y-1 text-sm">
                    <div class="flex justify-between gap-3">
                        <dt class="text-slate-500">Base rule allocation</dt>
                        <dd>{{ formatRM(budget.base_allocated_cents) }}</dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt class="text-slate-500">Effective ceiling</dt>
                        <dd>{{ formatRM(budget.adjusted_allocated_cents) }}</dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt class="text-slate-500">Actual spent</dt>
                        <dd>{{ formatRM(budget.actual_spent_cents) }}</dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt class="text-slate-500">Remaining buffer</dt>
                        <dd>{{ formatRM(budget.adjusted_allocated_cents - budget.actual_spent_cents) }}</dd>
                    </div>
                </dl>

                <p v-if="budget.status === 'RESOLVED_DEFICIT'" class="mt-3 text-xs text-amber-200">
                    Ceiling change {{ formatRM(budget.adjusted_allocated_cents - budget.base_allocated_cents) }}
                    from the base rule.
                </p>

                <p v-if="budget.unapplied_adjustment_cents > 0" class="mt-3 text-xs text-amber-200">
                    ⚠ {{ formatRM(budget.unapplied_adjustment_cents) }} of scheduled paybacks exceeds this ceiling and could not be deducted.
                </p>

                <button
                    v-if="budget.unabsorbed_deficit_cents > 0"
                    type="button"
                    class="relative mt-4 w-full rounded-lg bg-rose-500 px-3 py-2 text-sm font-semibold text-white"
                    @click="emit('openShock', budget)"
                >
                    Resolve shock deficit
                </button>
            </article>
        </section>

        <section class="grid gap-4 lg:grid-cols-2">
            <form class="rounded-2xl border border-slate-800 bg-slate-900 p-5" @submit.prevent="submitExpense">
                <h2 class="text-sm font-semibold tracking-wide text-slate-300 uppercase">Log expense</h2>
                <div class="mt-4 grid gap-3">
                    <label class="text-xs tracking-wide text-slate-400 uppercase">
                        Category
                        <select
                            v-model.number="expenseForm.category_budget_id"
                            class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                            :disabled="budgets.length === 0"
                        >
                            <option v-for="budget in budgets" :key="budget.id" :value="budget.id">
                                {{ budget.category_name }}
                            </option>
                        </select>
                    </label>
                    <label class="text-xs tracking-wide text-slate-400 uppercase">
                        Amount (RM)
                        <input
                            v-model="expenseAmountRm"
                            type="number"
                            min="0.01"
                            step="0.01"
                            required
                            class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                        />
                    </label>
                    <label class="text-xs tracking-wide text-slate-400 uppercase">
                        Description
                        <input
                            v-model="expenseForm.description"
                            type="text"
                            maxlength="255"
                            required
                            class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                        />
                    </label>
                    <label class="text-xs tracking-wide text-slate-400 uppercase">
                        Date
                        <input
                            v-model="expenseForm.expense_date"
                            type="date"
                            :min="`${selectedMonth}-01`"
                            :max="lastDayOfMonth(selectedMonth)"
                            required
                            class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                        />
                    </label>
                </div>
                <p v-if="expenseForm.errors.amount_cents" class="mt-2 text-sm text-rose-300">{{ expenseForm.errors.amount_cents }}</p>
                <p v-if="expenseForm.errors.description" class="mt-2 text-sm text-rose-300">{{ expenseForm.errors.description }}</p>
                <p v-if="expenseForm.errors.expense_date" class="mt-2 text-sm text-rose-300">{{ expenseForm.errors.expense_date }}</p>
                <button
                    type="submit"
                    class="mt-4 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-950 disabled:opacity-60"
                    :disabled="expenseForm.processing || budgets.length === 0"
                >
                    Log expense
                </button>
            </form>

            <div class="rounded-2xl border border-slate-800 bg-slate-900 p-5">
                <h2 class="text-sm font-semibold tracking-wide text-slate-300 uppercase">This month</h2>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button
                        v-for="filter in expenseFilters"
                        :key="filter"
                        type="button"
                        class="rounded-full border px-3 py-1 text-xs font-semibold"
                        :class="
                            expenseFilter === filter
                                ? 'border-emerald-400 bg-emerald-400/10 text-emerald-100'
                                : 'border-slate-700 text-slate-300'
                        "
                        @click="expenseFilter = filter"
                    >
                        {{ filter }}
                    </button>
                </div>
                <ul class="mt-4 space-y-2">
                    <li v-if="filteredTransactions.length === 0" class="text-sm text-slate-500">No expenses logged.</li>
                    <li
                        v-for="expense in filteredTransactions"
                        :key="expense.id"
                        class="flex items-center justify-between gap-3 rounded-xl border border-slate-800 px-3 py-2 text-sm"
                    >
                        <span>
                            <span class="block text-white">
                                {{ expense.description }}
                                <span
                                    v-if="expense.recurring_expense_id !== null"
                                    class="ml-2 rounded-full bg-slate-800 px-2 py-0.5 text-[11px] font-medium text-emerald-200"
                                >
                                    🔁 AUTO
                                </span>
                            </span>
                            <span class="text-xs text-slate-500">
                                {{ expense.category_name }} · {{ displayDate(expense.expense_date) }}
                            </span>
                        </span>
                        <span class="flex items-center gap-3 text-right">
                            <span>
                                <span class="block">{{ formatRM(expense.amount_cents) }}</span>
                                <span v-if="expense.is_shock" class="text-xs font-semibold text-rose-300">⚡ SHOCK</span>
                            </span>
                            <button
                                type="button"
                                class="rounded-md border border-rose-500/40 px-2 py-1 text-xs font-semibold text-rose-300"
                                @click="deleteExpense(expense.id)"
                            >
                                Delete
                            </button>
                        </span>
                    </li>
                </ul>
            </div>
        </section>
    </div>
</template>
