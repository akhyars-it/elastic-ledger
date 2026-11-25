<script setup lang="ts">
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import { centsToRm, formatDayMonth, formatMonthLabel, formatRM, ordinal, rmToCents, type SalaryIncome, type SalarySetting } from '@/types/ledger';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    selectedMonth: string;
    currentSalary: SalaryIncome | null;
    salarySetting: SalarySetting | null;
    computedPaydayDate: string;
    activeRuleName: string | null;
}>();

const salaryAmountRm = ref('');
const settingAmountRm = ref('');
const additionalAmountRm = ref('');

const salaryForm = useForm({
    month_year: props.selectedMonth,
    net_amount_cents: 0,
    notes: '',
});

const settingForm = useForm({
    default_net_amount_cents: 0,
    payday_day: 26,
    weekend_rule: 'SAT_BEFORE_SUN_AFTER',
    default_notes: '',
});

const additionalForm = useForm({
    salary_income_id: 0,
    amount_cents: 0,
    description: '',
    received_date: '',
});

const weekendRuleLabel = computed(() => {
    const day = settingForm.payday_day || 26;

    return `Day ${day} · Saturday → ${ordinal(day - 1)}, Sunday → ${ordinal(day + 1)}`;
});

/**
 * What deleting this month will cascade away: its shock resolutions, and the future-month
 * paybacks those resolutions scheduled.
 */
const deletionImpact = computed(() => {
    const logs = (props.currentSalary?.category_budgets ?? []).flatMap((budget) => budget.shock_absorber_logs ?? []);
    const adjustments = logs.flatMap((log) => log.pending_budget_adjustments ?? []);
    const months = [...new Set(adjustments.map((adjustment) => adjustment.target_month_year))].sort();

    return { shockLogCount: logs.length, adjustmentCount: adjustments.length, months };
});

function syncForms(): void {
    salaryForm.month_year = props.selectedMonth;
    salaryForm.notes = props.currentSalary?.notes ?? props.salarySetting?.default_notes ?? '';

    const baseCents =
        props.currentSalary === null
            ? (props.salarySetting?.default_net_amount_cents ?? 0)
            : props.currentSalary.base_salary_cents > 0
              ? props.currentSalary.base_salary_cents
              : props.currentSalary.net_amount_cents;

    salaryForm.net_amount_cents = baseCents;
    salaryAmountRm.value = baseCents === 0 ? '' : centsToRm(baseCents);

    settingForm.payday_day = props.salarySetting?.payday_day ?? 26;
    settingForm.weekend_rule = props.salarySetting?.weekend_rule ?? 'SAT_BEFORE_SUN_AFTER';
    settingForm.default_notes = props.salarySetting?.default_notes ?? '';
    settingForm.default_net_amount_cents = props.salarySetting?.default_net_amount_cents ?? 0;
    settingAmountRm.value = props.salarySetting === null ? '' : centsToRm(props.salarySetting.default_net_amount_cents);

    additionalForm.salary_income_id = props.currentSalary?.id ?? 0;
    additionalForm.received_date = props.computedPaydayDate;
    additionalForm.description = '';
    additionalAmountRm.value = '';
}

watch(() => [props.selectedMonth, props.currentSalary?.id, props.salarySetting?.updated_at] as const, syncForms, { immediate: true });

function submitSalary(): void {
    salaryForm.month_year = props.selectedMonth;
    salaryForm.net_amount_cents = rmToCents(salaryAmountRm.value);
    salaryForm.post(route('salary-incomes.store'), { preserveScroll: true });
}

function submitSalarySetting(): void {
    settingForm.default_net_amount_cents = rmToCents(settingAmountRm.value);
    settingForm.post(route('salary-settings.update'), { preserveScroll: true });
}

function autoAllocate(): void {
    router.post(route('salary-incomes.auto-allocate'), { month_year: props.selectedMonth }, { preserveScroll: true });
}

function submitAdditionalIncome(): void {
    additionalForm.salary_income_id = props.currentSalary?.id ?? 0;
    additionalForm.amount_cents = rmToCents(additionalAmountRm.value);
    additionalForm.post(route('additional-incomes.store'), {
        preserveScroll: true,
        onSuccess: () => {
            additionalAmountRm.value = '';
            additionalForm.reset('description', 'amount_cents');
            additionalForm.received_date = props.computedPaydayDate;
        },
    });
}

function deleteAdditionalIncome(additionalIncomeId: number): void {
    router.delete(route('additional-incomes.destroy', additionalIncomeId), { preserveScroll: true });
}

