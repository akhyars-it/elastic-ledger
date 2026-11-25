<script setup lang="ts">
import AnalyticsTab from '@/Components/Ledger/AnalyticsTab.vue';
import OverviewTab from '@/Components/Ledger/OverviewTab.vue';
import RecurringRulesTab from '@/Components/Ledger/RecurringRulesTab.vue';
import SalaryTab from '@/Components/Ledger/SalaryTab.vue';
import ShockResolutionModal from '@/Components/Ledger/ShockResolutionModal.vue';
import { type CategoryBudget, type DashboardProps } from '@/types/ledger';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

type DashboardTab = 'overview' | 'recurring' | 'salary' | 'analytics';

const tabs: { id: DashboardTab; label: string }[] = [
    { id: 'overview', label: 'Overview' },
    { id: 'recurring', label: 'Recurring & Rules' },
    { id: 'salary', label: 'Salary & Inflows' },
    { id: 'analytics', label: 'Analytics & Shocks' },
];

function isDashboardTab(value: string | null): value is DashboardTab {
    return value === 'overview' || value === 'recurring' || value === 'salary' || value === 'analytics';
}

function readInitialTab(): DashboardTab {
    const fromUrl = new URLSearchParams(window.location.search).get('tab');

    if (isDashboardTab(fromUrl)) {
        return fromUrl;
    }

    const stored = localStorage.getItem('elastic-ledger-tab');

    return isDashboardTab(stored) ? stored : 'overview';
}

const props = defineProps<DashboardProps>();

const page = usePage();

const activeTab = ref<DashboardTab>(readInitialTab());
const modalOpen = ref(false);
const resolvingBudget = ref<CategoryBudget | null>(null);

const activeRule = computed(() => props.allocationRules.find((rule) => rule.is_active) ?? null);

/** Month budgets in active-rule priority order; retired categories sort last. */
const budgets = computed(() => {
    const rows = props.currentSalary?.category_budgets ?? [];
    const priority = new Map((activeRule.value?.rules_json ?? []).map((entry) => [entry.category_name, entry.priority]));

    return [...rows].sort(
        (left, right) => (priority.get(left.category_name) ?? 99) - (priority.get(right.category_name) ?? 99),
    );
});

const shockBudgets = computed(() => budgets.value.filter((budget) => budget.unabsorbed_deficit_cents > 0));

const validationErrors = computed(() =>
    Object.entries(page.props.errors).flatMap(([field, message]) => {
        const text = Array.isArray(message) ? message[0] : message;

        return text ? [`${field}: ${text}`] : [];
    }),
);

watch(
    () => props.selectedMonth,
    () => {
        const shock = budgets.value.find((budget) => budget.unabsorbed_deficit_cents > 0) ?? null;
        resolvingBudget.value = shock;
        modalOpen.value = shock !== null;
    },
    { immediate: true },
);

function openShock(budget: CategoryBudget): void {
    resolvingBudget.value = budget;
    modalOpen.value = true;
}

function switchMonth(month: string): void {
    if (month !== '') {
        router.get(route('dashboard'), { month, tab: activeTab.value }, { preserveScroll: true });
    }
}

