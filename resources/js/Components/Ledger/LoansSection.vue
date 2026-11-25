<script setup lang="ts">
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import LoanExtraPaymentModal from '@/Components/Ledger/LoanExtraPaymentModal.vue';
import {
    centsToRm,
    formatDayMonth,
    formatMonthShort,
    formatRM,
    rmToCents,
    shiftMonth,
    type Loan,
    type LoanCalculationMode,
    type SalaryIncome,
} from '@/types/ledger';
import { formatRateBps, LOAN_MODE_LABELS, loanBaseline, loanProgressPercent } from '@/types/loans';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type DurationUnit = 'months' | 'years';

const props = defineProps<{
    loans: Loan[];
    activeCategories: string[];
    selectedMonth: string;
    currentSalary: SalaryIncome | null;
    unmatchedLoanWarnings: string[];
}>();

const modes: LoanCalculationMode[] = ['monthly_amount', 'flat_rate', 'reducing_balance'];

const formOpen = ref(false);
const editingLoanId = ref<number | null>(null);
const principalRm = ref('');
const monthlyRm = ref('');
const ratePercent = ref('');
const durationValue = ref<number | ''>(12);
const durationUnit = ref<DurationUnit>('months');
const extraPaymentLoan = ref<Loan | null>(null);

const loanForm = useForm({
    name: '',
    category_name: '',
    principal_cents: 0,
    calculation_mode: 'flat_rate' as LoanCalculationMode,
    interest_rate_bps: null as number | null,
    monthly_payment_cents: null as number | null,
    term_months: 12,
    start_month_year: props.selectedMonth,
    day_of_month: 1,
    notes: '',
    month_year: props.selectedMonth,
});

const termMonths = computed(() => {
    const value = Number(durationValue.value);

    return Number.isFinite(value) && value > 0 ? Math.round(durationUnit.value === 'years' ? value * 12 : value) : 0;
});

const rateBps = computed(() => (ratePercent.value === '' ? null : Math.round(Number(ratePercent.value) * 100)));

const monthlyPaymentCents = computed(() => (monthlyRm.value === '' ? null : rmToCents(monthlyRm.value)));

/** Live preview of the figures the server will store. */
const preview = computed(() => {
    const baseline = loanBaseline(
        rmToCents(principalRm.value),
        termMonths.value,
        loanForm.calculation_mode,
        loanForm.calculation_mode === 'monthly_amount' ? null : rateBps.value,
        loanForm.calculation_mode === 'monthly_amount' ? monthlyPaymentCents.value : null,
    );

    if (!baseline || !/^\d{4}-\d{2}$/.test(loanForm.start_month_year)) {
        return null;
    }

    return { ...baseline, endMonth: shiftMonth(loanForm.start_month_year, termMonths.value - 1) };
});

const totalMonthlyDeductionCents = computed(() =>
    props.loans.reduce((sum, loan) => sum + (loan.is_active ? loan.month_scheduled_cents : 0), 0),
);

watch(
    () => props.selectedMonth,
    (month) => {
        loanForm.month_year = month;

        if (editingLoanId.value === null) {
            loanForm.start_month_year = month;
        }
    },
);

function resetForm(): void {
    editingLoanId.value = null;
    loanForm.clearErrors();
    loanForm.name = '';
    loanForm.category_name = props.activeCategories[0] ?? '';
    loanForm.calculation_mode = 'flat_rate';
    loanForm.start_month_year = props.selectedMonth;
    loanForm.day_of_month = 1;
    loanForm.notes = '';
    principalRm.value = '';
    monthlyRm.value = '';
    ratePercent.value = '';
    durationValue.value = 12;
    durationUnit.value = 'months';
}

function openNewLoan(): void {
    resetForm();
    formOpen.value = true;
}

