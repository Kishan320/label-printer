<script setup>
import { ref } from 'vue';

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

const mode = ref(props.config.initialMode);
const name = ref('');
const email = ref('');
const password = ref('');
const passwordConfirmation = ref('');
const remember = ref(false);
const isSubmitting = ref(false);
const generalError = ref('');
const fieldErrors = ref({});

function switchMode(nextMode) {
    if (mode.value === nextMode || isSubmitting.value) {
        return;
    }

    mode.value = nextMode;
    generalError.value = '';
    fieldErrors.value = {};
    password.value = '';
    passwordConfirmation.value = '';

    const nextUrl = nextMode === 'register'
        ? props.config.endpoints.registerPage
        : props.config.endpoints.loginPage;
    window.history.replaceState({}, '', nextUrl);
    document.title = `${nextMode === 'register' ? 'Create Account' : 'Sign In'} · Amazon Shipping Label Cropper`;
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

async function handleSubmit() {
    if (isSubmitting.value) {
        return;
    }

    generalError.value = '';
    fieldErrors.value = {};
    isSubmitting.value = true;

    const endpoint = mode.value === 'register'
        ? props.config.endpoints.register
        : props.config.endpoints.login;

    const body = mode.value === 'register'
        ? {
            name: name.value,
            email: email.value,
            password: password.value,
            password_confirmation: passwordConfirmation.value,
        }
        : {
            email: email.value,
            password: password.value,
            remember: remember.value,
        };

    try {
        const response = await fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': props.csrfToken,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(body),
        });

        const payload = parseJsonSafe(await response.text());

        if (!response.ok) {
            if (payload && typeof payload === 'object') {
                if (payload.errors && typeof payload.errors === 'object') {
                    fieldErrors.value = payload.errors;
                }
                generalError.value = typeof payload.message === 'string' && payload.message.trim() !== ''
                    ? payload.message
                    : `Request failed with HTTP ${response.status}.`;
            } else {
                generalError.value = response.status === 419
                    ? 'Your session expired. Please refresh the page and try again.'
                    : `Request failed with HTTP ${response.status}.`;
            }
            return;
        }

        if (!payload || typeof payload.redirect !== 'string' || payload.redirect.trim() === '') {
            generalError.value = 'Unexpected server response after authentication.';
            return;
        }

        window.location.assign(payload.redirect);
    } catch {
        generalError.value = 'Network error. Please check your connection and try again.';
    } finally {
        isSubmitting.value = false;
    }
}

function firstError(field) {
    const messages = fieldErrors.value[field];
    return Array.isArray(messages) && typeof messages[0] === 'string' ? messages[0] : '';
}
</script>

