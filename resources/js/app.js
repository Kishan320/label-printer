import { createApp } from 'vue';
import LabelCropperApp from './components/LabelCropperApp.vue';

function readCropperConfig() {
    const configElement = document.getElementById('label-cropper-config');
    if (!configElement || !configElement.textContent) {
        throw new Error('Missing label cropper configuration script element.');
    }

    const parsed = JSON.parse(configElement.textContent);
    if (
        !parsed ||
        typeof parsed !== 'object' ||
        !parsed.user ||
        typeof parsed.user.id !== 'number' ||
        typeof parsed.user.name !== 'string' ||
        typeof parsed.user.email !== 'string' ||
        typeof parsed.historyCount !== 'number' ||
        typeof parsed.maxFileSizeBytes !== 'number' ||
        typeof parsed.chunkSizeBytes !== 'number' ||
        !parsed.endpoints ||
        typeof parsed.endpoints.createBatch !== 'string' ||
        typeof parsed.endpoints.uploadBase !== 'string' ||
        typeof parsed.endpoints.history !== 'string' ||
        typeof parsed.endpoints.historyBase !== 'string' ||
        typeof parsed.endpoints.logout !== 'string'
    ) {
        throw new Error('Invalid label cropper configuration payload.');
    }

    return parsed;
}

function readCsrfToken() {
    const metaElement = document.querySelector('meta[name="csrf-token"]');
    const token = metaElement ? metaElement.getAttribute('content') : null;
    if (!token) {
        throw new Error('Missing CSRF token meta tag.');
    }

    return token;
}

const rootElement = document.getElementById('app');
if (!rootElement) {
    throw new Error('Missing Vue mount target #app.');
}

createApp(LabelCropperApp, {
    config: readCropperConfig(),
    csrfToken: readCsrfToken(),
}).mount(rootElement);
