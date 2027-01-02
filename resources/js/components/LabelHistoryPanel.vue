<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import { formatBytes, formatDateTime, formatDimensions } from '../utils/formatters';

const props = defineProps({
    api: {
        type: Object,
        required: true,
    },
    refreshKey: {
        type: Number,
        required: true,
    },
});

const emit = defineEmits(['count-changed']);

const items = ref([]);
const meta = ref({
    currentPage: 1,
    lastPage: 1,
    perPage: 15,
    total: 0,
});
const isLoading = ref(false);
const errorMessage = ref('');
const expandedIds = ref(new Set());
const confirmDeleteId = ref(null);
const deletingId = ref(null);

let activeController = null;

function isExpanded(batchId) {
    return expandedIds.value.has(batchId);
}

function toggleExpanded(batchId) {
    const next = new Set(expandedIds.value);
    if (next.has(batchId)) {
        next.delete(batchId);
    } else {
        next.add(batchId);
    }
    expandedIds.value = next;
}

function filePageSummary(file) {
    if (file.page_count === null) {
        return 'Page 1 extracted';
    }

    const removed = Math.max(0, file.page_count - 1);
    if (removed === 0) {
        return '1 page (kept)';
    }

    const word = removed === 1 ? 'page' : 'pages';
    return `Page 1 kept · ${removed} ${word} removed (${file.page_count} total)`;
}

async function loadPage(page = 1) {
    if (activeController) {
        activeController.abort();
    }
    activeController = new AbortController();
    const { signal } = activeController;

    isLoading.value = true;
    errorMessage.value = '';

    try {
        const result = await props.api.fetchHistory(page, signal);
        items.value = result.items;
        meta.value = result.meta;
        emit('count-changed', result.meta.total);
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') {
            return;
        }
        errorMessage.value = error instanceof Error ? error.message : 'Unable to load label history.';
    } finally {
        if (!signal.aborted) {
            isLoading.value = false;
        }
    }
}

async function confirmDelete(batchId) {
    if (deletingId.value !== null) {
        return;
    }

    deletingId.value = batchId;
    errorMessage.value = '';

    try {
        await props.api.deleteHistory(batchId);
        confirmDeleteId.value = null;

        const targetPage = items.value.length === 1 && meta.value.currentPage > 1
            ? meta.value.currentPage - 1
            : meta.value.currentPage;
        await loadPage(targetPage);
    } catch (error) {
        errorMessage.value = error instanceof Error ? error.message : 'Failed to delete history entry.';
    } finally {
        deletingId.value = null;
    }
}

watch(
    () => props.refreshKey,
    () => {
        loadPage(1);
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    if (activeController) {
        activeController.abort();
    }
});
</script>

