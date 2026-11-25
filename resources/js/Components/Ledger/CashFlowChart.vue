<script setup lang="ts">
import {
    BarElement,
    CategoryScale,
    Chart as ChartJS,
    LinearScale,
    Tooltip,
    type ChartData,
    type ChartOptions,
    type TooltipItem,
} from 'chart.js';
import { computed } from 'vue';
import { Bar } from 'vue-chartjs';
import { formatMonthShort, formatRM, type SalaryIncome } from '@/types/ledger';

ChartJS.register(BarElement, CategoryScale, LinearScale, Tooltip);
ChartJS.defaults.font.family = 'Inter, ui-sans-serif, system-ui, sans-serif';

const barShape = {
    borderRadius: { topLeft: 6, topRight: 6 },
    borderSkipped: 'bottom' as const,
    barPercentage: 0.7,
    categoryPercentage: 0.55,
    maxBarThickness: 34,
};

const props = defineProps<{
    historicalSalaries: SalaryIncome[];
}>();

const chartData = computed<ChartData<'bar'>>(() => ({
    labels: props.historicalSalaries.map((salary) => formatMonthShort(salary.month_year)),
    datasets: [
        {
            label: 'Effective ceiling',
            backgroundColor: 'rgba(16, 185, 129, 0.85)',
            hoverBackgroundColor: '#10B981',
            ...barShape,
            data: props.historicalSalaries.map((salary) =>
                salary.category_budgets.reduce((sum, budget) => sum + budget.adjusted_allocated_cents, 0),
            ),
        },
        {
            label: 'Actual spent',
            backgroundColor: 'rgba(161, 161, 170, 0.75)',
            hoverBackgroundColor: '#A1A1AA',
            ...barShape,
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
        legend: { display: false },
        tooltip: {
            backgroundColor: '#111419',
            borderColor: 'rgba(255, 255, 255, 0.09)',
            borderWidth: 1,
            titleColor: '#F4F4F5',
            bodyColor: '#D4D4D8',
            padding: 10,
            cornerRadius: 10,
            callbacks: {
                label(context: TooltipItem<'bar'>): string {
                    return `${context.dataset.label ?? 'Amount'}: ${formatRM(Number(context.parsed.y ?? 0))}`;
                },
            },
        },
    },
    scales: {
        x: {
            ticks: { color: '#71717A' },
            grid: { display: false },
            border: { display: false },
        },
        y: {
            border: { display: false },
            ticks: {
                color: '#71717A',
                maxTicksLimit: 6,
                callback(value) {
                    return formatRM(Number(value));
                },
            },
            grid: { color: 'rgba(255, 255, 255, 0.06)' },
        },
    },
};
</script>

<template>
    <section class="el-card p-5 sm:p-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="el-heading">Cash flow</h2>
                <p class="el-subtle mt-1">Effective ceiling versus actual spent, by month.</p>
            </div>
            <div class="flex items-center gap-4 text-xs text-zinc-400">
                <span class="flex items-center gap-1.5"><span class="h-2 w-2 rounded-sm bg-emerald-500/85" />Effective ceiling</span>
                <span class="flex items-center gap-1.5"><span class="h-2 w-2 rounded-sm bg-zinc-400/75" />Actual spent</span>
            </div>
        </div>

        <div v-if="historicalSalaries.length === 0" class="mt-8 rounded-xl border border-dashed border-white/[0.09] px-4 py-10 text-center text-sm text-zinc-500">
            Allocate a salary to start the cash-flow history.
        </div>
        <div v-else class="mt-4 h-72">
            <Bar :data="chartData" :options="chartOptions" />
        </div>
    </section>
</template>
