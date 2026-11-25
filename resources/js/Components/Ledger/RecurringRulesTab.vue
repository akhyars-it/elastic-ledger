<script setup lang="ts">
import { categoryNamesByPriority, centsToRm, formatRM, rmToCents, type AllocationRule, type RecurringExpense, type SalaryIncome } from '@/types/ledger';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    selectedMonth: string;
    currentSalary: SalaryIncome | null;
    allocationRules: AllocationRule[];
    activeRule: AllocationRule | null;
    recurringExpenses: RecurringExpense[];
}>();

const recurringAmountRm = ref('');
const editingRecurringId = ref<number | null>(null);
const editRecurringAmountRm = ref('');

const ruleForm = useForm({
    allocation_rule_id: 0,
    month_year: props.selectedMonth,
});

const recurringForm = useForm({
    category_name: '',
    description: '',
    amount_cents: 0,
    day_of_month: 1,
    month_year: props.selectedMonth,
});

const editRecurringForm = useForm({
    category_name: '',
    description: '',
    amount_cents: 0,
    day_of_month: 1,
    month_year: props.selectedMonth,
});

/** Recurring templates may only target categories in the active rule. */
const activeCategories = computed(() => categoryNamesByPriority(props.activeRule));

const defaultCategory = computed(() => activeCategories.value[0] ?? '');

const recurringGroups = computed(() => {
    const groups = new Map<string, RecurringExpense[]>();

    for (const item of props.recurringExpenses) {
        const rows = groups.get(item.category_name) ?? [];
        rows.push(item);
        groups.set(item.category_name, rows);
    }

    return [...groups.entries()];
});

/** Template categories that the active rule no longer has, so sync skips them. */
const legacyCategories = computed(() =>
    recurringGroups.value.map(([categoryName]) => categoryName).filter((categoryName) => !isActiveCategory(categoryName)),
);

const activeRecurringCommitmentCents = computed(() =>
    props.recurringExpenses.reduce((sum, item) => sum + (item.is_active ? item.amount_cents : 0), 0),
);

watch(
    defaultCategory,
    (category) => {
        if (!isActiveCategory(recurringForm.category_name)) {
            recurringForm.category_name = category;
        }
    },
    { immediate: true },
);

watch(
    () => props.selectedMonth,
    (month) => {
        recurringForm.month_year = month;
    },
);

function isActiveCategory(categoryName: string): boolean {
    return activeCategories.value.includes(categoryName);
}

function groupSubtotal(items: RecurringExpense[]): number {
    return items.filter((item) => item.is_active).reduce((sum, item) => sum + item.amount_cents, 0);
}

function activateRule(ruleId: number): void {
    ruleForm.allocation_rule_id = ruleId;
    ruleForm.month_year = props.selectedMonth;
    ruleForm.post(route('allocation-rules.activate'), { preserveScroll: true });
}

function submitRecurring(): void {
    recurringForm.month_year = props.selectedMonth;
    recurringForm.amount_cents = rmToCents(recurringAmountRm.value);
    recurringForm.post(route('recurring-expenses.store'), {
        preserveScroll: true,
        onSuccess: () => {
            recurringAmountRm.value = '';
            recurringForm.reset('description', 'amount_cents');
            recurringForm.category_name = defaultCategory.value;
            recurringForm.day_of_month = 1;
        },
    });
}

function startEditRecurring(item: RecurringExpense): void {
    editingRecurringId.value = item.id;
    editRecurringForm.category_name = isActiveCategory(item.category_name) ? item.category_name : '';
    editRecurringForm.description = item.description;
    editRecurringForm.day_of_month = item.day_of_month;
    editRecurringForm.month_year = props.selectedMonth;
    editRecurringAmountRm.value = centsToRm(item.amount_cents);
}

function cancelEditRecurring(): void {
    editingRecurringId.value = null;
}

function submitEditRecurring(): void {
    if (editingRecurringId.value === null) {
        return;
    }

    editRecurringForm.month_year = props.selectedMonth;
    editRecurringForm.amount_cents = rmToCents(editRecurringAmountRm.value);
    editRecurringForm.patch(route('recurring-expenses.update', editingRecurringId.value), {
        preserveScroll: true,
        onSuccess: () => {
            editingRecurringId.value = null;
        },
    });
}

function toggleRecurring(recurringExpenseId: number): void {
    router.patch(route('recurring-expenses.toggle', recurringExpenseId), {}, { preserveScroll: true });
}

function deleteRecurring(recurringExpenseId: number): void {
    router.delete(route('recurring-expenses.destroy', recurringExpenseId), { preserveScroll: true });
}

