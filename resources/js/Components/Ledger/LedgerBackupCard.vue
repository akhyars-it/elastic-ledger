<script setup lang="ts">
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const fileInput = ref<HTMLInputElement | null>(null);

const restoreForm = useForm({
    backup: null as File | null,
});

function chooseFile(): void {
    fileInput.value?.click();
}

function restore(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    input.value = '';

    if (file === null) {
        return;
    }

    const confirmed = confirm(
        `Restore "${file.name}"?\n\nThis replaces ALL current ledger data (months, expenses, recurring templates, loans and rules) with the backup. ` +
            'A safety copy of your current data is saved on this device first.',
    );

    if (!confirmed) {
        return;
    }

    restoreForm.backup = file;
    restoreForm.post(route('backup.import'), {
        forceFormData: true,
        preserveScroll: true,
        onFinish: () => restoreForm.reset(),
    });
}
</script>

<template>
    <section class="el-card p-5 sm:p-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="max-w-xl">
                <h2 class="el-heading">Data backup &amp; transfer</h2>
                <p class="el-subtle mt-1">
                    Download the whole ledger as one JSON file to keep a backup or move it to another device. Restoring replaces everything with the
                    file's contents.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <a :href="route('backup.export')" class="el-btn-secondary h-9" download>
                    <LedgerIcon name="ledger" :size="14" />
                    Download JSON backup
                </a>
                <button type="button" class="el-btn-danger h-9" :disabled="restoreForm.processing" @click="chooseFile">
                    <LedgerIcon name="refresh" :size="14" />
                    {{ restoreForm.processing ? 'Restoring…' : 'Restore from JSON backup' }}
                </button>
                <input ref="fileInput" type="file" accept="application/json,.json" class="hidden" @change="restore" />
            </div>
        </div>
        <p v-if="restoreForm.errors.backup" class="mt-3 flex gap-2 text-sm text-rose-400">
            <LedgerIcon name="alert" :size="15" class="mt-0.5" />
            {{ restoreForm.errors.backup }}
        </p>
    </section>
</template>