<template>
    <div class="flex min-h-screen items-center justify-center px-4 py-10 sm:px-6">
        <div class="w-full max-w-md">
            <div class="mb-7 flex flex-col items-center text-center">
                <div class="mb-3.5 flex h-12 w-12 items-center justify-center rounded-xl bg-[#17202a] text-[#fbbf24] shadow-sm">
                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M6 2h9l5 5v15a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Z" />
                        <path d="M14 2v6h6" />
                        <path d="M8 13h8" />
                        <path d="M8 17h5" />
                    </svg>
                </div>

                <h1 class="text-xl font-bold tracking-tight text-[#17202a]">
                    Amazon Shipping Label Cropper
                </h1>
                <p class="mt-1 text-sm text-[#5b6676]">
                    Sign in to extract shipping labels and access your history.
                </p>
            </div>

            <div class="overflow-hidden rounded-xl border border-[#e2e6ec] bg-white shadow-xs">
                <div class="grid grid-cols-2 border-b border-[#e8ecf2] bg-[#f9fafb]" role="tablist">
                    <button
                        type="button"
                        role="tab"
                        :aria-selected="mode === 'login'"
                        class="cursor-pointer px-4 py-3 text-sm font-semibold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[#d97706]"
                        :class="mode === 'login'
                            ? 'border-b-2 border-[#d97706] bg-white text-[#17202a]'
                            : 'text-[#6e7989] hover:text-[#17202a]'"
                        @click="switchMode('login')"
                    >
                        Sign In
                    </button>
                    <button
                        type="button"
                        role="tab"
                        :aria-selected="mode === 'register'"
                        class="cursor-pointer px-4 py-3 text-sm font-semibold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[#d97706]"
                        :class="mode === 'register'
                            ? 'border-b-2 border-[#d97706] bg-white text-[#17202a]'
                            : 'text-[#6e7989] hover:text-[#17202a]'"
                        @click="switchMode('register')"
                    >
                        Register
                    </button>
                </div>

                <form class="space-y-4 p-6" @submit.prevent="handleSubmit">
                    <div
                        v-if="generalError !== ''"
                        class="rounded-lg border border-[#fecaca] bg-[#fef2f2] px-3.5 py-2.5 text-xs font-medium text-[#b91c1c]"
                        role="alert"
                    >
                        {{ generalError }}
                    </div>

                    <div v-if="mode === 'register'">
                        <label for="auth-name" class="mb-1.5 block text-xs font-semibold text-[#334155]">
                            Full Name
                        </label>
                        <input
                            id="auth-name"
                            v-model="name"
                            type="text"
                            autocomplete="name"
                            required
                            class="w-full rounded-lg border border-[#cbd2dc] bg-white px-3.5 py-2.5 text-sm text-[#17202a] placeholder-[#94a3b8] transition-colors focus:border-[#d97706] focus:outline-none focus:ring-2 focus:ring-[#fde68a]"
                            placeholder="Enter your name"
                        />
                        <p v-if="firstError('name')" class="mt-1 text-xs text-[#b91c1c]">
                            {{ firstError('name') }}
                        </p>
                    </div>

                    <div>
                        <label for="auth-email" class="mb-1.5 block text-xs font-semibold text-[#334155]">
                            Email Address
                        </label>
                        <input
                            id="auth-email"
                            v-model="email"
                            type="email"
                            autocomplete="email"
                            required
                            class="w-full rounded-lg border border-[#cbd2dc] bg-white px-3.5 py-2.5 text-sm text-[#17202a] placeholder-[#94a3b8] transition-colors focus:border-[#d97706] focus:outline-none focus:ring-2 focus:ring-[#fde68a]"
                            placeholder="you@example.com"
                        />
                        <p v-if="firstError('email')" class="mt-1 text-xs text-[#b91c1c]">
                            {{ firstError('email') }}
                        </p>
                    </div>

                    <div>
                        <label for="auth-password" class="mb-1.5 block text-xs font-semibold text-[#334155]">
                            Password
                        </label>
                        <input
                            id="auth-password"
                            v-model="password"
                            type="password"
                            :autocomplete="mode === 'register' ? 'new-password' : 'current-password'"
                            required
                            class="w-full rounded-lg border border-[#cbd2dc] bg-white px-3.5 py-2.5 text-sm text-[#17202a] placeholder-[#94a3b8] transition-colors focus:border-[#d97706] focus:outline-none focus:ring-2 focus:ring-[#fde68a]"
                            :placeholder="mode === 'register' ? 'Minimum 8 characters' : 'Enter your password'"
                        />
                        <p v-if="firstError('password')" class="mt-1 text-xs text-[#b91c1c]">
                            {{ firstError('password') }}
                        </p>
                    </div>

                    <div v-if="mode === 'register'">
                        <label for="auth-password-confirmation" class="mb-1.5 block text-xs font-semibold text-[#334155]">
                            Confirm Password
                        </label>
                        <input
                            id="auth-password-confirmation"
                            v-model="passwordConfirmation"
                            type="password"
                            autocomplete="new-password"
                            required
                            class="w-full rounded-lg border border-[#cbd2dc] bg-white px-3.5 py-2.5 text-sm text-[#17202a] placeholder-[#94a3b8] transition-colors focus:border-[#d97706] focus:outline-none focus:ring-2 focus:ring-[#fde68a]"
                            placeholder="Re-enter your password"
                        />
                    </div>

                    <div v-if="mode === 'login'" class="flex items-center">
                        <input
                            id="auth-remember"
                            v-model="remember"
                            type="checkbox"
                            class="h-4 w-4 rounded border-[#cbd2dc] text-[#d97706] focus:ring-[#d97706]"
                        />
                        <label for="auth-remember" class="ml-2 text-xs text-[#5b6676]">
                            Remember me
                        </label>
                    </div>

                    <button
                        type="submit"
                        :disabled="isSubmitting"
                        class="inline-flex w-full cursor-pointer items-center justify-center rounded-lg bg-[#17202a] px-4 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-[#243242] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#d97706] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        <span v-if="isSubmitting">
                            {{ mode === 'register' ? 'Creating account…' : 'Signing in…' }}
                        </span>
                        <span v-else>
                            {{ mode === 'register' ? 'Create Account' : 'Sign In' }}
                        </span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</template>
