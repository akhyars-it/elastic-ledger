<script setup lang="ts">
import LedgerIcon from '@/Components/Ledger/LedgerIcon.vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/**
 * Inside the NativePHP Android app the WebView neither opens a file picker for
 * <input type="file"> nor handles file downloads, so there the card offers
 * "Save to Downloads", "Copy backup JSON" and pasting JSON instead.
 */
const page = usePage();
const isNativeApp = computed(() => page.props.nativePlatform !== null && page.props.nativePlatform !== undefined);
const isAndroidApp = computed(() => page.props.nativePlatform === 'android');

type PendingRestore = { kind: 'file'; label: string; file: File } | { kind: 'json'; label: string; json: string };

const pending = ref<PendingRestore | null>(null);
const pastedJson = ref('');
const pasteOpen = ref(false);
const localError = ref<string | null>(null);
const notice = ref<string | null>(null);

const copying = ref(false);
const manualCopyJson = ref<string | null>(null);

const restoreForm = useForm({
    backup: null as File | null,
    backup_json: null as string | null,
});

const saveForm = useForm({});

const restoreError = computed(() => localError.value ?? restoreForm.errors.backup ?? restoreForm.errors.backup_json ?? null);
const exportError = computed(() => (saveForm.errors as Record<string, string | undefined>).export ?? null);

function resetMessages(): void {
    localError.value = null;
    notice.value = null;
    restoreForm.clearErrors();
    saveForm.clearErrors();
}

function fileChosen(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    input.value = '';

    if (file === null) {
        return;
    }

    resetMessages();
    pending.value = { kind: 'file', label: file.name, file };
}

function reviewPastedJson(): void {
    resetMessages();
    const json = pastedJson.value.trim();

    if (json === '') {
        localError.value = 'Paste the contents of an Elastic Ledger backup first.';
        return;
    }

    try {
        JSON.parse(json);
    } catch {
        localError.value = 'The pasted text is not valid JSON. Make sure you copied the whole backup.';
        return;
    }

    pending.value = { kind: 'json', label: 'the pasted backup', json };
}

function confirmRestore(): void {
    const restore = pending.value;

    if (restore === null) {
        return;
    }

    restoreForm.backup = restore.kind === 'file' ? restore.file : null;
    restoreForm.backup_json = restore.kind === 'json' ? restore.json : null;

    restoreForm
        .transform((data) => (restore.kind === 'file' ? { backup: data.backup } : { backup_json: data.backup_json }))
        .post(route('backup.import'), {
            // Files need multipart; pasted text goes as a plain JSON body.
            forceFormData: restore.kind === 'file',
            preserveScroll: true,
            onSuccess: () => {
                notice.value = page.props.flash.success;
                pastedJson.value = '';
                pasteOpen.value = false;
            },
            onFinish: () => {
                pending.value = null;
                restoreForm.reset();
            },
        });
}

function saveToDownloads(): void {
    resetMessages();
    saveForm.post(route('backup.save-to-device'), {
        preserveScroll: true,
        onSuccess: () => {
            notice.value = page.props.flash.success;
        },
    });
}

