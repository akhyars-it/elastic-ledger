<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import { formatMonthShort, formatRM, shiftMonth, SPREAD_MONTHS_MAX, SPREAD_MONTHS_MIN, type CategoryBudget, type ResolutionStrategy } from '@/types/ledger';

const props = defineProps<{
    show: boolean;
    budget: CategoryBudget | null;
    budgets: CategoryBudget[];
    selectedMonth: string;
}>();

const emit = defineEmits<{
    close: [];
}>();

const page = usePage();

const form = useForm({
    category_budget_id: 0,
    resolution_strategy: 'ABSORB_SAVINGS' as ResolutionStrategy,
    months: 3,
    source_category: '',
});

const strategies: Array<{ value: ResolutionStrategy; title: string; detail: string }> = [
    {
        value: 'ABSORB_SAVINGS',
        title: 'Absorb from another category',
        detail: 'Move unspent ceiling from another category into this one.',
    },
    {
        value: 'SPREAD_NEXT_MONTHS',
        title: 'Spread over future months',
        detail: `Borrow from the next ${SPREAD_MONTHS_MIN}–${SPREAD_MONTHS_MAX} months.`,
    },
    {
        value: 'ROLLOVER_DEFICIT',
        title: 'Roll into next month',
        detail: 'Deduct the full deficit from next month.',
    },
    {
        value: 'MANUAL_ADJUST',
        title: 'Manual ceiling increase',
        detail: 'Cover it once, with no future deduction.',
    },
];

function availableCents(budget: CategoryBudget): number {
    return budget.adjusted_allocated_cents - budget.actual_spent_cents;
}

/** Every other category in the month, most unspent buffer first. */
const sourceOptions = computed(() =>
    props.budgets
        .filter((candidate) => candidate.id !== props.budget?.id)
        .sort((left, right) => availableCents(right) - availableCents(left)),
);

const sourceBudget = computed(() => sourceOptions.value.find((candidate) => candidate.category_name === form.source_category) ?? null);

const sourceAvailableCents = computed(() => (sourceBudget.value ? availableCents(sourceBudget.value) : 0));

const canAbsorb = computed(() => {
    if (!props.budget || !sourceBudget.value) {
        return false;
    }

    return sourceAvailableCents.value >= props.budget.unabsorbed_deficit_cents;
});

watch(
    () => props.budget?.id,
    (budgetId) => {
        if (budgetId) {
            form.category_budget_id = budgetId;
            form.source_category = sourceOptions.value[0]?.category_name ?? '';
            form.clearErrors();
        }
    },
    { immediate: true },
);

const spreadPreview = computed(() => {
    if (!props.budget) {
        return [];
    }

    const months = form.months;
    const deficit = props.budget.unabsorbed_deficit_cents;
    const perMonth = Math.floor(deficit / months);
    const remainder = deficit % months;

    return Array.from({ length: months }, (_, index) => {
        const monthNumber = index + 1;

        return {
            month: shiftMonth(props.selectedMonth, monthNumber),
            deltaCents: -(perMonth + (monthNumber === 1 ? remainder : 0)),
        };
    });
});

const nextMonth = computed(() => shiftMonth(props.selectedMonth, 1));

const resolutionError = computed(() => {
    const errors = form.errors as Record<string, string | string[] | undefined>;
    const formError = errors.resolution;
    const pageError = page.props.errors.resolution;
    const value = formError || pageError;

    if (Array.isArray(value)) {
        return value[0] ?? null;
    }

    return value ?? null;
});

const submitDisabled = computed(
    () => form.processing || !props.budget || (form.resolution_strategy === 'ABSORB_SAVINGS' && !canAbsorb.value),
);