<template>
    <section class="space-y-4">
        <div
            v-if="errorMessage !== ''"
            class="rounded-xl border border-[#fecaca] bg-[#fef2f2] px-4 py-3 text-sm text-[#b91c1c]"
            role="alert"
        >
            {{ errorMessage }}
        </div>

        <div class="overflow-hidden rounded-xl border border-[#e2e6ec] bg-white">
            <div class="flex items-center justify-between border-b border-[#e8ecf2] px-4 py-3.5 sm:px-5">
                <div>
                    <h2 class="text-sm font-semibold text-[#17202a]">
                        Label History ({{ meta.total }})
                    </h2>
                    <p class="mt-0.5 text-xs text-[#6e7989]">
                        Previously extracted and merged shipping label PDFs saved to your account.
                    </p>
                </div>

                <button
                    type="button"
                    :disabled="isLoading"
                    class="inline-flex shrink-0 cursor-pointer items-center justify-center rounded-lg border border-[#d5dbe3] bg-white px-3 py-1.5 text-xs font-medium text-[#334155] transition-colors hover:bg-[#f1f3f6] disabled:cursor-not-allowed disabled:opacity-60"
                    @click="loadPage(meta.currentPage)"
                >
                    Refresh
                </button>
            </div>

            <div
                v-if="isLoading && items.length === 0"
                class="px-5 py-12 text-center text-sm text-[#6e7989]"
            >
                Loading history…
            </div>

            <div
                v-else-if="items.length === 0"
                class="px-5 py-12 text-center"
            >
                <p class="text-sm font-medium text-[#334155]">
                    No label history yet
                </p>
                <p class="mt-1 text-xs text-[#6e7989]">
                    Upload one or more Amazon PDFs in the Crop Labels tab to see them listed here.
                </p>
            </div>

            <ul v-else class="divide-y divide-[#edf0f5]">
                <li
                    v-for="batch in items"
                    :key="batch.batch_id"
                    class="px-4 py-4 sm:px-5"
                >
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-semibold text-[#17202a]" :title="batch.output_filename">
                                {{ batch.output_filename }}
                            </p>

                            <div class="mt-1 flex flex-wrap items-center gap-x-2.5 gap-y-1 text-xs text-[#6e7989]">
                                <span>{{ formatDateTime(batch.created_at) }}</span>
                                <span aria-hidden="true">&middot;</span>
                                <span class="font-medium text-[#047857] tabular-nums">
                                    {{ batch.total_labels === 1 ? '1 label' : `${batch.total_labels} labels` }}
                                </span>
                                <template v-if="batch.pages_removed !== null">
                                    <span aria-hidden="true">&middot;</span>
                                    <span class="tabular-nums">
                                        {{ batch.pages_removed }} invoice {{ batch.pages_removed === 1 ? 'page' : 'pages' }} removed
                                    </span>
                                </template>
                                <span aria-hidden="true">&middot;</span>
                                <span class="tabular-nums">{{ formatBytes(batch.output_size_bytes) }}</span>
                            </div>

                            <button
                                v-if="Array.isArray(batch.files) && batch.files.length > 0"
                                type="button"
                                class="mt-2 inline-flex cursor-pointer items-center gap-1 text-xs font-medium text-[#b45309] hover:text-[#92400e]"
                                @click="toggleExpanded(batch.batch_id)"
                            >
                                {{ isExpanded(batch.batch_id) ? 'Hide source files' : `View source files (${batch.files.length})` }}
                            </button>
                        </div>

                        <div class="flex shrink-0 flex-wrap items-center gap-2">
                            <a
                                :href="batch.download_url"
                                :download="batch.output_filename"
                                class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-[#059669] px-3.5 py-2 text-xs font-semibold text-white transition-colors hover:bg-[#047857] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#059669] focus-visible:ring-offset-1"
                            >
                                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M12 3v12" />
                                    <path d="m7 10 5 5 5-5" />
                                    <path d="M5 21h14" />
                                </svg>
                                Download
                            </a>

                            <template v-if="confirmDeleteId === batch.batch_id">
                                <button
                                    type="button"
                                    :disabled="deletingId === batch.batch_id"
                                    class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-[#dc2626] px-3 py-2 text-xs font-semibold text-white transition-colors hover:bg-[#b91c1c] disabled:cursor-not-allowed disabled:opacity-60"
                                    @click="confirmDelete(batch.batch_id)"
                                >
                                    {{ deletingId === batch.batch_id ? 'Deleting…' : 'Confirm' }}
                                </button>
                                <button
                                    type="button"
                                    :disabled="deletingId === batch.batch_id"
                                    class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-[#d5dbe3] bg-white px-3 py-2 text-xs font-medium text-[#334155] transition-colors hover:bg-[#f1f3f6] disabled:cursor-not-allowed disabled:opacity-60"
                                    @click="confirmDeleteId = null"
                                >
                                    Cancel
                                </button>
                            </template>

                            <button
                                v-else
                                type="button"
                                class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-[#fecaca] bg-white px-3 py-2 text-xs font-medium text-[#b91c1c] transition-colors hover:bg-[#fef2f2]"
                                @click="confirmDeleteId = batch.batch_id"
                            >
                                Delete
                            </button>
                        </div>
                    </div>

                    <ul
                        v-if="isExpanded(batch.batch_id)"
                        class="mt-3 space-y-1.5 rounded-lg border border-[#e8ecf2] bg-[#f9fafb] p-3"
                    >
                        <li
                            v-for="file in batch.files"
                            :key="file.id"
                            class="flex flex-col gap-0.5 text-xs sm:flex-row sm:items-center sm:justify-between sm:gap-3"
                        >
                            <div class="flex min-w-0 items-center gap-2">
                                <span class="font-semibold text-[#64748b] tabular-nums">#{{ file.position + 1 }}</span>
                                <span class="truncate font-medium text-[#17202a]" :title="file.original_name">
                                    {{ file.original_name }}
                                </span>
                                <span
                                    v-if="file.normalized"
                                    class="inline-flex shrink-0 items-center rounded border border-[#fde68a] bg-[#fffbeb] px-1.5 py-0.5 text-[10px] font-medium text-[#92400e]"
                                >
                                    Normalized
                                </span>
                            </div>

                            <div class="shrink-0 pl-6 text-[#6e7989] sm:pl-0 tabular-nums">
                                {{ filePageSummary(file) }} &middot; {{ formatDimensions(file.label_width_pt, file.label_height_pt) }}
                            </div>
                        </li>
                    </ul>
                </li>
            </ul>

            <div
                v-if="meta.lastPage > 1"
                class="flex items-center justify-between border-t border-[#e8ecf2] bg-[#f9fafb] px-4 py-3 sm:px-5"
            >
                <button
                    type="button"
                    :disabled="isLoading || meta.currentPage <= 1"
                    class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-[#d5dbe3] bg-white px-3 py-1.5 text-xs font-medium text-[#334155] transition-colors hover:bg-[#f1f3f6] disabled:cursor-not-allowed disabled:opacity-50"
                    @click="loadPage(meta.currentPage - 1)"
                >
                    Previous
                </button>
                <span class="text-xs text-[#5b6676] tabular-nums">
                    Page {{ meta.currentPage }} of {{ meta.lastPage }}
                </span>
                <button
                    type="button"
                    :disabled="isLoading || meta.currentPage >= meta.lastPage"
                    class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-[#d5dbe3] bg-white px-3 py-1.5 text-xs font-medium text-[#334155] transition-colors hover:bg-[#f1f3f6] disabled:cursor-not-allowed disabled:opacity-50"
                    @click="loadPage(meta.currentPage + 1)"
                >
                    Next
                </button>
            </div>
        </div>
    </section>
</template>
