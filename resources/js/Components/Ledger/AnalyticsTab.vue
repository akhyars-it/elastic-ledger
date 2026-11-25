<script setup lang="ts">
import CashFlowChart from '@/Components/Ledger/CashFlowChart.vue';
import ElasticHealthMeter from '@/Components/Ledger/ElasticHealthMeter.vue';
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
        return `ABSORBED FROM ${source.toUpperCase()}`;
    }

    return log.resolution_strategy.replaceAll('_', ' ');
}

function undoShock(logId: number): void {
    router.delete(route('shock-absorber.destroy', logId), { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <section class="grid gap-4 lg:grid-cols-2">
            <ElasticHealthMeter :current-salary="currentSalary" :pending-adjustments="pendingAdjustments" />
            <CashFlowChart :historical-salaries="historicalSalaries" />
        </section>

        <section class="rounded-2xl border border-slate-800 bg-slate-900 p-5">
            <h2 class="text-sm font-semibold tracking-wide text-slate-300 uppercase">Shock resolutions</h2>
            <ul class="mt-4 grid gap-2">
                <li v-if="shockLogs.length === 0" class="text-sm text-slate-500">No shock resolutions this month.</li>
                <li
                    v-for="log in shockLogs"
                    :key="log.id"
                    class="flex items-center justify-between gap-3 rounded-xl border border-slate-800 px-3 py-2 text-sm"
                >
                    <span class="text-slate-300">{{ log.category_name }} · {{ strategyLabel(log) }}</span>
                    <span class="flex items-center gap-3">
                        <span class="text-amber-200">{{ formatRM(log.deficit_cents) }}</span>
                        <button
                            type="button"
                            class="rounded-md border border-slate-600 px-2 py-1 text-xs font-semibold text-slate-200"
                            @click="undoShock(log.id)"
                        >
                            Undo
                        </button>
                    </span>
                </li>
            </ul>
        </section>
    </div>
</template>
