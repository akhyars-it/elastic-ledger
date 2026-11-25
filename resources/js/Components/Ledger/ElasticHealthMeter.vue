<script setup lang="ts">
import { formatMonthShort, formatRM, type CategoryBudget, type PendingBudgetAdjustment, type SalaryIncome } from '@/types/ledger';
import { computed } from 'vue';

const props = defineProps<{
    currentSalary: SalaryIncome | null;
    pendingAdjustments: PendingBudgetAdjustment[];
}>();

const budgets = computed<CategoryBudget[]>(() => props.currentSalary?.category_budgets ?? []);

const totalAdjustedCents = computed(() => budgets.value.reduce((sum, budget) => sum + budget.adjusted_allocated_cents, 0));

const netRemainingCents = computed(() =>
    budgets.value.reduce((sum, budget) => sum + (budget.adjusted_allocated_cents - budget.actual_spent_cents), 0),
);

const activeShockCount = computed(() => budgets.value.filter((budget) => budget.unabsorbed_deficit_cents > 0).length);

const upcomingDeductionCents = computed(() => props.pendingAdjustments.reduce((sum, adjustment) => sum + adjustment.delta_cents, 0));

const healthScore = computed(() => {
    if (totalAdjustedCents.value <= 0) {
        return 0;
    }

    return Math.max(0, Math.min(100, Math.round((netRemainingCents.value / totalAdjustedCents.value) * 100)));
});

const RADIUS = 52;
const circumference = 2 * Math.PI * RADIUS;

type HealthTone = 'healthy' | 'tight' | 'danger';

/** Rose only for an empty buffer or unresolved shocks; amber when under 15%; otherwise emerald. */
const tone = computed<HealthTone>(() => {
    if (healthScore.value <= 0 || activeShockCount.value > 0) {
        return 'danger';
    }

    return healthScore.value < 15 ? 'tight' : 'healthy';
});

const toneStyle: Record<HealthTone, { stroke: string; label: string; text: string }> = {
    healthy: { stroke: '#10B981', label: 'Healthy', text: 'text-emerald-400' },
    tight: { stroke: '#FCD34D', label: 'Tight', text: 'text-amber-300' },
    danger: { stroke: '#FB7185', label: 'At risk', text: 'text-rose-400' },
};
</script>

<template>
    <section class="el-card p-5 sm:p-6">
        <h2 class="el-heading">Elastic health</h2>
        <p class="el-subtle mt-1">Share of this month's ceiling that is still unspent.</p>

        <div class="mt-5 flex items-center gap-6">
            <div class="relative h-32 w-32 shrink-0">
                <svg viewBox="0 0 120 120" class="h-full w-full -rotate-90" aria-hidden="true">
                    <circle cx="60" cy="60" :r="RADIUS" fill="none" stroke="rgba(255,255,255,0.06)" stroke-width="10" />
                    <circle
                        cx="60"
                        cy="60"
                        :r="RADIUS"
                        fill="none"
                        :stroke="toneStyle[tone].stroke"
                        stroke-width="10"
                        stroke-linecap="round"
                        :stroke-dasharray="`${(healthScore / 100) * circumference} ${circumference}`"
                        class="transition-all duration-500"
                    />
                </svg>
                <div class="absolute inset-0 flex flex-col items-center justify-center">
                    <span class="font-display text-3xl font-bold tracking-tight text-zinc-50 tabular-nums">{{ healthScore }}%</span>
                </div>
            </div>
            <div>
                <p class="text-xs font-medium uppercase tracking-wider text-zinc-500">Health score</p>
                <p class="mt-1 font-display text-lg font-semibold tracking-tight" :class="toneStyle[tone].text">{{ toneStyle[tone].label }}</p>
                <p class="mt-1 text-xs text-zinc-500">
                    {{ activeShockCount > 0 ? 'Resolve open shocks to restore the buffer.' : 'Unspent ceiling across every category.' }}
                </p>
            </div>
        </div>

        <dl class="mt-6 grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div class="el-recessed px-3.5 py-3">
                <dt class="text-xs text-zinc-500">Net remaining buffer</dt>
                <dd class="mt-1 text-sm font-semibold text-zinc-100 tabular-nums">{{ formatRM(netRemainingCents) }}</dd>
            </div>
            <div class="el-recessed px-3.5 py-3">
                <dt class="text-xs text-zinc-500">Unresolved shocks</dt>
                <dd class="mt-1 text-sm font-semibold tabular-nums" :class="activeShockCount > 0 ? 'text-rose-400' : 'text-zinc-100'">
                    {{ activeShockCount }}
                </dd>
            </div>
            <div class="el-recessed px-3.5 py-3">
                <dt class="text-xs text-zinc-500">Upcoming deductions</dt>
                <dd class="mt-1 text-sm font-semibold tabular-nums" :class="upcomingDeductionCents < 0 ? 'text-amber-300' : 'text-zinc-100'">
                    {{ formatRM(upcomingDeductionCents) }}
                </dd>
            </div>
        </dl>

        <div class="mt-6 border-t border-white/[0.06] pt-5">
            <h3 class="text-xs font-semibold uppercase tracking-wider text-zinc-500">Future month smoothing</h3>
            <p v-if="pendingAdjustments.length === 0" class="mt-2 text-sm text-zinc-500">No unapplied spreads or rollovers.</p>
            <ul v-else class="mt-3 divide-y divide-white/[0.05] rounded-xl border border-white/[0.07]">
                <li v-for="adjustment in pendingAdjustments" :key="adjustment.id" class="flex items-center justify-between px-3.5 py-2.5 text-sm">
                    <span class="text-zinc-200 tabular-nums">
                        {{ formatMonthShort(adjustment.target_month_year) }}
                        <span class="text-zinc-500">· {{ adjustment.category_name }}</span>
                    </span>
                    <span class="font-semibold text-amber-300 tabular-nums">{{ formatRM(adjustment.delta_cents) }}</span>
                </li>
            </ul>
        </div>
    </section>
</template>