function startEdit(loan: Loan): void {
    loanForm.clearErrors();
    editingLoanId.value = loan.id;
    loanForm.name = loan.name;
    loanForm.category_name = props.activeCategories.includes(loan.category_name) ? loan.category_name : '';
    loanForm.calculation_mode = loan.calculation_mode;
    loanForm.start_month_year = loan.start_month_year;
    loanForm.day_of_month = loan.day_of_month;
    loanForm.notes = loan.notes ?? '';
    principalRm.value = centsToRm(loan.principal_cents);
    monthlyRm.value = loan.calculation_mode === 'monthly_amount' ? centsToRm(loan.monthly_payment_cents) : '';
    ratePercent.value = loan.interest_rate_bps === null ? '' : formatRateBps(loan.interest_rate_bps);

    const inYears = loan.term_months % 12 === 0 && loan.term_months >= 12;
    durationUnit.value = inYears ? 'years' : 'months';
    durationValue.value = inYears ? loan.term_months / 12 : loan.term_months;
    formOpen.value = true;
}

function closeForm(): void {
    formOpen.value = false;
    resetForm();
}

function submitLoan(): void {
    loanForm.principal_cents = rmToCents(principalRm.value);
    loanForm.term_months = termMonths.value;
    loanForm.interest_rate_bps = loanForm.calculation_mode === 'monthly_amount' ? null : rateBps.value;
    loanForm.monthly_payment_cents = loanForm.calculation_mode === 'monthly_amount' ? monthlyPaymentCents.value : null;
    loanForm.month_year = props.selectedMonth;

    const options = { preserveScroll: true, onSuccess: () => closeForm() };

    if (editingLoanId.value === null) {
        loanForm.post(route('loans.store'), options);
    } else {
        loanForm.put(route('loans.update', editingLoanId.value), options);
    }
}

function toggleLoan(loan: Loan): void {
    router.patch(route('loans.toggle', loan.id), {}, { preserveScroll: true });
}

function deleteLoan(loan: Loan): void {
    if (!confirm(`Delete ${loan.name}? Installments already logged stay in their months; its extra payment records are removed.`)) {
        return;
    }

    router.delete(route('loans.destroy', loan.id), { preserveScroll: true });
}

function syncLoans(): void {
    router.post(route('loans.sync'), { month_year: props.selectedMonth }, { preserveScroll: true });
}

function deleteExtraPayment(extraPaymentId: number): void {
    router.delete(route('loan-extra-payments.destroy', extraPaymentId), { preserveScroll: true });
}

function rateLabel(loan: Loan): string {
    return loan.calculation_mode === 'monthly_amount' ? LOAN_MODE_LABELS.monthly_amount : `${formatRateBps(loan.interest_rate_bps)}% ${loan.calculation_mode === 'flat_rate' ? 'flat' : 'reducing'}`;
}
</script>

