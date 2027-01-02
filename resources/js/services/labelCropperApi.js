function generateUuid() {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;

    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function parseJsonSafe(rawText) {
    if (!rawText) {
        return null;
    }

    try {
        return JSON.parse(rawText);
    } catch {
        return null;
    }
}

function extractErrorMessage(status, payload) {
    if (payload && typeof payload === 'object') {
        if (payload.errors && typeof payload.errors === 'object') {
            for (const messages of Object.values(payload.errors)) {
                if (Array.isArray(messages) && typeof messages[0] === 'string' && messages[0].trim() !== '') {
                    return messages[0];
                }
            }
        }

        if (typeof payload.message === 'string' && payload.message.trim() !== '') {
            return payload.message;
        }
    }

    if (status === 413) {
        return 'The file exceeds the server upload size limit.';
    }

    if (status === 419) {
        return 'Your session expired. Please refresh the page and try again.';
    }

    if (status === 429) {
        return 'Too many requests. Please wait a moment and try again.';
    }

    return `Request failed with HTTP ${status}.`;
}

function assertObject(value, label) {
    if (!value || typeof value !== 'object' || Array.isArray(value)) {
        throw new Error(`Unexpected server response for ${label}.`);
    }
}

function assertNonEmptyString(value, fieldName) {
    if (typeof value !== 'string' || value.trim() === '') {
        throw new Error(`Server response is missing required field "${fieldName}".`);
    }

    return value;
}

function assertFiniteNumber(value, fieldName) {
    if (typeof value !== 'number' || !Number.isFinite(value)) {
        throw new Error(`Server response is missing valid numeric field "${fieldName}".`);
    }

    return value;
}

function assertNullableInteger(value, fieldName) {
    if (value === null) {
        return null;
    }

    if (typeof value !== 'number' || !Number.isInteger(value) || value < 0) {
        throw new Error(`Server response returned invalid integer field "${fieldName}".`);
    }

    return value;
}

function uploadMultipartWithProgress({ url, formData, csrfToken, signal, onProgress }) {
    return new Promise((resolve, reject) => {
        if (signal && signal.aborted) {
            reject(new DOMException('Upload aborted.', 'AbortError'));
            return;
        }

        const xhr = new XMLHttpRequest();
        xhr.open('POST', url, true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-CSRF-TOKEN', csrfToken);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        const handleAbort = () => {
            xhr.abort();
        };

        if (signal) {
            signal.addEventListener('abort', handleAbort, { once: true });
        }

        const cleanup = () => {
            if (signal) {
                signal.removeEventListener('abort', handleAbort);
            }
        };

        xhr.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable && typeof onProgress === 'function') {
                onProgress(event.loaded, event.total);
            }
        });

        xhr.addEventListener('load', () => {
            cleanup();
            const payload = parseJsonSafe(xhr.responseText);

            if (xhr.status >= 200 && xhr.status < 300) {
                resolve({ status: xhr.status, payload });
                return;
            }

            reject(new Error(extractErrorMessage(xhr.status, payload)));
        });

        xhr.addEventListener('error', () => {
            cleanup();
            reject(new Error('Network error while uploading the PDF file.'));
        });

        xhr.addEventListener('abort', () => {
            cleanup();
            reject(new DOMException('Upload aborted.', 'AbortError'));
        });

        xhr.send(formData);
    });
}

