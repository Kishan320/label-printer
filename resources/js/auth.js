import { createApp } from 'vue';
import AuthApp from './components/AuthApp.vue';

function readAuthConfig() {
    const configElement = document.getElementById('auth-config');
    if (!configElement || !configElement.textContent) {
        throw new Error('Missing auth configuration script element.');
    }

    const parsed = JSON.parse(configElement.textContent);
    if (
        !parsed ||
        typeof parsed !== 'object' ||
        (parsed.initialMode !== 'login' && parsed.initialMode !== 'register') ||
        !parsed.endpoints ||
        typeof parsed.endpoints.login !== 'string' ||
        typeof parsed.endpoints.register !== 'string' ||
        typeof parsed.endpoints.loginPage !== 'string' ||
        typeof parsed.endpoints.registerPage !== 'string'
    ) {
        throw new Error('Invalid auth configuration payload.');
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

const rootElement = document.getElementById('auth-app');
if (!rootElement) {
    throw new Error('Missing Vue mount target #auth-app.');
}

createApp(AuthApp, {
    config: readAuthConfig(),
    csrfToken: readCsrfToken(),
}).mount(rootElement);
