<script setup>
import { ref } from 'vue';
import { formatBytes } from '../utils/formatters';

const props = defineProps({
    disabled: {
        type: Boolean,
        required: true,
    },
    maxFileSizeBytes: {
        type: Number,
        required: true,
    },
});

const emit = defineEmits(['files-selected']);

const fileInputRef = ref(null);
const isDragActive = ref(false);
let dragDepth = 0;

function openFilePicker() {
    if (props.disabled) {
        return;
    }

    if (fileInputRef.value) {
        fileInputRef.value.click();
    }
}

function handleInputChange(event) {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.files || input.files.length === 0) {
        return;
    }

    const selectedFiles = Array.from(input.files);
    input.value = '';
    emit('files-selected', selectedFiles);
}

function handleDragEnter(event) {
    event.preventDefault();
    if (props.disabled) {
        return;
    }

    dragDepth += 1;
    isDragActive.value = true;
}

function handleDragOver(event) {
    event.preventDefault();
    if (props.disabled) {
        return;
    }

    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'copy';
    }
}

function handleDragLeave(event) {
    event.preventDefault();
    dragDepth = Math.max(0, dragDepth - 1);
    if (dragDepth === 0) {
        isDragActive.value = false;
    }
}

function handleDrop(event) {
    event.preventDefault();
    dragDepth = 0;
    isDragActive.value = false;

    if (props.disabled || !event.dataTransfer || !event.dataTransfer.files) {
        return;
    }

    const droppedFiles = Array.from(event.dataTransfer.files);
    if (droppedFiles.length > 0) {
        emit('files-selected', droppedFiles);
    }
}
</script>

<template>
    <div
        role="button"
        tabindex="0"
        :aria-disabled="disabled"
        class="group relative flex flex-col items-center justify-center rounded-xl border-2 border-dashed px-6 py-10 text-center transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[#d97706] focus-visible:ring-offset-2 sm:py-12"
        :class="[
            disabled
                ? 'cursor-not-allowed border-[#d8dde6] bg-[#f1f3f6] opacity-70'
                : isDragActive
                    ? 'cursor-copy border-[#d97706] bg-[#fffbeb]'
                    : 'cursor-pointer border-[#cbd2dc] bg-white hover:border-[#d97706] hover:bg-[#fffdf8]',
        ]"
        @click="openFilePicker"
        @keydown.enter.prevent="openFilePicker"
        @keydown.space.prevent="openFilePicker"
        @dragenter="handleDragEnter"
        @dragover="handleDragOver"
        @dragleave="handleDragLeave"
        @drop="handleDrop"
    >
        <input
            ref="fileInputRef"
            type="file"
            multiple
            accept="application/pdf,.pdf"
            class="sr-only"
            :disabled="disabled"
            @change="handleInputChange"
        />

        <div
            class="mb-4 flex h-12 w-12 items-center justify-center rounded-xl border transition-colors"
            :class="[
                isDragActive
                    ? 'border-[#f59e0b] bg-[#fef3c7] text-[#b45309]'
                    : 'border-[#e2e6ec] bg-[#f6f7f9] text-[#475569] group-hover:border-[#fcd34d] group-hover:bg-[#fef3c7] group-hover:text-[#b45309]',
            ]"
        >
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 16V4" />
                <path d="m7 9 5-5 5 5" />
                <path d="M20 16v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2" />
            </svg>
        </div>

        <p class="text-base font-semibold text-[#17202a]">
            {{ isDragActive ? 'Drop PDF files to extract labels' : 'Drop Amazon shipping label PDFs here' }}
        </p>
        <p class="mt-1.5 text-sm text-[#5b6676]">
            or
            <span class="font-medium text-[#b45309] underline decoration-[#fcd34d] underline-offset-2">
                browse from your computer
            </span>
        </p>
        <p class="mt-4 text-xs text-[#6e7989]">
            Single or multiple PDF files &middot; No limit on number of labels &middot; Max {{ formatBytes(maxFileSizeBytes) }} each
        </p>
    </div>
</template>
