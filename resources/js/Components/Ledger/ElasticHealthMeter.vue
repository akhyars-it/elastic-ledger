<script setup lang="ts">
import { computed } from 'vue';
import { formatRM, type CategoryBudget, type PendingBudgetAdjustment, type SalaryIncome } from '@/types/ledger';

const props = defineProps<{
    currentSalary: SalaryIncome | null;
    pendingAdjustments: PendingBudgetAdjustment[];
}>();

const budgets = computed<CategoryBudget[]>(() => props.currentSalary?.category_budgets ?? []);

const totalAdjustedCents = computed(() =>
    budgets.value.reduce((sum, budget) => sum + budget.adjusted_allocated_cents, 0),
);

const netRemainingCents = computed(() =>
    budgets.value.reduce((sum, budget) => sum + (budget.adjusted_allocated_cents - budget.actual_spent_cents), 0),
);

const activeShockCount = computed(
    () => budgets.value.filter((budget) => budget.unabsorbed_deficit_cents > 0).length,
);

const upcomingDeductionCents = computed(() =>
    props.pendingAdjustments.reduce((sum, adjustment) => sum + adjustment.delta_cents, 0),
);

const healthScore = computed(() => {
    if (totalAdjustedCents.value <= 0) {
        return 0;
    }

    return Math.max(0, Math.min(100, Math.round((netRemainingCents.value / totalAdjustedCents.value) * 100)));
});

const arcLength = Math.PI * 80;

const scoreColor = computed(() => {
    if (healthScore.value >= 70) {
        return '#34d399';
    }

    if (healthScore.value >= 40) {
        return '#fbbf24';
    }

    return '#fb7185';
});
</script>

<template>
    <section class="rounded-2xl border border-slate-800 bg-slate-900 p-5">
        <h2 class="text-sm font-semibold tracking-wide text-slate-300 uppercase">Elastic health</h2>
        <p class="mt-1 text-xs text-slate-500">Share of this month's ceiling that is still unspent.</p>

        <div class="mt-4 flex items-end gap-4">
            <svg viewBox="0 0 200 120" class="h-28 w-44" aria-hidden="true">
                <path
                    d="M20 100 A80 80 0 0 1 180 100"
                    fill="none"
                    stroke="#1e293b"
                    stroke-width="16"
                    stroke-linecap="round"
                />
                <path
                    d="M20 100 A80 80 0 0 1 180 100"
                    fill="none"
                    :stroke="scoreColor"
                    stroke-width="16"
                    stroke-linecap="round"
                    :stroke-dasharray="`${(healthScore / 100) * arcLength} ${arcLength}`"
                />
            </svg>
            <div>
                <p class="text-4xl font-semibold text-white">{{ healthScore }}%</p>
                <p class="text-xs tracking-wide text-slate-400 uppercase">Health score</p>
            </div>
        </div>

        <dl class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div class="rounded-xl bg-slate-950 px-3 py-2">
                <dt class="text-xs text-slate-500">Net remaining buffer</dt>
                <dd class="mt-1 text-sm font-medium text-emerald-300">{{ formatRM(netRemainingCents) }}</dd>
            </div>
            <div class="rounded-xl bg-slate-950 px-3 py-2">
                <dt class="text-xs text-slate-500">Unresolved shocks</dt>
                <dd class="mt-1 text-sm font-medium" :class="activeShockCount > 0 ? 'text-rose-300' : 'text-slate-200'">
                    {{ activeShockCount }}
                </dd>
            </div>
            <div class="rounded-xl bg-slate-950 px-3 py-2">
                <dt class="text-xs text-slate-500">Upcoming deductions</dt>
                <dd class="mt-1 text-sm font-medium text-amber-300">{{ formatRM(upcomingDeductionCents) }}</dd>
            </div>
        </dl>

        <div class="mt-5">
            <h3 class="text-xs font-semibold tracking-wide text-slate-400 uppercase">Future month smoothing</h3>
            <p v-if="pendingAdjustments.length === 0" class="mt-2 text-sm text-slate-500">
                No unapplied spreads or rollovers.
            </p>
            <ul v-else class="mt-2 space-y-2">
                <li
                    v-for="adjustment in pendingAdjustments"
                    :key="adjustment.id"
                    class="flex items-center justify-between rounded-xl border border-slate-800 px-3 py-2 text-sm"
                >
                    <span class="text-slate-300">
                        {{ adjustment.target_month_year }}
                        <span class="text-slate-500">· {{ adjustment.category_name }}</span>
                    </span>
                    <span class="font-medium text-amber-300">{{ formatRM(adjustment.delta_cents) }}</span>
                </li>
            </ul>
        </div>
    </section>
</template>