<template>
    <section class="el-card">
        <div class="flex flex-wrap items-start justify-between gap-3 p-5 sm:p-6">
            <div>
                <h2 class="el-heading">Loans &amp; installments</h2>
                <p class="el-subtle mt-1">Deducted automatically on each allocated month, and stopped once paid off.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="el-pill-neutral h-7 px-3 text-xs">This month {{ formatRM(totalMonthlyDeductionCents) }}</span>
                <button v-if="currentSalary && loans.length > 0" type="button" class="el-btn-secondary h-9" @click="syncLoans">
                    <LedgerIcon name="refresh" :size="14" />
                    Sync loans to month
                </button>
                <button v-if="!formOpen" type="button" class="el-btn-primary h-9" :disabled="activeCategories.length === 0" @click="openNewLoan">
                    <LedgerIcon name="plus" :size="14" />
                    New loan
                </button>
            </div>
        </div>

        <div v-if="unmatchedLoanWarnings.length > 0" class="grid gap-2 px-5 pb-4 sm:px-6">
            <p
                v-for="warning in unmatchedLoanWarnings"
                :key="warning"
                class="flex gap-2 rounded-xl border border-amber-500/20 bg-amber-500/[0.06] px-3 py-2 text-sm text-amber-300"
            >
                <LedgerIcon name="alert" :size="15" class="mt-0.5" />
                {{ warning }}
            </p>
        </div>

        <form v-if="formOpen" class="border-y border-white/[0.06] bg-obsidian-recessed/60 px-5 py-5 sm:px-6" @submit.prevent="submitLoan">
            <div class="flex items-center justify-between gap-3">
                <h3 class="font-display text-sm font-semibold tracking-tight text-zinc-100">{{ editingLoanId === null ? 'New loan' : 'Edit loan' }}</h3>
                <button type="button" class="el-btn-ghost" @click="closeForm">Cancel</button>
            </div>

            <div class="mt-4 flex max-w-full gap-1 overflow-x-auto rounded-lg border border-white/[0.07] bg-obsidian-recessed p-0.5">
                <button
                    v-for="mode in modes"
                    :key="mode"
                    type="button"
                    class="h-8 flex-1 whitespace-nowrap rounded-md px-3 text-xs transition"
                    :class="loanForm.calculation_mode === mode ? 'bg-white/[0.09] font-semibold text-zinc-50' : 'font-medium text-zinc-500 hover:text-zinc-200'"
                    @click="loanForm.calculation_mode = mode"
                >
                    {{ LOAN_MODE_LABELS[mode] }}
                </button>
            </div>

            <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <label class="el-label sm:col-span-2">
                    Name
                    <input v-model="loanForm.name" type="text" maxlength="255" required placeholder="Car loan" class="el-input" />
                </label>
                <label class="el-label">
                    Category
                    <select v-model="loanForm.category_name" required class="el-input">
                        <option value="" disabled>Choose a category</option>
                        <option v-for="categoryName in activeCategories" :key="categoryName" :value="categoryName">{{ categoryName }}</option>
                    </select>
                </label>
                <label class="el-label">
                    Principal
                    <span class="relative block">
                        <span class="pointer-events-none absolute inset-y-0 left-3 top-1.5 flex items-center text-sm text-zinc-500">RM</span>
                        <input v-model="principalRm" type="number" min="0.01" step="0.01" required placeholder="0.00" class="el-input pl-11" />
                    </span>
                </label>

                <div class="el-label">
                    Duration
                    <div class="mt-1.5 flex gap-2">
                        <input v-model.number="durationValue" type="number" min="1" :max="durationUnit === 'years' ? 50 : 600" required class="el-input mt-0" />
                        <div class="flex shrink-0 rounded-xl border border-white/[0.09] bg-obsidian-recessed p-0.5">
                            <button
                                v-for="unit in ['months', 'years'] as const"
                                :key="unit"
                                type="button"
                                class="h-[34px] rounded-lg px-2.5 text-xs capitalize transition"
                                :class="durationUnit === unit ? 'bg-white/[0.09] font-semibold text-zinc-50' : 'text-zinc-500 hover:text-zinc-200'"
                                @click="durationUnit = unit"
                            >
                                {{ unit }}
                            </button>
                        </div>
                    </div>
                </div>

                <label v-if="loanForm.calculation_mode === 'monthly_amount'" class="el-label">
                    Monthly payment
                    <span class="relative block">
                        <span class="pointer-events-none absolute inset-y-0 left-3 top-1.5 flex items-center text-sm text-zinc-500">RM</span>
                        <input v-model="monthlyRm" type="number" min="0.01" step="0.01" placeholder="Blank = equal split" class="el-input pl-11" />
                    </span>
                </label>
                <label v-else class="el-label">
                    Interest rate (% p.a.)
                    <input v-model="ratePercent" type="number" min="0" max="50" step="0.01" required placeholder="3.50" class="el-input" />
                </label>

                <label class="el-label">
                    Start month
                    <input v-model="loanForm.start_month_year" type="month" required class="el-input [color-scheme:dark]" />
                </label>
                <label class="el-label">
                    Deduction day
                    <input v-model.number="loanForm.day_of_month" type="number" min="1" max="28" required class="el-input" />
                </label>
                <label class="el-label sm:col-span-2 lg:col-span-4">
                    Notes
                    <input v-model="loanForm.notes" type="text" maxlength="1000" placeholder="Optional" class="el-input" />
                </label>
            </div>

            <dl v-if="preview" class="mt-4 grid grid-cols-2 gap-2 lg:grid-cols-4">
                <div class="el-recessed px-3 py-2.5">
                    <dt class="text-xs text-zinc-500">Monthly payment</dt>
                    <dd class="mt-1 text-sm font-semibold text-zinc-100 tabular-nums">
                        {{ formatRM(preview.monthlyCents) }}
                        <span v-if="preview.finalCents !== preview.monthlyCents" class="block text-xs font-normal text-zinc-500">
                            Final {{ formatRM(preview.finalCents) }}
                        </span>
                    </dd>
                </div>
                <div class="el-recessed px-3 py-2.5">
                    <dt class="text-xs text-zinc-500">Total payable</dt>
                    <dd class="mt-1 text-sm font-semibold text-zinc-100 tabular-nums">{{ formatRM(preview.totalPayableCents) }}</dd>
                </div>
                <div class="el-recessed px-3 py-2.5">
                    <dt class="text-xs text-zinc-500">Total interest</dt>
                    <dd class="mt-1 text-sm font-semibold text-amber-300 tabular-nums">{{ formatRM(preview.totalInterestCents) }}</dd>
                </div>
                <div class="el-recessed px-3 py-2.5">
                    <dt class="text-xs text-zinc-500">Auto-stops after</dt>
                    <dd class="mt-1 text-sm font-semibold text-emerald-400 tabular-nums">{{ formatMonthShort(preview.endMonth) }}</dd>
                </div>
            </dl>
            <p v-else class="mt-4 text-xs text-zinc-500">Enter a principal, duration and {{ loanForm.calculation_mode === 'monthly_amount' ? 'monthly payment' : 'rate' }} to preview the schedule.</p>

            <div class="mt-3 grid gap-1 text-sm text-rose-400">
                <p v-for="(message, field) in loanForm.errors" :key="field">{{ message }}</p>
            </div>

            <button type="submit" class="el-btn-primary mt-3" :disabled="loanForm.processing || preview === null">
                {{ editingLoanId === null ? 'Add loan' : 'Save changes' }}
            </button>
        </form>

        <div class="p-5 sm:p-6" :class="formOpen ? '' : 'pt-0 sm:pt-0'">
            <p v-if="loans.length === 0" class="rounded-xl border border-dashed border-white/[0.09] px-4 py-8 text-center text-sm text-zinc-500">
                No loans yet. Add a car loan, housing loan or instalment plan to deduct it automatically each month.
            </p>

            <div v-else class="grid grid-cols-1 gap-4 xl:grid-cols-2">
                <article
                    v-for="loan in loans"
                    :key="loan.id"
                    class="rounded-xl border p-4"
                    :class="loan.is_completed ? 'border-emerald-500/20 bg-emerald-500/[0.03]' : 'border-white/[0.08] bg-obsidian-recessed'"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="truncate font-display text-sm font-semibold tracking-tight" :class="loan.is_active ? 'text-zinc-100' : 'text-zinc-500'">
                                {{ loan.name }}
                            </h3>
                            <p class="mt-0.5 text-xs text-zinc-500 tabular-nums">{{ loan.category_name }} · {{ rateLabel(loan) }} · day {{ loan.day_of_month }}</p>
                        </div>
                        <span v-if="loan.is_completed" class="el-pill-positive">
                            <LedgerIcon name="check" :size="11" />
                            Paid off
                        </span>
                        <span v-else-if="!loan.is_active" class="el-pill-neutral">Paused</span>
                        <span v-else-if="loan.projected_end_month_year" class="el-pill-neutral">Ends {{ formatMonthShort(loan.projected_end_month_year) }}</span>
                    </div>

                    <div class="mt-4 flex items-end justify-between gap-3">
                        <div>
                            <p class="text-xs text-zinc-500">Remaining balance</p>
                            <p class="mt-0.5 font-display text-xl font-bold tracking-tight text-zinc-50 tabular-nums">{{ formatRM(loan.remaining_balance_cents) }}</p>
                        </div>
                        <div class="text-right">
                            <p class="text-xs text-zinc-500">Monthly</p>
                            <p class="mt-0.5 text-sm font-semibold text-zinc-100 tabular-nums">{{ formatRM(loan.monthly_payment_cents) }}</p>
                        </div>
                    </div>

                    <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-white/[0.06]">
                        <div
                            class="h-full rounded-full transition-all"
                            :class="loan.is_completed ? 'bg-emerald-400' : 'bg-sky-400'"
                            :style="{ width: `${loanProgressPercent(loan)}%` }"
                        />
                    </div>
                    <p class="mt-1.5 flex flex-wrap justify-between gap-x-3 text-xs text-zinc-500 tabular-nums">
                        <span>{{ loan.installments_completed }} / {{ loan.projected_total_installments }} months</span>
                        <span v-if="loan.month_installment_number !== null">
                            {{ formatMonthShort(selectedMonth) }}: {{ formatRM(loan.month_scheduled_cents) }} ({{ loan.month_installment_number }}/{{ loan.projected_total_installments }})
                        </span>
                    </p>

                    <p v-if="loan.months_saved > 0" class="mt-3 rounded-lg bg-emerald-500/[0.06] px-3 py-2 text-xs text-emerald-300 tabular-nums">
                        Ends {{ loan.projected_end_month_year ? formatMonthShort(loan.projected_end_month_year) : '' }} instead of
                        {{ formatMonthShort(loan.original_end_month_year) }}: {{ loan.months_saved }} month{{ loan.months_saved === 1 ? '' : 's' }} saved<template
                            v-if="loan.interest_saved_cents > 0"
                            >, {{ formatRM(loan.interest_saved_cents) }} interest saved</template
                        >.
                    </p>

                    <ul v-if="loan.extra_payments.length > 0" class="mt-3 divide-y divide-white/[0.05] rounded-lg border border-white/[0.06]">
                        <li v-for="payment in loan.extra_payments" :key="payment.id" class="flex items-center justify-between gap-2 px-3 py-2 text-xs">
                            <span class="flex items-center gap-2 text-zinc-400 tabular-nums">
                                {{ formatDayMonth(payment.payment_date) }}
                                <span :class="payment.expense_id === null ? 'el-pill-neutral' : 'el-pill-positive'">
                                    {{ payment.expense_id === null ? 'External' : 'Budget' }}
                                </span>
                            </span>
                            <span class="flex items-center gap-1">
                                <span class="font-semibold text-zinc-200 tabular-nums">{{ formatRM(payment.amount_cents) }}</span>
                                <button
                                    type="button"
                                    class="el-btn-ghost-danger h-7 w-7 px-0"
                                    :aria-label="`Remove extra payment of ${formatRM(payment.amount_cents)}`"
                                    title="Remove extra payment"
                                    @click="deleteExtraPayment(payment.id)"
                                >
                                    <LedgerIcon name="undo" :size="13" />
                                </button>
                            </span>
                        </li>
                    </ul>

                    <div class="mt-4 flex flex-wrap items-center gap-1 border-t border-white/[0.06] pt-3">
                        <button
                            type="button"
                            class="el-btn-secondary h-8 px-3 text-xs"
                            :disabled="loan.max_extra_payment_cents <= 0 && loan.is_completed"
                            @click="extraPaymentLoan = loan"
                        >
                            <LedgerIcon name="plus" :size="13" />
                            Extra payment
                        </button>
                        <button type="button" class="el-btn-ghost" @click="startEdit(loan)">
                            <LedgerIcon name="pencil" :size="13" />
                            Edit
                        </button>
                        <button type="button" class="el-btn-ghost" @click="toggleLoan(loan)">
                            {{ loan.is_active ? 'Pause' : 'Resume' }}
                        </button>
                        <button
                            type="button"
                            class="el-btn-ghost-danger ml-auto w-8 px-0"
                            :aria-label="`Delete ${loan.name}`"
                            title="Delete loan"
                            @click="deleteLoan(loan)"
                        >
                            <LedgerIcon name="trash" :size="14" />
                        </button>
                    </div>
                </article>
            </div>
        </div>

        <LoanExtraPaymentModal
            :show="extraPaymentLoan !== null"
            :loan="extraPaymentLoan"
            :selected-month="selectedMonth"
            :current-salary="currentSalary"
            :active-categories="activeCategories"
            @close="extraPaymentLoan = null"
        />
    </section>
</template>
