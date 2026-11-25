<script setup lang="ts">
import { computed } from 'vue';

export type LedgerIconName =
    | 'alert'
    | 'bolt'
    | 'calendar'
    | 'check'
    | 'chevron-down'
    | 'chevron-left'
    | 'chevron-right'
    | 'ledger'
    | 'pencil'
    | 'plus'
    | 'refresh'
    | 'repeat'
    | 'trash'
    | 'undo'
    | 'x';

const props = withDefaults(
    defineProps<{
        name: LedgerIconName;
        size?: number;
    }>(),
    { size: 16 },
);

/** 24×24 stroke paths (Lucide-style), drawn with currentColor. */
const paths: Record<LedgerIconName, string[]> = {
    alert: ['M12 9v4', 'M12 17h.01', 'M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z'],
    bolt: ['M13 2 3 14h9l-1 8 10-12h-9l1-8Z'],
    calendar: ['M8 2v4', 'M16 2v4', 'M3 10h18', 'M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z'],
    check: ['M20 6 9 17l-5-5'],
    'chevron-down': ['m6 9 6 6 6-6'],
    'chevron-left': ['m15 18-6-6 6-6'],
    'chevron-right': ['m9 18 6-6-6-6'],
    ledger: ['M4 19.5V5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v14.5', 'M4 19.5A2.5 2.5 0 0 0 6.5 22H20', 'M8 7h8', 'M8 11h8', 'M8 15h5'],
    pencil: ['M17 3a2.83 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z'],
    plus: ['M12 5v14', 'M5 12h14'],
    refresh: ['M21 12a9 9 0 1 1-2.64-6.36L21 8', 'M21 3v5h-5'],
    repeat: ['m17 2 4 4-4 4', 'M3 11v-1a4 4 0 0 1 4-4h14', 'm7 22-4-4 4-4', 'M21 13v1a4 4 0 0 1-4 4H3'],
    trash: ['M3 6h18', 'M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2', 'M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6'],
    undo: ['M3 7v6h6', 'M21 17a9 9 0 0 0-15-6.7L3 13'],
    x: ['M18 6 6 18', 'M6 6l12 12'],
};

const iconPaths = computed(() => paths[props.name]);
</script>

<template>
    <svg
        :width="size"
        :height="size"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
        class="shrink-0"
    >
        <path v-for="path in iconPaths" :key="path" :d="path" />
    </svg>
</template>
