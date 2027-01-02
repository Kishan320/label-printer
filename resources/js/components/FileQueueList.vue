<script setup>
import { formatBytes, formatDimensions } from '../utils/formatters';

defineProps({
    items: {
        type: Array,
        required: true,
    },
});

const statusStyles = {
    queued: 'bg-[#f1f3f6] text-[#475569] border-[#dfe3ea]',
    uploading: 'bg-[#eff6ff] text-[#1d4ed8] border-[#bfdbfe]',
    validating: 'bg-[#fffbeb] text-[#b45309] border-[#fde68a]',
    ready: 'bg-[#ecfdf5] text-[#047857] border-[#a7f3d0]',
    error: 'bg-[#fef2f2] text-[#b91c1c] border-[#fecaca]',
};

function statusLabel(item) {
    if (item.status === 'uploading') {
        return `Uploading ${item.progress}%`;
    }
    if (item.status === 'validating') {
        return 'Validating';
    }
    if (item.status === 'ready') {
        return 'Label extracted';
    }
    if (item.status === 'error') {
        return 'Failed';
    }
    return 'Queued';
}

function pageSummary(item) {
    if (item.pageCount === null) {
        return 'Page 1 extracted';
    }

    const removed = Math.max(0, item.pageCount - 1);
    if (removed === 0) {
        return '1 page total (kept)';
    }

    const pageWord = removed === 1 ? 'page' : 'pages';
    return `Page 1 kept · ${removed} ${pageWord} removed (${item.pageCount} total)`;
}
</script>

<template>
    <section class="overflow-hidden rounded-xl border border-[#e2e6ec] bg-white">
        <div class="flex items-center justify-between border-b border-[#e8ecf2] px-4 py-3 sm:px-5">
            <h2 class="text-sm font-semibold text-[#17202a]">
                Uploaded Files ({{ items.length }})
            </h2>
            <span class="text-xs text-[#6e7989]">
                Merge order preserved
            </span>
        </div>

        <ul class="divide-y divide-[#edf0f5]">
            <li
                v-for="item in items"
                :key="item.clientId"
                class="px-4 py-3.5 sm:px-5"
            >
                <div class="flex flex-col gap-2.5 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                    <div class="flex min-w-0 flex-1 items-start gap-3">
                        <span class="mt-0.5 inline-flex h-6 w-7 shrink-0 items-center justify-center rounded-md bg-[#f1f3f6] text-xs font-semibold text-[#475569] tabular-nums">
                            #{{ item.order }}
                        </span>

                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <p class="truncate text-sm font-medium text-[#17202a]" :title="item.name">
                                    {{ item.name }}
                                </p>
                                <span
                                    v-if="item.normalized"
                                    class="inline-flex items-center rounded border border-[#fde68a] bg-[#fffbeb] px-1.5 py-0.5 text-[11px] font-medium text-[#92400e]"
                                >
                                    PDF 1.5+ normalized
                                </span>
                            </div>

                            <div class="mt-0.5 flex flex-wrap items-center gap-x-2.5 gap-y-0.5 text-xs text-[#6e7989]">
                                <span class="tabular-nums">{{ formatBytes(item.sizeBytes) }}</span>

                                <template v-if="item.status === 'ready'">
                                    <span aria-hidden="true">&middot;</span>
                                    <span class="text-[#334155]">{{ pageSummary(item) }}</span>
                                    <span aria-hidden="true">&middot;</span>
                                    <span class="tabular-nums">
                                        {{ formatDimensions(item.labelWidthPt, item.labelHeightPt) }}
                                    </span>
                                </template>
                            </div>
                        </div>
                    </div>

                    <div class="flex shrink-0 items-center gap-2 pl-10 sm:pl-0">
                        <span
                            class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium tabular-nums"
                            :class="statusStyles[item.status]"
                        >
                            <span
                                v-if="item.status === 'uploading' || item.status === 'validating'"
                                class="h-1.5 w-1.5 animate-pulse rounded-full bg-current"
                            />
                            {{ statusLabel(item) }}
                        </span>
                    </div>
                </div>

                <div
                    v-if="item.status === 'uploading' || item.status === 'validating'"
                    class="mt-2.5 pl-10"
                >
                    <div class="h-1.5 w-full overflow-hidden rounded-full bg-[#e8ecf2]">
                        <div
                            class="h-full rounded-full transition-all duration-150"
                            :class="item.status === 'validating' ? 'w-full animate-pulse bg-[#d97706]' : 'bg-[#2563eb]'"
                            :style="item.status === 'uploading' ? { width: `${item.progress}%` } : undefined"
                        />
                    </div>
                </div>

                <p
                    v-if="item.status === 'error' && item.errorMessage"
                    class="mt-2 rounded-lg border border-[#fecaca] bg-[#fef2f2] px-3 py-2 text-xs text-[#b91c1c] sm:ml-10"
                    role="alert"
                >
                    {{ item.errorMessage }}
                </p>
            </li>
        </ul>
    </section>
</template>
