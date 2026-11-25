<script setup lang="ts">
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import { formatMonthLabel, shiftMonth } from '@/types/ledger';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps<{
    selectedMonth: string;
    allocatedMonths: string[];
}>();

const emit = defineEmits<{
    select: [month: string];
}>();

const open = ref(false);
const root = ref<HTMLElement | null>(null);

/** Allocated months, newest first, always including the month on screen. */
const monthOptions = computed(() => [...new Set([...props.allocatedMonths, props.selectedMonth])].sort().reverse());

function choose(month: string): void {
    open.value = false;

    if (month !== '' && month !== props.selectedMonth) {
        emit('select', month);
    }
}

function closeOnOutsideClick(event: MouseEvent): void {
    if (open.value && root.value && !root.value.contains(event.target as Node)) {
        open.value = false;
    }
}

function closeOnEscape(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        open.value = false;
    }
}

onMounted(() => {
    document.addEventListener('mousedown', closeOnOutsideClick);
    document.addEventListener('keydown', closeOnEscape);
});

onBeforeUnmount(() => {
    document.removeEventListener('mousedown', closeOnOutsideClick);
    document.removeEventListener('keydown', closeOnEscape);
});
</script>

<template>
    <div ref="root" class="relative flex h-10 items-center rounded-xl border border-white/[0.08] bg-obsidian-surface p-1">
        <button
            type="button"
            class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-zinc-400 transition hover:bg-white/[0.06] hover:text-zinc-100"
            aria-label="Previous month"
            @click="choose(shiftMonth(selectedMonth, -1))"
        >
            <LedgerIcon name="chevron-left" />
        </button>
        <button
            type="button"
            class="inline-flex h-8 min-w-[9.5rem] items-center justify-center gap-1.5 rounded-lg px-2 text-sm font-medium text-zinc-100 tabular-nums transition hover:bg-white/[0.06]"
            :aria-expanded="open"
            aria-haspopup="listbox"
            @click="open = !open"
        >
            {{ formatMonthLabel(selectedMonth) }}
            <LedgerIcon name="chevron-down" :size="14" class="text-zinc-500" />
        </button>
        <button
            type="button"
            class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-zinc-400 transition hover:bg-white/[0.06] hover:text-zinc-100"
            aria-label="Next month"
            @click="choose(shiftMonth(selectedMonth, 1))"
        >
            <LedgerIcon name="chevron-right" />
        </button>

        <div
            v-if="open"
            class="absolute right-0 top-12 z-40 w-64 rounded-xl border border-white/[0.09] bg-obsidian-surface p-2 shadow-2xl shadow-black/60"
            role="listbox"
        >
            <p class="px-2 pb-1.5 pt-1 text-[11px] font-medium uppercase tracking-wider text-zinc-500">Ledgers</p>
            <ul class="grid max-h-64 gap-0.5 overflow-y-auto">
                <li v-for="month in monthOptions" :key="month">
                    <button
                        type="button"
                        class="flex h-9 w-full items-center justify-between gap-2 rounded-lg px-2 text-sm tabular-nums transition hover:bg-white/[0.06]"
                        :class="month === selectedMonth ? 'text-zinc-50' : 'text-zinc-300'"
                        role="option"
                        :aria-selected="month === selectedMonth"
                        @click="choose(month)"
                    >
                        <span class="flex items-center gap-2">
                            {{ formatMonthLabel(month) }}
                            <span v-if="!allocatedMonths.includes(month)" class="text-[11px] text-zinc-500">Unallocated</span>
                        </span>
                        <LedgerIcon v-if="month === selectedMonth" name="check" :size="14" class="text-emerald-400" />
                    </button>
                </li>
            </ul>
            <label class="mt-2 block border-t border-white/[0.06] px-2 pt-2.5">
                <span class="text-[11px] font-medium uppercase tracking-wider text-zinc-500">Go to month</span>
                <input :value="selectedMonth" type="month" class="el-input [color-scheme:dark]" @change="choose(($event.target as HTMLInputElement).value)" />
            </label>
        </div>
    </div>
</template>