function selectTab(tab: DashboardTab): void {
    activeTab.value = tab;
    localStorage.setItem('elastic-ledger-tab', tab);
    const url = new URL(window.location.href);
    url.searchParams.set('tab', tab);
    window.history.replaceState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`);
}

onMounted(() => {
    selectTab(activeTab.value);
});
</script>

<template>
    <div class="min-h-screen bg-slate-950 text-slate-100">
        <Head title="Elastic Ledger" />

        <header class="border-b border-slate-800 bg-slate-900/80">
            <div class="mx-auto flex max-w-7xl flex-col gap-4 px-4 py-5 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <p class="text-xs font-semibold tracking-[0.25em] text-emerald-300">ELASTIC LEDGER // Shock Buffer Engine</p>
                    <h1 class="mt-1 text-2xl font-semibold text-white">{{ selectedMonth }}</h1>
                </div>

                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <label class="text-xs tracking-wide text-slate-400 uppercase">
                        Month
                        <input
                            :value="selectedMonth"
                            type="month"
                            class="mt-1 block rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                            @change="switchMonth(($event.target as HTMLInputElement).value)"
                        />
                    </label>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="salary in historicalSalaries"
                            :key="salary.id"
                            type="button"
                            class="rounded-full border px-3 py-1 text-xs"
                            :class="
                                salary.month_year === selectedMonth
                                    ? 'border-emerald-400 bg-emerald-400/10 text-emerald-200'
                                    : 'border-slate-700 text-slate-300 hover:border-slate-500'
                            "
                            @click="switchMonth(salary.month_year)"
                        >
                            {{ salary.month_year }}
                        </button>
                    </div>
                </div>
            </div>
        </header>

        <nav class="sticky top-0 z-20 border-b border-slate-800 bg-slate-950/95 backdrop-blur">
            <div class="mx-auto flex max-w-7xl gap-2 overflow-x-auto px-4 py-3">
                <button
                    v-for="tab in tabs"
                    :key="tab.id"
                    type="button"
                    class="rounded-full border px-4 py-2 text-sm font-semibold whitespace-nowrap"
                    :class="
                        activeTab === tab.id
                            ? 'border-emerald-400 bg-emerald-400/10 text-emerald-100'
                            : 'border-slate-700 text-slate-300'
                    "
                    @click="selectTab(tab.id)"
                >
                    {{ tab.label }}
                </button>
            </div>
        </nav>

        <main class="mx-auto max-w-7xl space-y-6 px-4 py-6">
            <div v-if="page.props.flash.success" class="rounded-xl border border-emerald-500/40 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200">
                {{ page.props.flash.success }}
            </div>
            <div v-if="page.props.flash.error" class="rounded-xl border border-rose-500/40 bg-rose-500/10 px-4 py-3 text-sm text-rose-200">
                {{ page.props.flash.error }}
            </div>
            <div v-if="validationErrors.length > 0" class="rounded-xl border border-rose-500/40 bg-rose-500/10 px-4 py-3 text-sm text-rose-200">
                <p v-for="error in validationErrors" :key="error">{{ error }}</p>
            </div>

            <div
                v-if="shockBudgets.length > 0"
                class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-500 bg-rose-500/10 px-4 py-3"
            >
                <p class="text-sm font-semibold text-rose-100">
                    Unresolved shock in {{ shockBudgets.map((budget) => budget.category_name).join(', ') }}.
                </p>
                <button type="button" class="rounded-lg bg-rose-500 px-3 py-2 text-sm font-semibold text-white" @click="openShock(shockBudgets[0])">
                    Resolve shock
                </button>
            </div>

            <SalaryTab
                v-show="activeTab === 'salary'"
                :selected-month="selectedMonth"
                :current-salary="currentSalary"
                :salary-setting="salarySetting"
                :computed-payday-date="computedPaydayDate"
                :active-rule-name="activeRule?.name ?? null"
            />

            <RecurringRulesTab
                v-show="activeTab === 'recurring'"
                :selected-month="selectedMonth"
                :current-salary="currentSalary"
                :allocation-rules="allocationRules"
                :active-rule="activeRule"
                :recurring-expenses="recurringExpenses"
            />

            <OverviewTab
                v-show="activeTab === 'overview'"
                :selected-month="selectedMonth"
                :budgets="budgets"
                :active-rule="activeRule"
                :salary-setting="salarySetting"
                :computed-payday-date="computedPaydayDate"
                @open-shock="openShock"
            />

            <AnalyticsTab
                v-show="activeTab === 'analytics'"
                :current-salary="currentSalary"
                :budgets="budgets"
                :pending-adjustments="pendingAdjustments"
                :historical-salaries="historicalSalaries"
            />
        </main>

        <ShockResolutionModal
            :show="modalOpen"
            :budget="resolvingBudget"
            :budgets="budgets"
            :selected-month="selectedMonth"
            @close="modalOpen = false"
        />
    </div>
</template>