export function createLabelCropperApi(config, csrfToken) {
    const { endpoints, chunkSizeBytes } = config;

    async function requestJson(url, options) {
        const response = await fetch(url, {
            ...options,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest',
                ...(options.headers || {}),
            },
        });

        const rawText = await response.text();
        const payload = parseJsonSafe(rawText);

        if (!response.ok) {
            throw new Error(extractErrorMessage(response.status, payload));
        }

        return payload;
    }

    async function createBatch(signal) {
        const payload = await requestJson(endpoints.createBatch, {
            method: 'POST',
            signal,
        });

        assertObject(payload, 'batch creation');
        return assertNonEmptyString(payload.batch_id, 'batch_id');
    }

    async function uploadFile({ batchId, file, position, signal, onProgress }) {
        const totalChunks = Math.max(1, Math.ceil(file.size / chunkSizeBytes));
        const uploadId = totalChunks > 1 ? generateUuid() : null;
        const uploadUrl = `${endpoints.uploadBase}/${encodeURIComponent(batchId)}/files`;

        let lastPayload = null;

        for (let chunkIndex = 0; chunkIndex < totalChunks; chunkIndex += 1) {
            const start = chunkIndex * chunkSizeBytes;
            const end = Math.min(file.size, start + chunkSizeBytes);
            const slice = totalChunks === 1 ? file : file.slice(start, end, 'application/pdf');
            const chunkFilename = totalChunks === 1 ? file.name : `${file.name}.part${chunkIndex}`;

            const formData = new FormData();
            formData.append('file', slice, chunkFilename);
            formData.append('original_name', file.name);
            formData.append('position', String(position));
            formData.append('chunk_index', String(chunkIndex));
            formData.append('total_chunks', String(totalChunks));
            if (uploadId !== null) {
                formData.append('upload_id', uploadId);
            }

            const { payload } = await uploadMultipartWithProgress({
                url: uploadUrl,
                formData,
                csrfToken,
                signal,
                onProgress: (loaded) => {
                    const bytesSent = Math.min(file.size, start + loaded);
                    const percent = file.size > 0 ? Math.round((bytesSent / file.size) * 100) : 100;
                    onProgress(percent);
                },
            });

            lastPayload = payload;
        }

        assertObject(lastPayload, 'file upload');

        if (lastPayload.status !== 'ready') {
            throw new Error('The server did not confirm completion of the uploaded PDF.');
        }

        const orientation = lastPayload.orientation;
        if (orientation !== 'P' && orientation !== 'L') {
            throw new Error('Server response returned invalid page orientation.');
        }

        if (typeof lastPayload.normalized !== 'boolean') {
            throw new Error('Server response returned invalid normalization flag.');
        }

        return {
            fileId: assertNonEmptyString(lastPayload.file_id, 'file_id'),
            originalName: assertNonEmptyString(lastPayload.original_name, 'original_name'),
            position: assertFiniteNumber(lastPayload.position, 'position'),
            sizeBytes: assertFiniteNumber(lastPayload.size_bytes, 'size_bytes'),
            pageCount: assertNullableInteger(lastPayload.page_count, 'page_count'),
            labelWidthPt: assertFiniteNumber(lastPayload.label_width_pt, 'label_width_pt'),
            labelHeightPt: assertFiniteNumber(lastPayload.label_height_pt, 'label_height_pt'),
            orientation,
            normalized: lastPayload.normalized,
        };
    }

    async function mergeBatch({ batchId, fileIds, signal }) {
        const mergeUrl = `${endpoints.uploadBase}/${encodeURIComponent(batchId)}/merge`;
        const payload = await requestJson(mergeUrl, {
            method: 'POST',
            signal,
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({ file_ids: fileIds }),
        });

        assertObject(payload, 'PDF merge');

        return {
            batchId: assertNonEmptyString(payload.batch_id, 'batch_id'),
            outputFilename: assertNonEmptyString(payload.output_filename, 'output_filename'),
            outputSizeBytes: assertFiniteNumber(payload.output_size_bytes, 'output_size_bytes'),
            totalLabels: assertFiniteNumber(payload.total_labels, 'total_labels'),
            pagesRemoved: assertNullableInteger(payload.pages_removed, 'pages_removed'),
            downloadUrl: assertNonEmptyString(payload.download_url, 'download_url'),
        };
    }

    async function deleteBatch(batchId) {
        const deleteUrl = `${endpoints.uploadBase}/${encodeURIComponent(batchId)}`;
        const response = await fetch(deleteUrl, {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok && response.status !== 404 && response.status !== 409) {
            const payload = parseJsonSafe(await response.text());
            throw new Error(extractErrorMessage(response.status, payload));
        }
    }

    async function fetchHistory(page = 1, signal) {
        const url = `${endpoints.history}?page=${encodeURIComponent(String(page))}`;
        const payload = await requestJson(url, {
            method: 'GET',
            signal,
        });

        assertObject(payload, 'label history');
        if (!Array.isArray(payload.data)) {
            throw new Error('Server response is missing valid history items.');
        }
        assertObject(payload.meta, 'label history pagination');

        return {
            items: payload.data,
            meta: {
                currentPage: assertFiniteNumber(payload.meta.current_page, 'current_page'),
                lastPage: assertFiniteNumber(payload.meta.last_page, 'last_page'),
                perPage: assertFiniteNumber(payload.meta.per_page, 'per_page'),
                total: assertFiniteNumber(payload.meta.total, 'total'),
            },
        };
    }

    async function deleteHistory(batchId) {
        const url = `${endpoints.historyBase}/${encodeURIComponent(batchId)}`;
        const payload = await requestJson(url, {
            method: 'DELETE',
        });

        assertObject(payload, 'history deletion');
        if (payload.deleted !== true) {
            throw new Error('The server did not confirm deletion of this history record.');
        }
    }

    async function logout() {
        const payload = await requestJson(endpoints.logout, {
            method: 'POST',
        });

        assertObject(payload, 'logout');
        return assertNonEmptyString(payload.redirect, 'redirect');
    }

    return {
        createBatch,
        uploadFile,
        mergeBatch,
        deleteBatch,
        fetchHistory,
        deleteHistory,
        logout,
    };
}
