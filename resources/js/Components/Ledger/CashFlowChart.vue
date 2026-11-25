<script setup lang="ts">
import {
    BarElement,
    CategoryScale,
    Chart as ChartJS,
    Legend,
    LinearScale,
    Tooltip,
    type ChartData,
    type ChartOptions,
    type TooltipItem,
} from 'chart.js';
import { computed } from 'vue';
import { Bar } from 'vue-chartjs';
import { formatRM, type SalaryIncome } from '@/types/ledger';

ChartJS.register(BarElement, CategoryScale, LinearScale, Tooltip, Legend);

const props = defineProps<{
    historicalSalaries: SalaryIncome[];
}>();

const chartData = computed<ChartData<'bar'>>(() => ({
    labels: props.historicalSalaries.map((salary) => salary.month_year),
    datasets: [
        {
            label: 'Effective ceiling',
            backgroundColor: '#34d399',
            borderRadius: 6,
            data: props.historicalSalaries.map((salary) =>
                salary.category_budgets.reduce((sum, budget) => sum + budget.adjusted_allocated_cents, 0),
            ),
        },
        {
            label: 'Actual spent',
            backgroundColor: '#fb7185',
            borderRadius: 6,
            data: props.historicalSalaries.map((salary) =>
                salary.category_budgets.reduce((sum, budget) => sum + budget.actual_spent_cents, 0),
            ),
        },
    ],
}));

const chartOptions: ChartOptions<'bar'> = {
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
        legend: {
            labels: {
                color: '#cbd5e1',
            },
        },
        tooltip: {
            callbacks: {
                label(context: TooltipItem<'bar'>): string {
                    return `${context.dataset.label ?? 'Amount'}: ${formatRM(Number(context.parsed.y ?? 0))}`;
                },
            },
        },
    },
    scales: {
        x: {
            ticks: { color: '#94a3b8' },
            grid: { color: '#1e293b' },
        },
        y: {
            ticks: {
                color: '#94a3b8',
                callback(value) {
                    return formatRM(Number(value));
                },
            },
            grid: { color: '#1e293b' },
        },
    },
};
</script>

<template>
    <section class="rounded-2xl border border-slate-800 bg-slate-900 p-5">
        <h2 class="text-sm font-semibold tracking-wide text-slate-300 uppercase">Cash flow</h2>
        <p class="mt-1 text-xs text-slate-500">Effective ceiling versus actual spent, by month.</p>

        <div v-if="historicalSalaries.length === 0" class="mt-8 text-sm text-slate-400">
            Allocate a salary to start the cash-flow history.
        </div>
        <div v-else class="mt-4 h-72">
            <Bar :data="chartData" :options="chartOptions" />
        </div>
    </section>
</template>
