<script setup lang="ts">
import LedgerBackupCard from '@/Components/Ledger/LedgerBackupCard.vue';
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import LoansSection from '@/Components/Ledger/LoansSection.vue';
import {
    categoryAccent,
    categoryNamesByPriority,
    centsToRm,
    formatRM,
    rmToCents,
    type AllocationRule,
    type AllocationRuleEntry,
    type Loan,
    type RecurringExpense,
    type SalaryIncome,
} from '@/types/ledger';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    selectedMonth: string;
    currentSalary: SalaryIncome | null;
    allocationRules: AllocationRule[];
    activeRule: AllocationRule | null;
    recurringExpenses: RecurringExpense[];
    loans: Loan[];
    unmatchedLoanWarnings: string[];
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

function sortedEntries(rule: AllocationRule): AllocationRuleEntry[] {
    return [...rule.rules_json].sort((left, right) => left.priority - right.priority);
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
        <section class="el-card p-5 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="el-heading">Allocation rules</h2>
                    <p class="el-subtle mt-1 max-w-2xl">
                        Switching a rule recalculates this month and keeps logged expenses. Categories that leave the rule are removed when empty, or kept
                        as retired when they hold expenses.
                    </p>
                </div>
            </div>
            <div class="mt-5 grid grid-cols-1 gap-3 md:grid-cols-3">
                <button
                    v-for="rule in allocationRules"
                    :key="rule.id"
                    type="button"
                    class="group rounded-xl border p-4 text-left transition disabled:cursor-default"
                    :class="
                        rule.is_active
                            ? 'border-emerald-500/30 bg-emerald-500/[0.05]'
                            : 'border-white/[0.08] bg-obsidian-recessed hover:border-white/[0.16] hover:bg-white/[0.02]'
                    "
                    :disabled="rule.is_active || ruleForm.processing"
                    @click="activateRule(rule.id)"
                >
                    <span class="flex items-center justify-between gap-2">
                        <span class="font-display text-sm font-semibold tracking-tight text-zinc-100">{{ rule.name }}</span>
                        <span v-if="rule.is_active" class="el-pill-positive">
                            <LedgerIcon name="check" :size="11" />
                            Active
                        </span>
                        <span v-else class="text-xs font-medium text-zinc-600 transition group-hover:text-zinc-300">Activate</span>
                    </span>
                    <span class="mt-3 flex h-1.5 gap-0.5 overflow-hidden rounded-full">
                        <span
                            v-for="(entry, index) in sortedEntries(rule)"
                            :key="`${rule.id}-${entry.category_name}`"
                            class="h-full basis-0"
                            :class="categoryAccent(index).bar"
                            :style="{ flexGrow: entry.percentage }"
                        />
                    </span>
                    <span class="mt-3 flex flex-wrap gap-x-3 gap-y-1">
                        <span
                            v-for="(entry, index) in sortedEntries(rule)"
                            :key="`${rule.id}-${entry.category_name}-label`"
                            class="flex items-center gap-1.5 text-xs text-zinc-400 tabular-nums"
                        >
                            <span class="h-1.5 w-1.5 rounded-full" :class="categoryAccent(index).dot" />
                            {{ entry.category_name }} <span class="text-zinc-500">{{ entry.percentage }}%</span>
                        </span>
                    </span>
                </button>
            </div>
        </section>

        <section class="el-card">
            <div class="flex flex-wrap items-start justify-between gap-3 p-5 sm:p-6">
                <div>
                    <h2 class="el-heading">Monthly commitments</h2>
                    <p class="el-subtle mt-1">Saved once, then logged automatically on each allocated month.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="el-pill-neutral h-7 px-3 text-xs">Active commitment {{ formatRM(activeRecurringCommitmentCents) }}</span>
                    <button v-if="currentSalary" type="button" class="el-btn-secondary h-9" @click="syncRecurring">
                        <LedgerIcon name="refresh" :size="14" />
                        Sync missing bills
                    </button>
                </div>
            </div>

            <div class="border-y border-white/[0.06] bg-obsidian-recessed/60 px-5 py-5 sm:px-6">
                <p
                    v-if="activeCategories.length === 0"
                    class="mb-4 flex gap-2 rounded-xl border border-amber-500/20 bg-amber-500/[0.06] px-3 py-2 text-sm text-amber-300"
                >
                    <LedgerIcon name="alert" :size="15" class="mt-0.5" />
                    Activate an allocation rule before adding recurring commitments.
                </p>

                <form class="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1.6fr_1fr_0.7fr_auto]" @submit.prevent="submitRecurring">
                    <label class="el-label">
                        Category
                        <select v-model="recurringForm.category_name" required :disabled="activeCategories.length === 0" class="el-input">
                            <option v-for="categoryName in activeCategories" :key="categoryName" :value="categoryName">
                                {{ categoryName }}
                            </option>
                        </select>
                    </label>
                    <label class="el-label">
                        Description
                        <input v-model="recurringForm.description" type="text" maxlength="255" required placeholder="House rent" class="el-input" />
                    </label>
                    <label class="el-label">
                        Amount
                        <span class="relative block">
                            <span class="pointer-events-none absolute inset-y-0 left-3 top-1.5 flex items-center text-sm text-zinc-500">RM</span>
                            <input v-model="recurringAmountRm" type="number" min="0.01" step="0.01" required placeholder="0.00" class="el-input pl-11" />
                        </span>
                    </label>
                    <label class="el-label">
                        Billing day
                        <input v-model.number="recurringForm.day_of_month" type="number" min="1" max="28" required class="el-input" />
                    </label>
                    <button type="submit" class="el-btn-primary" :disabled="recurringForm.processing || activeCategories.length === 0">
                        <LedgerIcon name="plus" :size="15" />
                        Add &amp; auto-apply
                    </button>
                </form>
                <div class="mt-2 grid gap-1 text-sm text-rose-400">
                    <p v-if="recurringForm.errors.amount_cents">{{ recurringForm.errors.amount_cents }}</p>
                    <p v-if="recurringForm.errors.description">{{ recurringForm.errors.description }}</p>
                    <p v-if="recurringForm.errors.day_of_month">{{ recurringForm.errors.day_of_month }}</p>
                    <p v-if="recurringForm.errors.category_name">{{ recurringForm.errors.category_name }}</p>
                </div>
            </div>

            <div class="p-5 sm:p-6">
                <p
                    v-if="legacyCategories.length > 0"
                    class="mb-5 flex gap-2 rounded-xl border border-amber-500/20 bg-amber-500/[0.06] px-3 py-2 text-sm text-amber-300"
                >
                    <LedgerIcon name="alert" :size="15" class="mt-0.5" />
                    <span>
                        {{ legacyCategories.join(', ') }} {{ legacyCategories.length === 1 ? 'is' : 'are' }} not in the active rule. Templates in
                        {{ legacyCategories.length === 1 ? 'that category' : 'those categories' }} are not logged until you edit them into an active
                        category.
                    </span>
                </p>

                <p v-if="currentSalary" class="el-subtle mb-4">
                    Sync adds active templates missing from this month without duplicating entries. Templates you deleted from this month stay dismissed.
                </p>

                <p v-if="recurringExpenses.length === 0" class="py-6 text-center text-sm text-zinc-500">No recurring commitments yet.</p>
                <div v-else class="grid gap-6">
                    <div v-for="[categoryName, items] in recurringGroups" :key="categoryName">
                        <div class="flex items-center justify-between gap-3 pb-2">
                            <p class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider">
                                <span
                                    class="h-1.5 w-1.5 rounded-full"
                                    :class="categoryAccent(isActiveCategory(categoryName) ? activeCategories.indexOf(categoryName) : -1).dot"
                                />
                                <span :class="isActiveCategory(categoryName) ? 'text-zinc-300' : 'text-amber-300'">{{ categoryName }}</span>
                                <span v-if="!isActiveCategory(categoryName)" class="el-pill-warning normal-case tracking-normal">Not in active rule</span>
                            </p>
                            <p class="text-xs text-zinc-500 tabular-nums">
                                Active subtotal <span class="font-semibold text-zinc-200">{{ formatRM(groupSubtotal(items)) }}</span>
                            </p>
                        </div>
                        <ul class="divide-y divide-white/[0.05] rounded-xl border border-white/[0.07]">
                            <li v-for="item in items" :key="item.id" class="px-4 py-3">
                                <form
                                    v-if="editingRecurringId === item.id"
                                    class="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1.6fr_1fr_0.7fr_auto]"
                                    @submit.prevent="submitEditRecurring"
                                >
                                    <label class="el-label">
                                        Category
                                        <select v-model="editRecurringForm.category_name" required class="el-input">
                                            <option value="" disabled>Choose a category</option>
                                            <option v-for="categoryOption in activeCategories" :key="categoryOption" :value="categoryOption">
                                                {{ categoryOption }}
                                            </option>
                                        </select>
                                    </label>
                                    <label class="el-label">
                                        Description
                                        <input v-model="editRecurringForm.description" type="text" maxlength="255" required class="el-input" />
                                    </label>
                                    <label class="el-label">
                                        Amount (RM)
                                        <input v-model="editRecurringAmountRm" type="number" min="0.01" step="0.01" required class="el-input" />
                                    </label>
                                    <label class="el-label">
                                        Billing day
                                        <input v-model.number="editRecurringForm.day_of_month" type="number" min="1" max="28" required class="el-input" />
                                    </label>
                                    <span class="flex items-center gap-2">
                                        <button type="submit" class="el-btn-primary" :disabled="editRecurringForm.processing">Save</button>
                                        <button type="button" class="el-btn-secondary" @click="cancelEditRecurring">Cancel</button>
                                    </span>
                                    <p v-if="editRecurringForm.errors.category_name" class="text-sm text-rose-400 sm:col-span-2 lg:col-span-5">
                                        {{ editRecurringForm.errors.category_name }}
                                    </p>
                                </form>
                                <div v-else class="flex flex-wrap items-center justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-medium" :class="item.is_active ? 'text-zinc-100' : 'text-zinc-500'">
                                            {{ item.description }}
                                        </p>
                                        <p class="mt-0.5 text-xs text-zinc-500 tabular-nums">Billed on day {{ item.day_of_month }}</p>
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <span class="text-sm font-semibold tabular-nums" :class="item.is_active ? 'text-zinc-100' : 'text-zinc-500'">
                                            {{ formatRM(item.amount_cents) }}
                                        </span>
                                        <button
                                            type="button"
                                            :class="item.is_active ? 'el-pill-positive hover:bg-emerald-500/20' : 'el-pill-neutral text-zinc-500 hover:text-zinc-300'"
                                            :title="item.is_active ? 'Pause this commitment' : 'Resume this commitment'"
                                            @click="toggleRecurring(item.id)"
                                        >
                                            {{ item.is_active ? 'Active' : 'Paused' }}
                                        </button>
                                        <button type="button" class="el-btn-ghost" @click="startEditRecurring(item)">
                                            <LedgerIcon name="pencil" :size="13" />
                                            Edit
                                        </button>
                                        <button
                                            type="button"
                                            class="el-btn-ghost-danger w-8 px-0"
                                            :aria-label="`Delete ${item.description}`"
                                            title="Delete commitment"
                                            @click="deleteRecurring(item.id)"
                                        >
                                            <LedgerIcon name="trash" :size="14" />
                                        </button>
                                    </div>
                                </div>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </section>

        <LoansSection
            :loans="loans"
            :active-categories="activeCategories"
            :selected-month="selectedMonth"
            :current-salary="currentSalary"
            :unmatched-loan-warnings="unmatchedLoanWarnings"
        />

        <LedgerBackupCard />
    </div>
</template>