function deleteMonth(): void {
    if (props.currentSalary === null) {
        return;
    }

    const lines = [`Delete the ${props.selectedMonth} ledger? Expenses and shock resolutions for this month will be removed.`];
    const impact = deletionImpact.value;

    if (impact.shockLogCount > 0) {
        lines.push('', `• ${impact.shockLogCount} shock resolution(s) will be deleted.`);
    }

    if (impact.adjustmentCount > 0) {
        lines.push(
            `• ${impact.adjustmentCount} scheduled future payback(s) will be cancelled (${impact.months.join(', ')}). Already allocated months get their ceilings back.`,
        );
    }

    if (!confirm(lines.join('\n'))) {
        return;
    }

    router.delete(route('salary-incomes.destroy', props.currentSalary.id), { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <section v-if="currentSalary" class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div class="el-card p-5">
                <p class="text-sm font-medium text-zinc-400">Base salary</p>
                <p class="mt-2 font-display text-2xl font-bold tracking-tight text-zinc-50 tabular-nums">{{ formatRM(currentSalary.base_salary_cents) }}</p>
            </div>
            <div class="el-card p-5">
                <p class="text-sm font-medium text-zinc-400">Additional income</p>
                <p class="mt-2 font-display text-2xl font-bold tracking-tight text-zinc-50 tabular-nums">
                    <span class="text-zinc-500">+</span> {{ formatRM(currentSalary.additional_income_cents) }}
                </p>
            </div>
            <div class="rounded-2xl border border-emerald-500/20 bg-emerald-500/[0.05] p-5">
                <p class="text-sm font-medium text-emerald-300/80">Total distributable net</p>
                <p class="mt-2 font-display text-2xl font-bold tracking-tight text-emerald-300 tabular-nums">{{ formatRM(currentSalary.net_amount_cents) }}</p>
            </div>
        </section>

        <section class="el-card p-5 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="el-heading">Monthly salary</h2>
                        <span v-if="currentSalary === null" class="el-pill-neutral">Unallocated</span>
                        <span v-else class="el-pill-positive">Active · {{ activeRuleName ?? 'active rule' }}</span>
                    </div>
                    <p class="el-subtle mt-1">
                        Base salary for {{ formatMonthLabel(selectedMonth) }}, in ringgit. Extra income is added before the split; the ledger stores sen.
                    </p>
                </div>
                <button v-if="currentSalary" type="button" class="el-btn-danger h-9" @click="deleteMonth">
                    <LedgerIcon name="trash" :size="14" />
                    Reset / Delete month
                </button>
            </div>

            <form class="mt-5 grid grid-cols-1 items-end gap-3 md:grid-cols-[1fr_2fr_auto]" @submit.prevent="submitSalary">
                <label class="el-label">
                    Base salary
                    <span class="relative block">
                        <span class="pointer-events-none absolute inset-y-0 left-3 top-1.5 flex items-center text-sm text-zinc-500">RM</span>
                        <input v-model="salaryAmountRm" type="number" min="0.01" step="0.01" required placeholder="0.00" class="el-input pl-11" />
                    </span>
                </label>
                <label class="el-label">
                    Notes
                    <input v-model="salaryForm.notes" type="text" maxlength="500" placeholder="Optional" class="el-input" />
                </label>
                <button type="submit" class="el-btn-primary" :disabled="salaryForm.processing">
                    {{ currentSalary ? 'Save & recalculate' : 'Allocate monthly salary' }}
                </button>
            </form>
            <div class="mt-2 grid gap-1 text-sm text-rose-400">
                <p v-if="salaryForm.errors.net_amount_cents">{{ salaryForm.errors.net_amount_cents }}</p>
                <p v-if="salaryForm.errors.month_year">{{ salaryForm.errors.month_year }}</p>
            </div>

            <p
                v-if="currentSalary && deletionImpact.adjustmentCount > 0"
                class="mt-3 flex gap-2 rounded-xl border border-amber-500/20 bg-amber-500/[0.06] px-3 py-2 text-xs text-amber-300 tabular-nums"
            >
                <LedgerIcon name="alert" :size="14" class="mt-px" />
                This month scheduled {{ deletionImpact.adjustmentCount }} future payback(s) ({{ deletionImpact.months.join(', ') }}). Deleting it cancels them.
            </p>

            <button v-if="currentSalary === null && salarySetting" type="button" class="el-btn-secondary mt-4 w-full" @click="autoAllocate">
                <LedgerIcon name="bolt" :size="15" class="text-emerald-400" />
                Auto-allocate {{ formatMonthLabel(selectedMonth) }} with default salary ({{ formatRM(salarySetting.default_net_amount_cents) }})
            </button>
        </section>

        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-12">
            <section class="el-card p-5 sm:p-6 lg:col-span-7">
                <h2 class="el-heading">Additional income</h2>
                <p class="el-subtle mt-1">Bonuses and side income expand this month's split.</p>

                <p v-if="currentSalary === null" class="mt-6 rounded-xl border border-dashed border-white/[0.09] px-4 py-6 text-center text-sm text-zinc-500">
                    Allocate {{ formatMonthLabel(selectedMonth) }} first to add extra income.
                </p>

                <template v-else>
                    <form class="mt-5 grid grid-cols-1 items-end gap-3 sm:grid-cols-[1fr_1fr_auto] xl:grid-cols-[1.6fr_1fr_1fr_auto]" @submit.prevent="submitAdditionalIncome">
                        <label class="el-label sm:col-span-3 xl:col-span-1">
                            Source
                            <input
                                v-model="additionalForm.description"
                                type="text"
                                maxlength="255"
                                required
                                placeholder="Side gig / bonus"
                                class="el-input"
                            />
                        </label>
                        <label class="el-label">
                            Amount
                            <span class="relative block">
                                <span class="pointer-events-none absolute inset-y-0 left-3 top-1.5 flex items-center text-sm text-zinc-500">RM</span>
                                <input v-model="additionalAmountRm" type="number" min="0.01" step="0.01" required placeholder="0.00" class="el-input pl-11" />
                            </span>
                        </label>
                        <label class="el-label">
                            Date
                            <input v-model="additionalForm.received_date" type="date" required class="el-input [color-scheme:dark]" />
                        </label>
                        <button type="submit" class="el-btn-secondary" :disabled="additionalForm.processing">
                            <LedgerIcon name="plus" :size="14" />
                            Add income
                        </button>
                    </form>
                    <div class="mt-2 grid gap-1 text-sm text-rose-400">
                        <p v-if="additionalForm.errors.amount_cents">{{ additionalForm.errors.amount_cents }}</p>
                        <p v-if="additionalForm.errors.description">{{ additionalForm.errors.description }}</p>
                    </div>

                    <p v-if="(currentSalary.additional_incomes ?? []).length === 0" class="mt-5 text-sm text-zinc-500">No additional income this month.</p>
                    <ul v-else class="mt-5 divide-y divide-white/[0.05] rounded-xl border border-white/[0.07]">
                        <li
                            v-for="income in currentSalary.additional_incomes ?? []"
                            :key="income.id"
                            class="flex items-center justify-between gap-3 px-4 py-3"
                        >
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-zinc-100">{{ income.description }}</p>
                                <p class="mt-0.5 text-xs text-zinc-500 tabular-nums">{{ formatDayMonth(income.received_date) }}</p>
                            </div>
                            <div class="flex items-center gap-1">
                                <span class="text-sm font-semibold text-emerald-400 tabular-nums">+ {{ formatRM(income.amount_cents) }}</span>
                                <button
                                    type="button"
                                    class="el-btn-ghost-danger w-8 px-0 text-zinc-600"
                                    :aria-label="`Remove ${income.description}`"
                                    title="Remove income"
                                    @click="deleteAdditionalIncome(income.id)"
                                >
                                    <LedgerIcon name="trash" :size="14" />
                                </button>
                            </div>
                        </li>
                    </ul>
                </template>
            </section>

            <form class="el-card p-5 sm:p-6 lg:col-span-5" @submit.prevent="submitSalarySetting">
                <h2 class="el-heading">Payday schedule</h2>
                <p class="el-subtle mt-1">Sets the weekday-adjusted payday that powers the countdown and daily allowance.</p>

                <div class="mt-5 grid gap-4">
                    <label class="el-label">
                        Default repetitive net salary
                        <span class="relative block">
                            <span class="pointer-events-none absolute inset-y-0 left-3 top-1.5 flex items-center text-sm text-zinc-500">RM</span>
                            <input v-model="settingAmountRm" type="number" min="0.01" step="0.01" required placeholder="0.00" class="el-input pl-11" />
                        </span>
                    </label>
                    <label class="el-label">
                        Payday day
                        <input v-model.number="settingForm.payday_day" type="number" min="1" max="28" required class="el-input" />
                    </label>
                    <div>
                        <p class="el-label">Weekend rule</p>
                        <p class="el-recessed mt-1.5 flex h-10 items-center gap-2 px-3 text-sm text-zinc-300 tabular-nums">
                            <LedgerIcon name="calendar" :size="14" class="text-zinc-500" />
                            {{ weekendRuleLabel }}
                        </p>
                    </div>
                </div>

                <div class="mt-3 grid gap-1 text-sm text-rose-400">
                    <p v-if="settingForm.errors.default_net_amount_cents">{{ settingForm.errors.default_net_amount_cents }}</p>
                    <p v-if="settingForm.errors.payday_day">{{ settingForm.errors.payday_day }}</p>
                </div>

                <button type="submit" class="el-btn-secondary mt-3 w-full" :disabled="settingForm.processing">Save payday rule</button>
            </form>
        </div>
    </div>
</template>
