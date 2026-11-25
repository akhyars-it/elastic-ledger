<script setup lang="ts">
import { centsToRm, displayDate, formatRM, ordinal, rmToCents, type SalaryIncome, type SalarySetting } from '@/types/ledger';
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

    return `Day ${day} — "If Saturday -> ${ordinal(day - 1)}, If Sunday -> ${ordinal(day + 1)}"`;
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
        lines.push('', `⚠ ${impact.shockLogCount} shock resolution(s) will be deleted.`);
    }

    if (impact.adjustmentCount > 0) {
        lines.push(
            `⚠ ${impact.adjustmentCount} scheduled future payback(s) will be cancelled (${impact.months.join(', ')}). Already allocated months get their ceilings back.`,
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
        <section class="rounded-2xl border border-slate-800 bg-slate-900 p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-sm font-semibold tracking-wide text-slate-300 uppercase">Salary allocator</h2>
                    <p class="mt-1 text-xs text-slate-500">Base salary is in ringgit. Extra income is added before the split. The ledger stores sen.</p>
                </div>
                <span
                    v-if="currentSalary === null"
                    class="rounded-full border border-slate-600 px-3 py-1 text-[11px] font-semibold tracking-wide text-slate-300"
                >
                    UNALLOCATED MONTH
                </span>
                <span
                    v-else
                    class="rounded-full border border-emerald-500/40 bg-emerald-500/10 px-3 py-1 text-[11px] font-semibold tracking-wide text-emerald-200"
                >
                    ACTIVE LEDGER • Allocated using {{ activeRuleName ?? 'the active rule' }}
                </span>
            </div>
            <form class="mt-4 grid gap-3 md:grid-cols-[1fr_2fr_auto]" @submit.prevent="submitSalary">
                <label class="text-xs tracking-wide text-slate-400 uppercase">
                    Base salary (RM)
                    <input
                        v-model="salaryAmountRm"
                        type="number"
                        min="0.01"
                        step="0.01"
                        required
                        class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                    />
                </label>
                <label class="text-xs tracking-wide text-slate-400 uppercase">
                    Notes
                    <input
                        v-model="salaryForm.notes"
                        type="text"
                        maxlength="500"
                        class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                    />
                </label>
                <div class="flex flex-wrap items-end gap-2 self-end">
                    <button
                        type="submit"
                        class="rounded-lg bg-emerald-400 px-4 py-2 text-sm font-semibold text-slate-950 disabled:opacity-60"
                        :disabled="salaryForm.processing"
                    >
                        {{ currentSalary ? 'Save & Recalculate Split' : 'Allocate Monthly Salary' }}
                    </button>
                    <button
                        v-if="currentSalary"
                        type="button"
                        class="rounded-lg bg-rose-500 px-4 py-2 text-sm font-semibold text-white"
                        @click="deleteMonth"
                    >
                        Reset / Delete Month
                    </button>
                </div>
            </form>
            <p v-if="salaryForm.errors.net_amount_cents" class="mt-2 text-sm text-rose-300">
                {{ salaryForm.errors.net_amount_cents }}
            </p>
            <p v-if="salaryForm.errors.month_year" class="mt-2 text-sm text-rose-300">{{ salaryForm.errors.month_year }}</p>
            <p v-if="currentSalary && deletionImpact.adjustmentCount > 0" class="mt-2 text-xs text-amber-200">
                This month scheduled {{ deletionImpact.adjustmentCount }} future payback(s) ({{ deletionImpact.months.join(', ') }}).
                Deleting it cancels them.
            </p>

            <button
                v-if="currentSalary === null && salarySetting"
                type="button"
                class="mt-4 w-full rounded-lg bg-emerald-400 px-4 py-3 text-sm font-semibold text-slate-950"
                @click="autoAllocate"
            >
                ⚡ Auto-Allocate {{ selectedMonth }} with Default Salary ({{ formatRM(salarySetting.default_net_amount_cents) }})
            </button>

            <div v-if="currentSalary" class="mt-5 grid gap-4">
                <div class="flex flex-wrap gap-2 text-xs font-semibold">
                    <span class="rounded-full border border-slate-700 px-3 py-1 text-slate-200">
                        Base Salary: {{ formatRM(currentSalary.base_salary_cents) }}
                    </span>
                    <span class="rounded-full border border-slate-700 px-3 py-1 text-slate-200">
                        + Additional Income: {{ formatRM(currentSalary.additional_income_cents) }}
                    </span>
                    <span class="rounded-full border border-emerald-500/40 bg-emerald-500/10 px-3 py-1 text-emerald-100">
                        = Total Distributable Net: {{ formatRM(currentSalary.net_amount_cents) }}
                    </span>
                </div>

                <form class="grid gap-3 md:grid-cols-[2fr_1fr_1fr_auto]" @submit.prevent="submitAdditionalIncome">
                    <label class="text-xs tracking-wide text-slate-400 uppercase">
                        Additional income
                        <input
                            v-model="additionalForm.description"
                            type="text"
                            maxlength="255"
                            required
                            placeholder="Side Gig / Bonus"
                            class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                        />
                    </label>
                    <label class="text-xs tracking-wide text-slate-400 uppercase">
                        Amount (RM)
                        <input
                            v-model="additionalAmountRm"
                            type="number"
                            min="0.01"
                            step="0.01"
                            required
                            class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                        />
                    </label>
                    <label class="text-xs tracking-wide text-slate-400 uppercase">
                        Date
                        <input
                            v-model="additionalForm.received_date"
                            type="date"
                            required
                            class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                        />
                    </label>
                    <button
                        type="submit"
                        class="self-end rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-950 disabled:opacity-60"
                        :disabled="additionalForm.processing"
                    >
                        Add income
                    </button>
                </form>
                <p v-if="additionalForm.errors.amount_cents" class="text-sm text-rose-300">{{ additionalForm.errors.amount_cents }}</p>
                <p v-if="additionalForm.errors.description" class="text-sm text-rose-300">{{ additionalForm.errors.description }}</p>

                <ul class="grid gap-2">
                    <li v-if="(currentSalary.additional_incomes ?? []).length === 0" class="text-sm text-slate-500">
                        No additional income this month.
                    </li>
                    <li
                        v-for="income in currentSalary.additional_incomes ?? []"
                        :key="income.id"
                        class="flex items-center justify-between gap-3 rounded-xl border border-slate-800 px-3 py-2 text-sm"
                    >
                        <span>
                            <span class="block text-white">{{ income.description }}</span>
                            <span class="text-xs text-slate-500">{{ displayDate(income.received_date) }}</span>
                        </span>
                        <span class="flex items-center gap-3">
                            <span>{{ formatRM(income.amount_cents) }}</span>
                            <button
                                type="button"
                                class="rounded-md border border-rose-500/40 px-2 py-1 text-xs font-semibold text-rose-300"
                                @click="deleteAdditionalIncome(income.id)"
                            >
                                ×
                            </button>
                        </span>
                    </li>
                </ul>
            </div>

            <form class="mt-6 grid gap-3 border-t border-slate-800 pt-5 md:grid-cols-[1fr_8rem_2fr_auto]" @submit.prevent="submitSalarySetting">
                <label class="text-xs tracking-wide text-slate-400 uppercase">
                    Default repetitive net salary (RM)
                    <input
                        v-model="settingAmountRm"
                        type="number"
                        min="0.01"
                        step="0.01"
                        required
                        class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                    />
                </label>
                <label class="text-xs tracking-wide text-slate-400 uppercase">
                    Payday day
                    <input
                        v-model.number="settingForm.payday_day"
                        type="number"
                        min="1"
                        max="28"
                        required
                        class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                    />
                </label>
                <label class="text-xs tracking-wide text-slate-400 uppercase">
                    Payday rule
                    <input
                        :value="weekendRuleLabel"
                        type="text"
                        readonly
                        class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-200"
                    />
                </label>
                <button
                    type="submit"
                    class="self-end rounded-lg border border-slate-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
                    :disabled="settingForm.processing"
                >
                    Save payday rule
                </button>
            </form>
            <p v-if="settingForm.errors.default_net_amount_cents" class="mt-2 text-sm text-rose-300">
                {{ settingForm.errors.default_net_amount_cents }}
            </p>
            <p v-if="settingForm.errors.payday_day" class="mt-2 text-sm text-rose-300">{{ settingForm.errors.payday_day }}</p>
            <p class="mt-2 text-xs text-slate-500">
                The payday rule calculates the exact weekday-adjusted payday for every month and powers the Overview countdown and daily spend allowance.
            </p>
        </section>
    </div>
</template>