async function copyBackupJson(): Promise<void> {
    resetMessages();
    manualCopyJson.value = null;
    copying.value = true;

    try {
        const response = await fetch(route('backup.export'), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const json = await response.text();

        if (await writeToClipboard(json)) {
            notice.value = 'Backup JSON copied. Paste it into a note, email or "Paste JSON manually" on another device.';
        } else {
            manualCopyJson.value = json;
            notice.value = 'Copying was blocked here. Long-press the text below, choose Select all, then Copy.';
        }
    } catch {
        localError.value = 'The backup could not be prepared. Please try again.';
    } finally {
        copying.value = false;
    }
}

async function writeToClipboard(text: string): Promise<boolean> {
    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch {
        // Fall back to the legacy copy command, which older WebViews still honour.
        const scratch = document.createElement('textarea');
        scratch.value = text;
        scratch.setAttribute('readonly', '');
        scratch.style.position = 'fixed';
        scratch.style.opacity = '0';
        document.body.appendChild(scratch);
        scratch.select();

        try {
            return document.execCommand('copy');
        } catch {
            return false;
        } finally {
            scratch.remove();
        }
    }
}

function selectAll(event: Event): void {
    (event.target as HTMLTextAreaElement).select();
}
</script>

<template>
    <section class="el-card p-5 sm:p-6">
        <div class="max-w-xl">
            <h2 class="el-heading">Data backup &amp; transfer</h2>
            <p class="el-subtle mt-1">
                Save the whole ledger as one JSON backup to keep it safe or move it to another device. Restoring replaces everything with the backup's
                contents.
            </p>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-2">
            <a v-if="!isNativeApp" :href="route('backup.export')" class="el-btn-secondary h-9" download>
                <LedgerIcon name="ledger" :size="14" />
                Download JSON backup
            </a>
            <template v-else>
                <button v-if="isAndroidApp" type="button" class="el-btn-secondary h-9" :disabled="saveForm.processing" @click="saveToDownloads">
                    <LedgerIcon name="ledger" :size="14" />
                    {{ saveForm.processing ? 'Saving…' : 'Save to Downloads' }}
                </button>
                <button type="button" class="el-btn-secondary h-9" :disabled="copying" @click="copyBackupJson">
                    <LedgerIcon name="check" :size="14" />
                    {{ copying ? 'Preparing…' : 'Copy backup JSON' }}
                </button>
            </template>

            <!-- A real, visible-to-touch file input laid over the button: no hidden input + .click(), no MIME filter. -->
            <label
                v-if="!isAndroidApp"
                class="el-btn-danger relative h-9 cursor-pointer overflow-hidden focus-within:ring-2 focus-within:ring-rose-500/40"
                :class="{ 'pointer-events-none opacity-50': restoreForm.processing }"
            >
                <LedgerIcon name="refresh" :size="14" />
                {{ restoreForm.processing ? 'Restoring…' : 'Restore from JSON file' }}
                <input
                    type="file"
                    class="absolute inset-0 h-full w-full cursor-pointer opacity-0"
                    aria-label="Choose a JSON backup file to restore"
                    :disabled="restoreForm.processing"
                    @change="fileChosen"
                />
            </label>
        </div>

        <textarea
            v-if="manualCopyJson !== null"
            :value="manualCopyJson"
            readonly
            rows="6"
            class="el-input mt-3 h-auto py-2 font-mono text-[11px] leading-snug"
            aria-label="Backup JSON to copy"
            @focus="selectAll"
        />

        <details class="el-recessed mt-4 px-4 py-3" :open="isAndroidApp || pasteOpen" @toggle="pasteOpen = ($event.target as HTMLDetailsElement).open">
            <summary class="cursor-pointer select-none text-sm font-medium text-zinc-200">
                {{ isAndroidApp ? 'Restore by pasting backup JSON' : 'Paste JSON manually' }}
            </summary>
            <p class="el-subtle mt-2">
                <template v-if="isAndroidApp">Choosing files isn't available inside the Android app yet. </template>
                Open the backup file in any app, copy all of its text and paste it here.
            </p>
            <textarea
                v-model="pastedJson"
                rows="5"
                spellcheck="false"
                autocomplete="off"
                placeholder='{"schema_version": 1, …}'
                class="el-input h-auto py-2 font-mono text-[11px] leading-snug"
                aria-label="Backup JSON"
            />
            <button type="button" class="el-btn-danger mt-3 h-9" :disabled="restoreForm.processing || pending !== null" @click="reviewPastedJson">
                <LedgerIcon name="refresh" :size="14" />
                Restore pasted backup
            </button>
        </details>

        <div v-if="pending !== null" class="mt-4 rounded-xl border border-rose-500/30 bg-rose-500/[0.07] p-4" role="alertdialog" aria-live="assertive">
            <p class="flex gap-2 text-sm font-medium text-rose-300">
                <LedgerIcon name="alert" :size="15" class="mt-0.5 shrink-0" />
                <span class="min-w-0 break-words">Restore {{ pending.kind === 'file' ? `"${pending.label}"` : pending.label }}?</span>
            </p>
            <p class="mt-1.5 text-xs text-zinc-400">
                This replaces ALL current ledger data (months, expenses, recurring templates, loans and rules) with the backup. A safety copy of your
                current data is saved on this device first.
            </p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" class="el-btn-danger h-9" :disabled="restoreForm.processing" @click="confirmRestore">
                    {{ restoreForm.processing ? 'Restoring…' : 'Yes, replace my data' }}
                </button>
                <button type="button" class="el-btn-secondary h-9" :disabled="restoreForm.processing" @click="pending = null">Cancel</button>
            </div>
        </div>

        <p v-if="notice" class="mt-3 flex gap-2 text-sm text-emerald-400">
            <LedgerIcon name="check" :size="15" class="mt-0.5 shrink-0" />
            <span class="min-w-0 break-words">{{ notice }}</span>
        </p>
        <p v-if="restoreError || exportError" class="mt-3 flex gap-2 text-sm text-rose-400">
            <LedgerIcon name="alert" :size="15" class="mt-0.5 shrink-0" />
            <span class="min-w-0 break-words">{{ restoreError ?? exportError }}</span>
        </p>
    </section>
</template>
