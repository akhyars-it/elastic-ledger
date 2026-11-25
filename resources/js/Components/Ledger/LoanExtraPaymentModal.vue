<script setup lang="ts">
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import { centsToRm, defaultExpenseDate, formatMonthShort, formatRM, rmToCents, type Loan, type SalaryIncome } from '@/types/ledger';
import { extraPaymentsByMonth, simulateLoan } from '@/types/loans';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    show: boolean;
    loan: Loan | null;
    selectedMonth: string;
    currentSalary: SalaryIncome | null;
    activeCategories: string[];
}>();

const emit = defineEmits<{
    close: [];
}>();

const amountRm = ref('');

const form = useForm({
    amount_cents: 0,
    payment_date: '',
    deduct_from_budget: true,
    category_name: '',
    notes: '',
});

const paymentMonth = computed(() => form.payment_date.slice(0, 7));

const amountCents = computed(() => Math.max(0, rmToCents(amountRm.value) || 0));

/** The balance left after the payment month's scheduled installment and saved extra payments. */
const maxCents = computed(() => {
    if (!props.loan || paymentMonth.value === '') {
        return 0;
    }

    const entry = simulateLoan(props.loan, extraPaymentsByMonth(props.loan)).find((row) => row.monthYear === paymentMonth.value);

    return entry?.endingBalanceCents ?? 0;
});

const preview = computed(() => {
    if (!props.loan || amountCents.value <= 0 || amountCents.value > maxCents.value) {
        return null;
    }

    const entries = simulateLoan(props.loan, extraPaymentsByMonth(props.loan, { monthYear: paymentMonth.value, amountCents: amountCents.value }));
    const paymentEntry = entries.find((row) => row.monthYear === paymentMonth.value);

    return {
        remainingCents: paymentEntry?.endingBalanceCents ?? 0,
        endMonth: entries.at(-1)?.monthYear ?? null,
        monthsSaved: Math.max(0, props.loan.projected_total_installments - entries.length),
    };
});

const isPaymentMonthAllocated = computed(() => props.currentSalary?.month_year === paymentMonth.value);

const amountError = computed(() => {
    if (amountCents.value <= 0 || maxCents.value <= 0) {
        return null;
    }

    return amountCents.value > maxCents.value ? `The most you can pay in ${formatMonthShort(paymentMonth.value)} is ${formatRM(maxCents.value)}.` : null;
});

const submitDisabled = computed(
    () => form.processing || amountCents.value <= 0 || amountError.value !== null || maxCents.value <= 0 || (form.deduct_from_budget && form.category_name === ''),
);

watch(
    () => [props.show, props.loan?.id] as const,
    ([show]) => {
        if (!show || !props.loan) {
            return;
        }

        amountRm.value = '';
        form.clearErrors();
        form.payment_date = defaultExpenseDate(props.selectedMonth);
        form.deduct_from_budget = props.currentSalary !== null;
        form.category_name = props.activeCategories.includes(props.loan.category_name) ? props.loan.category_name : (props.activeCategories[0] ?? '');
        form.notes = '';
    },
    { immediate: true },
);

function payOffRemaining(): void {
    amountRm.value = centsToRm(maxCents.value);
}