function submit(): void {
    form.post(route('shock-absorber.resolve'), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <div v-if="show && budget" class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center">
        <button type="button" class="absolute inset-0 bg-black/70 backdrop-blur-sm" aria-label="Close shock resolution" @click="emit('close')" />

        <div
            class="relative max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-white/[0.09] bg-obsidian-surface p-6 shadow-2xl shadow-black/60"
            role="dialog"
            aria-modal="true"
        >
            <div class="flex items-start justify-between gap-4">
                <div>
                    <p class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wider text-rose-400">
                        <LedgerIcon name="alert" :size="13" />
                        Unresolved shock
                    </p>
                    <h2 class="mt-1.5 font-display text-xl font-semibold tracking-tight text-zinc-50">{{ budget.category_name }}</h2>
                    <p class="mt-1 font-display text-2xl font-bold tracking-tight text-rose-400 tabular-nums">
                        {{ formatRM(budget.unabsorbed_deficit_cents) }}
                    </p>
                </div>
                <button type="button" class="el-btn-ghost w-8 px-0" aria-label="Close" @click="emit('close')">
                    <LedgerIcon name="x" :size="16" />
                </button>
            </div>

            <form class="mt-6 grid gap-2.5" @submit.prevent="submit">
                <label
                    v-for="strategy in strategies"
                    :key="strategy.value"
                    class="block cursor-pointer rounded-xl border px-4 py-3.5 transition"
                    :class="
                        form.resolution_strategy === strategy.value
                            ? 'border-emerald-500/30 bg-emerald-500/[0.05]'
                            : 'border-white/[0.08] bg-obsidian-recessed hover:border-white/[0.14]'
                    "
                >
                    <span class="flex items-start gap-3">
                        <input
                            v-model="form.resolution_strategy"
                            type="radio"
                            class="mt-0.5 border-white/20 bg-obsidian-recessed text-emerald-500 focus:ring-emerald-500/30 focus:ring-offset-0"
                            :value="strategy.value"
                        />
                        <span>
                            <span class="block text-sm font-semibold text-zinc-100">{{ strategy.title }}</span>
                            <span class="mt-0.5 block text-sm text-zinc-500">{{ strategy.detail }}</span>
                        </span>
                    </span>

                    <div v-if="form.resolution_strategy === strategy.value" class="mt-3 pl-7 text-sm text-zinc-300">
                        <template v-if="strategy.value === 'ABSORB_SAVINGS'">
                            <label class="el-label">
                                Source category
                                <select v-model="form.source_category" class="el-input">
                                    <option v-for="option in sourceOptions" :key="option.id" :value="option.category_name">
                                        {{ option.category_name }} · {{ formatRM(availableCents(option)) }} unspent
                                    </option>
                                </select>
                            </label>
                            <p v-if="sourceOptions.length === 0" class="mt-2 text-rose-400">No other category exists for this month.</p>
                            <p v-else-if="!canAbsorb" class="mt-2 text-rose-400 tabular-nums">
                                {{ form.source_category || 'That category' }} cannot cover {{ formatRM(budget.unabsorbed_deficit_cents) }}. Choose another
                                source or strategy.
                            </p>
                        </template>

                        <template v-else-if="strategy.value === 'SPREAD_NEXT_MONTHS'">
                            <label class="el-label">
                                <span class="flex justify-between">
                                    <span>Months</span>
                                    <span class="text-zinc-200 tabular-nums">{{ form.months }}</span>
                                </span>
                                <input
                                    v-model.number="form.months"
                                    type="range"
                                    :min="SPREAD_MONTHS_MIN"
                                    :max="SPREAD_MONTHS_MAX"
                                    class="mt-2.5 w-full accent-emerald-500"
                                />
                            </label>
                            <p class="mt-3 text-xs text-zinc-500">Exact sen split</p>
                            <ul class="el-recessed mt-1.5 divide-y divide-white/[0.05]">
                                <li v-for="row in spreadPreview" :key="row.month" class="flex justify-between px-3 py-1.5 tabular-nums">
                                    <span class="text-zinc-400">{{ formatMonthShort(row.month) }}</span>
                                    <span class="font-medium text-amber-300">{{ formatRM(row.deltaCents) }}</span>
                                </li>
                            </ul>
                        </template>

                        <template v-else-if="strategy.value === 'ROLLOVER_DEFICIT'">
                            <p class="tabular-nums">
                                100% of {{ formatRM(budget.unabsorbed_deficit_cents) }} will deduct from {{ formatMonthShort(nextMonth) }}'s starting
                                {{ budget.category_name }} allocation.
                            </p>
                        </template>

                        <template v-else>
                            <p class="tabular-nums">
                                Raise this month's ceiling by {{ formatRM(budget.unabsorbed_deficit_cents) }} and mark the shock resolved. No future month is
                                charged.
                            </p>
                        </template>
                    </div>
                </label>

                <p v-if="resolutionError" class="flex gap-2 rounded-xl border border-rose-500/20 bg-rose-500/[0.06] px-3 py-2 text-sm text-rose-300">
                    <LedgerIcon name="alert" :size="15" class="mt-0.5" />
                    {{ resolutionError }}
                </p>

                <button type="submit" class="el-btn-primary mt-2 w-full" :disabled="submitDisabled">
                    {{ form.processing ? 'Resolving…' : 'Resolve deficit' }}
                </button>
            </form>
        </div>
    </div>
</template>
