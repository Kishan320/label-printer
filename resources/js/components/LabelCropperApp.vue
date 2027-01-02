<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import FileUploadDropzone from './FileUploadDropzone.vue';
import FileQueueList from './FileQueueList.vue';
import LabelHistoryPanel from './LabelHistoryPanel.vue';
import { createLabelCropperApi } from '../services/labelCropperApi';
import { formatBytes } from '../utils/formatters';

const props = defineProps({
    config: {
        type: Object,
        required: true,
    },
    csrfToken: {
        type: String,
        required: true,
    },
});

const api = createLabelCropperApi(props.config, props.csrfToken);

const activeTab = ref('upload'); // upload | history
const historyCount = ref(props.config.historyCount);
const historyRefreshKey = ref(0);
const isLoggingOut = ref(false);

const items = ref([]);
const phase = ref('idle'); // idle | processing | merging | done | error
const unmergedBatchId = ref(null);
const mergeResult = ref(null);
const globalError = ref('');

let nextClientId = 1;
let runToken = 0;
let activeController = null;

const isBusy = computed(() => phase.value === 'processing' || phase.value === 'merging');

const readyItems = computed(() => items.value.filter((item) => item.status === 'ready'));
const failedItems = computed(() => items.value.filter((item) => item.status === 'error'));
const processedCount = computed(
    () => items.value.filter((item) => item.status === 'ready' || item.status === 'error').length,
);

const statusHeadline = computed(() => {
    if (phase.value === 'processing') {
        return `Processing ${Math.min(processedCount.value + 1, items.value.length)} of ${items.value.length} PDF files…`;
    }
    if (phase.value === 'merging') {
        return `Merging ${readyItems.value.length} extracted shipping ${readyItems.value.length === 1 ? 'label' : 'labels'}…`;
    }
    return '';
});

function validateClientFile(file) {
    if (!file.name.toLowerCase().endsWith('.pdf')) {
        return 'Invalid file type. Please upload a PDF (.pdf) file.';
    }

    if (file.size === 0) {
        return 'This file is empty and cannot be processed.';
    }

    if (file.size > props.config.maxFileSizeBytes) {
        return `File exceeds the maximum allowed size of ${formatBytes(props.config.maxFileSizeBytes)}.`;
    }

    return null;
}

async function cleanupUnmergedBatch() {
    if (unmergedBatchId.value === null) {
        return;
    }

    const batchToDelete = unmergedBatchId.value;
    unmergedBatchId.value = null;

    try {
        await api.deleteBatch(batchToDelete);
    } catch {
        // Abandoned temporary batches are also pruned by scheduled cleanup.
    }
}

async function handleFilesSelected(selectedFiles) {
    if (isBusy.value || selectedFiles.length === 0) {
        return;
    }

    globalError.value = '';
    mergeResult.value = null;

    const currentRunToken = ++runToken;
    if (activeController) {
        activeController.abort();
    }
    activeController = new AbortController();
    const { signal } = activeController;

    await cleanupUnmergedBatch();
    if (currentRunToken !== runToken) {
        return;
    }

    items.value = selectedFiles.map((file, index) => ({
        clientId: nextClientId++,
        order: index + 1,
        file,
        name: file.name,
        sizeBytes: file.size,
        status: 'queued',
        progress: 0,
        fileId: null,
        pageCount: null,
        labelWidthPt: null,
        labelHeightPt: null,
        orientation: null,
        normalized: false,
        errorMessage: '',
    }));

    phase.value = 'processing';

    let batchId;
    try {
        batchId = await api.createBatch(signal);
        if (currentRunToken !== runToken) {
            await api.deleteBatch(batchId);
            return;
        }
        unmergedBatchId.value = batchId;
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') {
            return;
        }
        phase.value = 'error';
        globalError.value = error instanceof Error ? error.message : 'Unable to start an upload session.';
        return;
    }

    const orderedFileIds = [];

    for (let index = 0; index < items.value.length; index += 1) {
        if (currentRunToken !== runToken) {
            return;
        }

        const item = items.value[index];
        const clientValidationError = validateClientFile(item.file);
        if (clientValidationError !== null) {
            item.status = 'error';
            item.errorMessage = clientValidationError;
            continue;
        }

        item.status = 'uploading';
        item.progress = 0;

        try {
            const uploaded = await api.uploadFile({
                batchId,
                file: item.file,
                position: index,
                signal,
                onProgress: (percent) => {
                    if (currentRunToken !== runToken) {
                        return;
                    }
                    item.progress = percent;
                    if (percent >= 100) {
                        item.status = 'validating';
                    }
                },
            });

            if (currentRunToken !== runToken) {
                return;
            }

            item.status = 'ready';
            item.progress = 100;
            item.fileId = uploaded.fileId;
            item.name = uploaded.originalName;
            item.pageCount = uploaded.pageCount;
            item.labelWidthPt = uploaded.labelWidthPt;
            item.labelHeightPt = uploaded.labelHeightPt;
            item.orientation = uploaded.orientation;
            item.normalized = uploaded.normalized;
            orderedFileIds.push(uploaded.fileId);
        } catch (error) {
            if (error instanceof DOMException && error.name === 'AbortError') {
                return;
            }
            item.status = 'error';
            item.errorMessage = error instanceof Error ? error.message : 'Failed to process this PDF file.';
        }
    }

    if (currentRunToken !== runToken) {
        return;
    }

    if (orderedFileIds.length === 0) {
        phase.value = 'error';
        globalError.value = 'No valid shipping label PDFs could be processed. Review the file errors below and try again.';
        return;
    }

    phase.value = 'merging';

    try {
        const result = await api.mergeBatch({
            batchId,
            fileIds: orderedFileIds,
            signal,
        });

        if (currentRunToken !== runToken) {
            return;
        }

        // Batch is now persisted in History; never auto-delete it on reset or new upload.
        unmergedBatchId.value = null;
        mergeResult.value = result;
        phase.value = 'done';
        historyCount.value += 1;
        historyRefreshKey.value += 1;
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') {
            return;
        }
        phase.value = 'error';
        globalError.value = error instanceof Error ? error.message : 'Failed to merge the extracted shipping label pages.';
    }
}

