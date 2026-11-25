<script setup lang="ts">
import CashFlowChart from '@/Components/Ledger/CashFlowChart.vue';
import ElasticHealthMeter from '@/Components/Ledger/ElasticHealthMeter.vue';
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import { formatRM, type CategoryBudget, type PendingBudgetAdjustment, type SalaryIncome, type ShockAbsorberLog } from '@/types/ledger';
import { router } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    currentSalary: SalaryIncome | null;
    budgets: CategoryBudget[];
    pendingAdjustments: PendingBudgetAdjustment[];
    historicalSalaries: SalaryIncome[];
}>();

const shockLogs = computed(() =>
    props.budgets.flatMap((budget) =>
        (budget.shock_absorber_logs ?? []).map((log) => ({
            ...log,
            category_name: budget.category_name,
        })),
    ),
);

function strategyLabel(log: ShockAbsorberLog): string {
    const source = log.parameters_json?.source_category;

    if (log.resolution_strategy === 'ABSORB_SAVINGS' && typeof source === 'string') {
        return `Absorbed from ${source}`;
    }

    const months = log.parameters_json?.months;

    switch (log.resolution_strategy) {
        case 'SPREAD_NEXT_MONTHS':
            return typeof months === 'number' ? `Spread over ${months} months` : 'Spread over future months';
        case 'ROLLOVER_DEFICIT':
            return 'Rolled into next month';
        case 'MANUAL_ADJUST':
            return 'Manual ceiling increase';
        default:
            return 'Absorbed';
    }
}

function undoShock(logId: number): void {
    router.delete(route('shock-absorber.destroy', logId), { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <section class="grid grid-cols-1 items-start gap-6 lg:grid-cols-2">
            <ElasticHealthMeter :current-salary="currentSalary" :pending-adjustments="pendingAdjustments" />
            <CashFlowChart :historical-salaries="historicalSalaries" />
        </section>

        <section class="el-card p-5 sm:p-6">
            <h2 class="el-heading">Shock resolutions</h2>
            <p class="el-subtle mt-1">How this month's overspends were absorbed. Undo restores the deficit and any future months it touched.</p>

            <div v-if="shockLogs.length === 0" class="mt-5 flex flex-col items-center rounded-xl border border-dashed border-white/[0.09] px-4 py-10 text-center">
                <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-400 ring-1 ring-inset ring-emerald-500/20">
                    <LedgerIcon name="check" :size="16" />
                </span>
                <p class="mt-3 text-sm font-medium text-zinc-200">No shock resolutions this month</p>
                <p class="mt-1 text-xs text-zinc-500">Every category is within its ceiling so far.</p>
            </div>
            <ul v-else class="mt-5 divide-y divide-white/[0.05] rounded-xl border border-white/[0.07]">
                <li v-for="log in shockLogs" :key="log.id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-amber-500/10 text-amber-300 ring-1 ring-inset ring-amber-500/25">
                            <LedgerIcon name="bolt" :size="14" />
                        </span>
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-zinc-100">{{ log.category_name }}</p>
                            <p class="mt-0.5 text-xs text-zinc-500">{{ strategyLabel(log) }}</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="text-sm font-semibold text-amber-300 tabular-nums">{{ formatRM(log.deficit_cents) }}</span>
                        <button type="button" class="el-btn-ghost" @click="undoShock(log.id)">
                            <LedgerIcon name="undo" :size="13" />
                            Undo
                        </button>
                    </div>
                </li>
            </ul>
        </section>
    </div>
</template>