function syncRecurring(): void {
    router.post(route('recurring-expenses.sync'), { month_year: props.selectedMonth }, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <section class="rounded-2xl border border-slate-800 bg-slate-900 p-5">
            <h2 class="text-sm font-semibold tracking-wide text-slate-300 uppercase">Allocation rules</h2>
            <p class="mt-1 text-xs text-slate-500">
                Switching a rule recalculates this month and keeps logged expenses. Categories that leave the rule are removed when empty, or kept as
                retired when they hold expenses.
            </p>
            <div class="mt-4 flex flex-wrap gap-3">
                <button
                    v-for="rule in allocationRules"
                    :key="rule.id"
                    type="button"
                    class="rounded-2xl border px-3 py-2 text-left"
                    :class="rule.is_active ? 'border-emerald-400 bg-emerald-400/10' : 'border-slate-700 bg-slate-950'"
                    :disabled="rule.is_active || ruleForm.processing"
                    @click="activateRule(rule.id)"
                >
                    <span class="block text-sm font-medium text-white">{{ rule.name }}</span>
                    <span class="mt-2 flex flex-wrap gap-1">
                        <span
                            v-for="entry in [...rule.rules_json].sort((left, right) => left.priority - right.priority)"
                            :key="`${rule.id}-${entry.category_name}`"
                            class="rounded-full bg-slate-800 px-2 py-0.5 text-[11px] text-slate-300"
                        >
                            {{ entry.category_name }} {{ entry.percentage }}%
                        </span>
                    </span>
                </button>
            </div>
        </section>

        <section class="rounded-2xl border border-slate-800 bg-slate-900 p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-sm font-semibold tracking-wide text-slate-300 uppercase">
                        Recurring Fixed Needs & Monthly Commitments
                    </h2>
                    <p class="mt-1 text-xs text-slate-500">Saved once, then logged automatically on each allocated month.</p>
                </div>
                <span class="rounded-full border border-slate-600 px-3 py-1 text-[11px] font-semibold tracking-wide text-slate-200">
                    Active commitment {{ formatRM(activeRecurringCommitmentCents) }}
                </span>
            </div>

            <p v-if="activeCategories.length === 0" class="mt-4 rounded-xl border border-amber-400/40 bg-amber-400/10 px-3 py-2 text-sm text-amber-200">
                Activate an allocation rule before adding recurring commitments.
            </p>

            <form class="mt-4 grid gap-3 lg:grid-cols-5" @submit.prevent="submitRecurring">
                <label class="text-xs tracking-wide text-slate-400 uppercase">
                    Category
                    <select
                        v-model="recurringForm.category_name"
                        required
                        :disabled="activeCategories.length === 0"
                        class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                    >
                        <option v-for="categoryName in activeCategories" :key="categoryName" :value="categoryName">
                            {{ categoryName }}
                        </option>
                    </select>
                </label>
                <label class="text-xs tracking-wide text-slate-400 uppercase">
                    Description
                    <input
                        v-model="recurringForm.description"
                        type="text"
                        maxlength="255"
                        required
                        placeholder="House Rent"
                        class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                    />
                </label>
                <label class="text-xs tracking-wide text-slate-400 uppercase">
                    Amount (RM)
                    <input
                        v-model="recurringAmountRm"
                        type="number"
                        min="0.01"
                        step="0.01"
                        required
                        class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                    />
                </label>
                <label class="text-xs tracking-wide text-slate-400 uppercase">
                    Billing day
                    <input
                        v-model.number="recurringForm.day_of_month"
                        type="number"
                        min="1"
                        max="28"
                        required
                        class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                    />
                </label>
                <button
                    type="submit"
                    class="self-end rounded-lg bg-emerald-400 px-4 py-2 text-sm font-semibold text-slate-950 disabled:opacity-60"
                    :disabled="recurringForm.processing || activeCategories.length === 0"
                >
                    Add & Auto-Apply
                </button>
            </form>
            <p v-if="recurringForm.errors.amount_cents" class="mt-2 text-sm text-rose-300">{{ recurringForm.errors.amount_cents }}</p>
            <p v-if="recurringForm.errors.description" class="mt-2 text-sm text-rose-300">{{ recurringForm.errors.description }}</p>
            <p v-if="recurringForm.errors.day_of_month" class="mt-2 text-sm text-rose-300">{{ recurringForm.errors.day_of_month }}</p>
            <p v-if="recurringForm.errors.category_name" class="mt-2 text-sm text-rose-300">{{ recurringForm.errors.category_name }}</p>

            <p
                v-if="legacyCategories.length > 0"
                class="mt-4 rounded-xl border border-amber-400/40 bg-amber-400/10 px-3 py-2 text-sm text-amber-200"
            >
                ⚠ {{ legacyCategories.join(', ') }} {{ legacyCategories.length === 1 ? 'is' : 'are' }} not in the active rule. Templates in
                {{ legacyCategories.length === 1 ? 'that category' : 'those categories' }} are not logged until you edit them into an active category.
            </p>

            <div class="mt-5 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h3 class="text-xs font-semibold tracking-wide text-slate-400 uppercase">Saved templates</h3>
                    <p v-if="currentSalary" class="mt-1 max-w-xl text-xs text-slate-500">
                        Checks if any active recurring templates are missing from this month's ledger and adds them without duplicating existing entries.
                        Templates you deleted from this month stay dismissed.
                    </p>
                </div>
                <button
                    v-if="currentSalary"
                    type="button"
                    class="rounded-lg border border-slate-600 px-3 py-2 text-xs font-semibold text-slate-100"
                    @click="syncRecurring"
                >
                    Sync Missing Recurring Bills
                </button>
            </div>

            <p v-if="recurringExpenses.length === 0" class="mt-3 text-sm text-slate-500">No recurring commitments yet.</p>
            <div v-else class="mt-3 grid gap-4">
                <div v-for="[categoryName, items] in recurringGroups" :key="categoryName">
                    <div class="flex items-center justify-between gap-3">
                        <p
                            class="text-xs font-semibold tracking-wide uppercase"
                            :class="isActiveCategory(categoryName) ? 'text-emerald-300' : 'text-amber-300'"
                        >
                            {{ categoryName }}
                            <span v-if="!isActiveCategory(categoryName)" class="ml-1 normal-case">⚠ not in active rule</span>
                        </p>
                        <p class="text-xs text-slate-400">Active subtotal {{ formatRM(groupSubtotal(items)) }}</p>
                    </div>
                    <ul class="mt-2 grid gap-2">
                        <li v-for="item in items" :key="item.id" class="rounded-xl border border-slate-800 px-3 py-2 text-sm">
                            <form v-if="editingRecurringId === item.id" class="grid gap-3 md:grid-cols-5" @submit.prevent="submitEditRecurring">
                                <select
                                    v-model="editRecurringForm.category_name"
                                    required
                                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                                >
                                    <option value="" disabled>Choose a category</option>
                                    <option v-for="categoryOption in activeCategories" :key="categoryOption" :value="categoryOption">
                                        {{ categoryOption }}
                                    </option>
                                </select>
                                <input
                                    v-model="editRecurringForm.description"
                                    type="text"
                                    maxlength="255"
                                    required
                                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                                />
                                <input
                                    v-model="editRecurringAmountRm"
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    required
                                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                                />
                                <input
                                    v-model.number="editRecurringForm.day_of_month"
                                    type="number"
                                    min="1"
                                    max="28"
                                    required
                                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"
                                />
                                <span class="flex items-center gap-2">
                                    <button
                                        type="submit"
                                        class="rounded-md bg-emerald-400 px-2 py-1 text-xs font-semibold text-slate-950"
                                        :disabled="editRecurringForm.processing"
                                    >
                                        Save
                                    </button>
                                    <button type="button" class="rounded-md border border-slate-600 px-2 py-1 text-xs text-slate-200" @click="cancelEditRecurring">
                                        Cancel
                                    </button>
                                </span>
                                <p v-if="editRecurringForm.errors.category_name" class="text-sm text-rose-300 md:col-span-5">
                                    {{ editRecurringForm.errors.category_name }}
                                </p>
                            </form>
                            <div v-else class="flex flex-wrap items-center justify-between gap-3">
                                <span>
                                    <span class="block text-white">{{ item.description }}</span>
                                    <span class="text-xs text-slate-500">
                                        {{ formatRM(item.amount_cents) }} · Day {{ item.day_of_month }} of month
                                    </span>
                                </span>
                                <span class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        class="rounded-md border border-slate-600 px-2 py-1 text-xs font-semibold text-slate-200"
                                        @click="startEditRecurring(item)"
                                    >
                                        Edit
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-md border px-2 py-1 text-xs font-semibold"
                                        :class="item.is_active ? 'border-emerald-500/40 text-emerald-200' : 'border-slate-600 text-slate-400'"
                                        @click="toggleRecurring(item.id)"
                                    >
                                        {{ item.is_active ? 'Active' : 'Paused' }}
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-md border border-rose-500/40 px-2 py-1 text-xs font-semibold text-rose-300"
                                        @click="deleteRecurring(item.id)"
                                    >
                                        Delete
                                    </button>
                                </span>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </section>
    </div>
</template>
