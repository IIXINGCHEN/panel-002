<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Form, Head, Link, router, usePage } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { Eye, EyeOff, KeyRound, LoaderCircle, ScanFace } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import type { Component } from 'vue';
import { shake } from '@/lib/shake';
import { register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import {
    login as passkeyLogin,
    loginOptions as passkeyLoginOptions,
} from '@/routes/passkey';
import OAuthButtons from '@/components/OAuthButtons.vue';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import ContinueWithSso from '@/components/ContinueWithSso.vue';
import SsoSteer from '@/components/SsoSteer.vue';

// Sign in, as serveros.com's own sign-in page works: the email first, then "Continue with email" opens
// the password under it. A passkey signs in from the button in the email field (or its own button when
// it was used last time), and Google, GitHub and SSO sit under "or".

const slotParts = import.meta.glob<Component>(
    '../../../../vendor/serveroshq/*/resources/js/slots/auth/Login/**/*.vue',
    { eager: true, import: 'default' },
);

defineOptions({
    layout: {
        title: trans('Sign in to ServerOS'),
        terms: true,
    },
    inheritAttrs: false,
});

const props = defineProps<{
    status?: string;
    error?: string;
    canResetPassword: boolean;
    oauthProviders: string[];
    googleClientId?: string | null;
    lastUsed?: 'password' | 'passkey' | 'google' | 'github' | 'sso' | null;
}>();

const emailField = useTemplateRef<HTMLInputElement>('emailField');
const passwordField = useTemplateRef<HTMLInputElement>('passwordField');
const passwordOpen = ref(false);
const showPassword = ref(false);
const local = ref<{ email?: string; password?: string }>({});

const {
    verify: verifyPasskey,
    isLoading: passkeyBusy,
    error: passkeyError,
    isSupported: passkeysWork,
} = usePasskeyVerify({
    routes: {
        options: passkeyLoginOptions().url,
        submit: passkeyLogin({ query: { remember: 1 } }).url,
    },
    onSuccess: (response) => router.visit(response.redirect ?? '/dashboard'),
});

// No "or" when there's nothing under it.
const page = usePage<{
    ssoSteer?: { workspace: string; url: string } | null;
    ssoSignIn?: boolean;
}>();

// The app can't ask for a passkey or SSO itself: OAuthButtons has the way to the browser for both.
const inApp = page.props.nativeApp === true;
const passkeySupported = computed(() => passkeysWork.value && !inApp);
const hasOtherWays = computed(
    () =>
        inApp ||
        props.oauthProviders.length > 0 ||
        (page.props.ssoSignIn !== false && !page.props.ssoSteer) ||
        (passkeySupported.value && props.lastUsed === 'passkey'),
);

function openPassword(): void {
    passwordOpen.value = true;
    void nextTick(() => passwordField.value?.focus());
}

function check(event: Event): void {
    const email = emailField.value;
    const errors: { email?: string; password?: string } = {};

    if (!email?.value.trim())
        errors.email = trans('We need your email address.');
    else if (!email.validity.valid)
        errors.email = trans('That doesn’t look like an email address.');

    local.value = errors;
    if (errors.email) {
        event.preventDefault();
        shake(email);
        email?.focus();
        return;
    }
    if (!passwordOpen.value) {
        event.preventDefault();
        openPassword();
        return;
    }
    if (!passwordField.value?.value) {
        event.preventDefault();
        local.value = { password: trans('Enter your password.') };
        shake(passwordField.value);
        passwordField.value?.focus();
    }
}

function onError(errors: Record<string, string>): void {
    openPassword();
    shake(errors.email ? emailField.value : passwordField.value);
}

function clear(field: 'email' | 'password'): void {
    if (local.value[field])
        local.value = { ...local.value, [field]: undefined };
}
</script>

<template>
    <Head :title="$t('Sign in')" />

    <p v-if="status" role="status" class="au-notice mt-0! mb-6">
        {{ status }}
    </p>
    <p v-if="error" role="alert" class="au-alert mt-0! mb-6">
        {{ error }}
    </p>
    <p v-if="passkeyError" role="alert" class="au-alert mt-0! mb-6">
        {{ passkeyError }}
    </p>
    <SsoSteer />
    <ExtensionSlot name="auth/Login/notices" :parts="slotParts" />

    <Form
        v-bind="store.form()"
        :reset-on-success="['password']"
        novalidate
        @error="onError"
        v-slot="{ errors, processing }"
    >
        <label for="email" class="sr-only">{{ $t('Email address') }}</label>
        <div class="relative">
            <input
                id="email"
                ref="emailField"
                name="email"
                type="email"
                class="au-field"
                :class="passkeySupported ? 'pr-11' : ''"
                :placeholder="$t('you@company.com')"
                autocomplete="email webauthn"
                autocapitalize="off"
                spellcheck="false"
                required
                :aria-invalid="!!(local.email || errors.email)"
                aria-describedby="email-error"
                @input="clear('email')"
            />
            <button
                v-if="passkeySupported"
                type="button"
                class="au-icon-btn"
                :aria-label="$t('Sign in with a passkey')"
                :disabled="passkeyBusy"
                @click="verifyPasskey"
            >
                <LoaderCircle v-if="passkeyBusy" class="size-4 animate-spin" />
                <ScanFace v-else class="size-[18px]" />
            </button>
        </div>
        <p v-if="local.email ?? errors.email" id="email-error" class="au-error">
            {{ local.email ?? errors.email }}
        </p>

        <!-- Opens after "Continue with email"; inert until then so Tab skips it -->
        <div
            class="grid transition-[grid-template-rows,opacity] duration-200 ease-out motion-reduce:transition-none"
            :class="
                passwordOpen
                    ? 'grid-rows-[1fr] opacity-100'
                    : 'grid-rows-[0fr] opacity-0'
            "
            :inert="!passwordOpen"
        >
            <div class="-m-1 min-h-0 overflow-hidden p-1">
                <div class="pt-3">
                    <label for="password" class="sr-only">{{
                        $t('Password')
                    }}</label>
                    <div class="relative">
                        <input
                            id="password"
                            ref="passwordField"
                            name="password"
                            :type="showPassword ? 'text' : 'password'"
                            class="au-field pr-11"
                            :placeholder="$t('Password')"
                            autocomplete="current-password"
                            :aria-invalid="
                                !!(local.password || errors.password)
                            "
                            aria-describedby="password-error"
                            @input="clear('password')"
                        />
                        <button
                            type="button"
                            class="au-icon-btn"
                            :aria-label="
                                showPassword
                                    ? $t('Hide password')
                                    : $t('Show password')
                            "
                            @click="showPassword = !showPassword"
                        >
                            <EyeOff v-if="showPassword" class="size-4" />
                            <Eye v-else class="size-4" />
                        </button>
                    </div>
                    <div class="mt-1.5 flex items-baseline gap-3">
                        <p
                            id="password-error"
                            class="flex-1 text-[12px]/5 text-(--au-danger)"
                        >
                            {{ local.password ?? errors.password }}
                        </p>
                        <Link
                            v-if="canResetPassword"
                            :href="request()"
                            class="au-quiet ml-auto shrink-0"
                        >
                            {{ $t('Forgot your password?') }}
                        </Link>
                    </div>
                    <label class="au-check mt-3 mb-1 w-fit">
                        <input
                            type="checkbox"
                            name="remember"
                            value="1"
                            checked
                        />
                        <span>{{ $t('Remember me') }}</span>
                    </label>
                </div>
            </div>
        </div>

        <button
            type="submit"
            class="au-btn au-btn-primary mt-3"
            :disabled="processing"
            data-test="login-button"
            @click="check"
        >
            <LoaderCircle v-if="processing" class="size-4 animate-spin" />
            {{ passwordOpen ? $t('Sign in') : $t('Continue with email') }}
            <span
                v-if="lastUsed === 'password' && !passwordOpen"
                class="au-pill"
                >{{ $t('Last used') }}</span
            >
        </button>
    </Form>

    <p v-if="hasOtherWays" class="au-or">{{ $t('or') }}</p>

    <div class="flex flex-col gap-3" :class="hasOtherWays ? '' : 'hidden'">
        <OAuthButtons
            :providers="oauthProviders"
            :google-client-id="googleClientId"
            :last-used="lastUsed"
            more-ways
        />
        <button
            v-if="passkeySupported && lastUsed === 'passkey'"
            type="button"
            class="au-btn au-btn-secondary"
            :disabled="passkeyBusy"
            @click="verifyPasskey"
        >
            <LoaderCircle v-if="passkeyBusy" class="size-4 animate-spin" />
            <KeyRound v-else class="size-4" />
            {{ $t('Sign in with a passkey') }}
            <span class="au-pill">{{ $t('Last used') }}</span>
        </button>
        <ContinueWithSso v-if="!inApp" :last-used="lastUsed" />
        <ExtensionSlot
            :parts="slotParts"
            name="auth/Login/sign-in-options"
            :last-used="lastUsed"
        />
    </div>

    <p class="au-foot">
        {{ $t('New to ServerOS?') + ' ' }}
        <Link :href="register()" class="au-link">{{
            $t('Create an account')
        }}</Link>
    </p>
</template>