function submit(): void {
    if (!props.loan) {
        return;
    }

    form.amount_cents = amountCents.value;
    form.post(route('loan-extra-payments.store', props.loan.id), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <div v-if="show && loan" class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center">
        <button type="button" class="absolute inset-0 bg-black/70 backdrop-blur-sm" aria-label="Close extra payment" @click="emit('close')" />

        <form
            class="relative max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-white/[0.09] bg-obsidian-surface p-6 shadow-2xl shadow-black/60"
            role="dialog"
            aria-modal="true"
            @submit.prevent="submit"
        >
            <div class="flex items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-medium uppercase tracking-wider text-zinc-500">Extra payment</p>
                    <h2 class="mt-1 font-display text-xl font-semibold tracking-tight text-zinc-50">{{ loan.name }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 tabular-nums">
                        Remaining after {{ paymentMonth ? formatMonthShort(paymentMonth) : 'this month' }}: {{ formatRM(maxCents) }}
                    </p>
                </div>
                <button type="button" class="el-btn-ghost w-8 px-0" aria-label="Close" @click="emit('close')">
                    <LedgerIcon name="x" :size="16" />
                </button>
            </div>

            <div class="mt-6 grid gap-4">
                <div class="grid grid-cols-2 gap-3">
                    <label class="el-label">
                        Amount
                        <span class="relative block">
                            <span class="pointer-events-none absolute inset-y-0 left-3 top-1.5 flex items-center text-sm text-zinc-500">RM</span>
                            <input v-model="amountRm" type="number" min="0.01" step="0.01" required placeholder="0.00" class="el-input pl-11" />
                        </span>
                    </label>
                    <label class="el-label">
                        Payment date
                        <input v-model="form.payment_date" type="date" required class="el-input [color-scheme:dark]" />
                    </label>
                </div>

                <button type="button" class="el-btn-secondary h-9 w-full" :disabled="maxCents <= 0" @click="payOffRemaining">
                    Pay off remaining ({{ formatRM(maxCents) }})
                </button>

                <p v-if="maxCents <= 0 && paymentMonth" class="text-sm text-amber-300">
                    Nothing is left to pay in {{ formatMonthShort(paymentMonth) }}. Pick a month inside the loan's schedule.
                </p>
                <p v-if="amountError" class="text-sm text-rose-400">{{ amountError }}</p>

                <div class="el-recessed p-3.5">
                    <label class="flex cursor-pointer items-start justify-between gap-3">
                        <span>
                            <span class="block text-sm font-medium text-zinc-100">Deduct from this month's budget</span>
                            <span class="mt-0.5 block text-xs text-zinc-500">Turn off when paid from outside savings or an FD, so no budget shock is triggered.</span>
                        </span>
                        <input
                            v-model="form.deduct_from_budget"
                            type="checkbox"
                            class="mt-0.5 h-5 w-5 rounded border-white/20 bg-obsidian-recessed text-emerald-500 focus:ring-emerald-500/30 focus:ring-offset-0"
                        />
                    </label>
                    <label v-if="form.deduct_from_budget" class="el-label mt-3">
                        Category
                        <select v-model="form.category_name" required class="el-input">
                            <option v-for="categoryName in activeCategories" :key="categoryName" :value="categoryName">{{ categoryName }}</option>
                        </select>
                    </label>
                    <p v-if="form.deduct_from_budget && paymentMonth && !isPaymentMonthAllocated" class="mt-2 text-xs text-amber-300">
                        {{ formatMonthShort(paymentMonth) }} must already be allocated to deduct from its budget.
                    </p>
                </div>

                <label class="el-label">
                    Notes
                    <input v-model="form.notes" type="text" maxlength="255" placeholder="Optional" class="el-input" />
                </label>

                <dl v-if="preview" class="grid grid-cols-3 gap-2">
                    <div class="el-recessed px-3 py-2.5">
                        <dt class="text-xs text-zinc-500">New balance</dt>
                        <dd class="mt-1 text-sm font-semibold text-zinc-100 tabular-nums">{{ formatRM(preview.remainingCents) }}</dd>
                    </div>
                    <div class="el-recessed px-3 py-2.5">
                        <dt class="text-xs text-zinc-500">Paid off</dt>
                        <dd class="mt-1 text-sm font-semibold text-emerald-400 tabular-nums">{{ preview.endMonth ? formatMonthShort(preview.endMonth) : '—' }}</dd>
                    </div>
                    <div class="el-recessed px-3 py-2.5">
                        <dt class="text-xs text-zinc-500">Months saved</dt>
                        <dd class="mt-1 text-sm font-semibold text-zinc-100 tabular-nums">{{ preview.monthsSaved }}</dd>
                    </div>
                </dl>

                <div class="grid gap-1 text-sm text-rose-400">
                    <p v-if="form.errors.amount_cents">{{ form.errors.amount_cents }}</p>
                    <p v-if="form.errors.payment_date">{{ form.errors.payment_date }}</p>
                    <p v-if="form.errors.category_name">{{ form.errors.category_name }}</p>
                    <p v-if="(form.errors as Record<string, string>).extra_payment">{{ (form.errors as Record<string, string>).extra_payment }}</p>
                </div>

                <button type="submit" class="el-btn-primary w-full" :disabled="submitDisabled">
                    {{ form.processing ? 'Recording…' : 'Record extra payment' }}
                </button>
            </div>
        </form>
    </div>
</template>