async function resetAll() {
    runToken += 1;
    if (activeController) {
        activeController.abort();
        activeController = null;
    }

    items.value = [];
    mergeResult.value = null;
    globalError.value = '';
    phase.value = 'idle';

    await cleanupUnmergedBatch();
}

function handleHistoryCountChanged(total) {
    historyCount.value = total;
}

async function handleLogout() {
    if (isLoggingOut.value) {
        return;
    }

    isLoggingOut.value = true;
    globalError.value = '';

    try {
        const redirectUrl = await api.logout();
        window.location.assign(redirectUrl);
    } catch (error) {
        globalError.value = error instanceof Error ? error.message : 'Failed to sign out. Please try again.';
        isLoggingOut.value = false;
    }
}

onBeforeUnmount(() => {
    runToken += 1;
    if (activeController) {
        activeController.abort();
    }
});
</script>

<template>
    <div class="mx-auto max-w-4xl px-4 py-8 sm:px-6 sm:py-10">
        <header class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex items-start gap-3.5">
                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[#17202a] text-[#fbbf24]">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M6 2h9l5 5v15a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Z" />
                        <path d="M14 2v6h6" />
                        <path d="M8 13h8" />
                        <path d="M8 17h5" />
                    </svg>
                </div>

                <div>
                    <h1 class="text-xl font-bold tracking-tight text-[#17202a] sm:text-2xl">
                        Amazon Shipping Label Cropper
                    </h1>
                    <p class="mt-0.5 text-sm text-[#5b6676]">
                        Automatically extracts page 1 (shipping label) from every uploaded PDF, removes invoices, and preserves original vector quality.
                    </p>
                </div>
            </div>

            <div class="flex items-center gap-3 self-start sm:self-center">
                <div class="text-right">
                    <p class="text-xs font-semibold text-[#17202a]">
                        {{ config.user.name }}
                    </p>
                    <p class="text-[11px] text-[#6e7989]">
                        {{ config.user.email }}
                    </p>
                </div>

                <button
                    type="button"
                    :disabled="isLoggingOut"
                    class="inline-flex shrink-0 cursor-pointer items-center justify-center rounded-lg border border-[#d5dbe3] bg-white px-3 py-2 text-xs font-medium text-[#334155] transition-colors hover:bg-[#f1f3f6] disabled:cursor-not-allowed disabled:opacity-60"
                    @click="handleLogout"
                >
                    {{ isLoggingOut ? 'Signing out…' : 'Sign out' }}
                </button>
            </div>
        </header>

        <nav class="mb-6 flex items-center justify-between border-b border-[#e2e6ec]" aria-label="Workspace navigation">
            <div class="flex items-center gap-1">
                <button
                    type="button"
                    class="cursor-pointer border-b-2 px-4 py-2.5 text-sm font-semibold transition-colors"
                    :class="activeTab === 'upload'
                        ? 'border-[#d97706] text-[#17202a]'
                        : 'border-transparent text-[#6e7989] hover:text-[#17202a]'"
                    @click="activeTab = 'upload'"
                >
                    Crop Labels
                </button>

                <button
                    type="button"
                    class="inline-flex cursor-pointer items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold transition-colors"
                    :class="activeTab === 'history'
                        ? 'border-[#d97706] text-[#17202a]'
                        : 'border-transparent text-[#6e7989] hover:text-[#17202a]'"
                    @click="activeTab = 'history'"
                >
                    <span>History</span>
                    <span class="rounded-full bg-[#e8ecf2] px-2 py-0.5 text-xs font-semibold text-[#475569] tabular-nums">
                        {{ historyCount }}
                    </span>
                </button>
            </div>

            <button
                v-if="activeTab === 'upload' && (items.length > 0 || globalError !== '')"
                type="button"
                class="mb-1.5 inline-flex shrink-0 cursor-pointer items-center justify-center rounded-lg border border-[#d5dbe3] bg-white px-3 py-1.5 text-xs font-medium text-[#334155] transition-colors hover:bg-[#f1f3f6] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#d97706]"
                @click="resetAll"
            >
                {{ isBusy ? 'Cancel & Clear' : 'Clear All' }}
            </button>
        </nav>

        <main v-show="activeTab === 'upload'" class="space-y-5">
            <FileUploadDropzone
                :disabled="isBusy"
                :max-file-size-bytes="config.maxFileSizeBytes"
                @files-selected="handleFilesSelected"
            />

            <section
                v-if="isBusy"
                class="flex items-center gap-3 rounded-xl border border-[#fde68a] bg-[#fffbeb] px-4 py-3.5 text-sm text-[#92400e]"
                role="status"
                aria-live="polite"
            >
                <svg class="h-4 w-4 shrink-0 animate-spin text-[#d97706]" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" />
                    <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v3a5 5 0 0 0-5 5H4Z" />
                </svg>
                <span class="font-medium">{{ statusHeadline }}</span>
            </section>

            <section
                v-if="globalError !== ''"
                class="rounded-xl border border-[#fecaca] bg-[#fef2f2] px-4 py-3.5 text-sm text-[#b91c1c]"
                role="alert"
            >
                <p class="font-medium">{{ globalError }}</p>
            </section>

            <section
                v-if="phase === 'done' && mergeResult !== null"
                class="rounded-xl border border-[#a7f3d0] bg-[#ecfdf5] p-5"
                role="status"
                aria-live="polite"
            >
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <span class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-[#059669] text-white">
                                <svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                    <path fill-rule="evenodd" d="M16.704 5.29a1 1 0 0 1 .006 1.414l-7.25 7.3a1 1 0 0 1-1.42-.004L3.29 9.21a1 1 0 1 1 1.42-1.408l4.045 4.075 6.535-6.58a1 1 0 0 1 1.414-.007Z" clip-rule="evenodd" />
                                </svg>
                            </span>
                            <h2 class="text-base font-semibold text-[#065f46]">
                                {{ mergeResult.totalLabels === 1 ? '1 shipping label ready' : `${mergeResult.totalLabels} shipping labels merged` }}
                            </h2>
                        </div>

                        <p class="mt-1.5 text-xs text-[#047857] sm:text-sm">
                            <span class="font-medium">{{ mergeResult.outputFilename }}</span>
                            <span aria-hidden="true"> &middot; </span>
                            <span class="tabular-nums">{{ formatBytes(mergeResult.outputSizeBytes) }}</span>
                            <template v-if="mergeResult.pagesRemoved !== null">
                                <span aria-hidden="true"> &middot; </span>
                                <span class="tabular-nums">
                                    {{ mergeResult.pagesRemoved }} invoice {{ mergeResult.pagesRemoved === 1 ? 'page' : 'pages' }} excluded
                                </span>
                            </template>
                        </p>

                        <p class="mt-1 text-xs text-[#047857]">
                            Saved to your
                            <button
                                type="button"
                                class="cursor-pointer font-semibold underline underline-offset-2"
                                @click="activeTab = 'history'"
                            >
                                History
                            </button>
                            for future downloads.
                        </p>

                        <p
                            v-if="failedItems.length > 0"
                            class="mt-1.5 text-xs font-medium text-[#b45309]"
                        >
                            {{ failedItems.length }} invalid {{ failedItems.length === 1 ? 'file was' : 'files were' }} skipped. See details below.
                        </p>
                    </div>

                    <a
                        :href="mergeResult.downloadUrl"
                        :download="mergeResult.outputFilename"
                        class="inline-flex shrink-0 items-center justify-center gap-2 rounded-lg bg-[#059669] px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-[#047857] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#059669] focus-visible:ring-offset-2"
                    >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 3v12" />
                            <path d="m7 10 5 5 5-5" />
                            <path d="M5 21h14" />
                        </svg>
                        Download PDF
                    </a>
                </div>
            </section>

            <FileQueueList
                v-if="items.length > 0"
                :items="items"
            />
        </main>

        <section v-show="activeTab === 'history'">
            <LabelHistoryPanel
                :api="api"
                :refresh-key="historyRefreshKey"
                @count-changed="handleHistoryCountChanged"
            />
        </section>
    </div>
</template>
