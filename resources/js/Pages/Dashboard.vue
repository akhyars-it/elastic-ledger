<script setup lang="ts">
import AnalyticsTab from '@/Components/Ledger/AnalyticsTab.vue';
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import MonthSwitcher from '@/Components/Ledger/MonthSwitcher.vue';
import OverviewTab from '@/Components/Ledger/OverviewTab.vue';
import RecurringRulesTab from '@/Components/Ledger/RecurringRulesTab.vue';
import SalaryTab from '@/Components/Ledger/SalaryTab.vue';
import ShockResolutionModal from '@/Components/Ledger/ShockResolutionModal.vue';
import { formatMonthLabel, type CategoryBudget, type DashboardProps } from '@/types/ledger';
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

const allocatedMonths = computed(() => props.historicalSalaries.map((salary) => salary.month_year));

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
    <div class="min-h-screen bg-obsidian-canvas font-sans text-zinc-300">
        <Head title="Elastic Ledger" />

        <header class="sticky top-0 z-30 border-b border-white/[0.07] bg-obsidian-canvas/85 pt-[env(safe-area-inset-top)] backdrop-blur-md">
            <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-x-6 gap-y-3 px-4 py-3 sm:px-6">
                <div class="flex items-center gap-3">
                    <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-400 ring-1 ring-inset ring-emerald-500/20">
                        <LedgerIcon name="ledger" :size="18" />
                    </span>
                    <div class="leading-tight">
                        <p class="text-[11px] font-medium uppercase tracking-[0.14em] text-zinc-500">Elastic Ledger</p>
                        <h1 class="font-display text-lg font-semibold tracking-tight text-zinc-50 tabular-nums">{{ formatMonthLabel(selectedMonth) }}</h1>
                    </div>
                </div>

                <nav
                    class="order-last flex w-full gap-1 overflow-x-auto rounded-xl border border-white/[0.07] bg-obsidian-surface p-1 xl:order-none xl:w-auto"
                    aria-label="Dashboard sections"
                >
                    <button
                        v-for="tab in tabs"
                        :key="tab.id"
                        type="button"
                        class="h-8 whitespace-nowrap rounded-lg px-3.5 text-sm transition"
                        :class="activeTab === tab.id ? 'bg-white/[0.09] font-semibold text-zinc-50' : 'font-medium text-zinc-400 hover:text-zinc-200'"
                        :aria-current="activeTab === tab.id ? 'page' : undefined"
                        @click="selectTab(tab.id)"
                    >
                        {{ tab.label }}
                    </button>
                </nav>

                <MonthSwitcher :selected-month="selectedMonth" :allocated-months="allocatedMonths" @select="switchMonth" />
            </div>
        </header>

        <main class="mx-auto flex max-w-7xl flex-col gap-6 px-4 pb-[calc(1.5rem+env(safe-area-inset-bottom))] pt-6 sm:px-6 sm:pb-[calc(2rem+env(safe-area-inset-bottom))] sm:pt-8">
            <div
                v-if="page.props.flash.success"
                class="flex items-center gap-2.5 rounded-xl border border-emerald-500/20 bg-emerald-500/[0.06] px-4 py-2.5 text-sm text-emerald-300"
                role="status"
            >
                <LedgerIcon name="check" :size="15" />
                {{ page.props.flash.success }}
            </div>
            <div
                v-if="page.props.flash.error"
                class="flex items-center gap-2.5 rounded-xl border border-rose-500/20 bg-rose-500/[0.06] px-4 py-2.5 text-sm text-rose-300"
                role="alert"
            >
                <LedgerIcon name="alert" :size="15" />
                {{ page.props.flash.error }}
            </div>
            <div
                v-if="validationErrors.length > 0"
                class="flex gap-2.5 rounded-xl border border-rose-500/20 bg-rose-500/[0.06] px-4 py-2.5 text-sm text-rose-300"
                role="alert"
            >
                <LedgerIcon name="alert" :size="15" class="mt-0.5" />
                <div class="grid gap-0.5">
                    <p v-for="error in validationErrors" :key="error">{{ error }}</p>
                </div>
            </div>

            <div
                v-if="shockBudgets.length > 0"
                class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-500/25 bg-rose-500/[0.06] px-4 py-3"
            >
                <p class="flex items-center gap-2.5 text-sm text-rose-200">
                    <LedgerIcon name="alert" :size="15" class="text-rose-400" />
                    Unresolved shock in
                    <span class="font-semibold">{{ shockBudgets.map((budget) => budget.category_name).join(', ') }}</span>
                </p>
                <button type="button" class="el-btn-danger h-9" @click="openShock(shockBudgets[0])">Resolve shock</button>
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
                :loans="loans"
                :unmatched-loan-warnings="unmatchedLoanWarnings"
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
