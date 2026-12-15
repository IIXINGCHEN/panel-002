<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Form, Head, Link, router } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { Eye, EyeOff, KeyRound, LoaderCircle } from '@lucide/vue';
import { onBeforeUnmount, ref } from 'vue';
import { logout } from '@/routes';
import { store } from '@/routes/password/confirm';
import {
    index as confirmOptions,
    store as confirmStore,
} from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController';
import { toast } from '@/lib/toast';

defineOptions({
    layout: {
        title: trans('Confirm it’s you'),
        description: trans(
            'This part of your account is sensitive, so sign in again to go on.',
        ),
    },
});

const showPassword = ref(false);

const {
    verify: verifyPasskey,
    isLoading: passkeyBusy,
    error: passkeyError,
    isSupported: passkeySupported,
} = usePasskeyVerify({
    routes: {
        options: confirmOptions().url,
        submit: confirmStore().url,
    },
    onSuccess: (response) => router.visit(response.redirect ?? '/dashboard'),
});

// A workspace that requires two-factor sends people here with a toast saying
// why. Once they've confirmed and moved on, it no longer applies.
onBeforeUnmount(() => toast.dismiss('workspace-two-factor'));
</script>

<template>
    <Head :title="$t('Confirm it’s you')" />

    <p v-if="passkeyError" role="alert" class="au-alert mt-0! mb-6">
        {{ passkeyError }}
    </p>

    <Form
        v-bind="store.form()"
        reset-on-success
        novalidate
        v-slot="{ errors, processing }"
    >
        <label for="password" class="sr-only">{{ $t('Password') }}</label>
        <div class="relative">
            <input
                id="password"
                name="password"
                :type="showPassword ? 'text' : 'password'"
                class="au-field pr-11"
                :placeholder="$t('Password')"
                autocomplete="current-password"
                required
                autofocus
                :aria-invalid="!!errors.password"
                aria-describedby="password-error"
            />
            <button
                type="button"
                class="au-icon-btn"
                :aria-label="
                    showPassword ? $t('Hide password') : $t('Show password')
                "
                @click="showPassword = !showPassword"
            >
                <EyeOff v-if="showPassword" class="size-4" />
                <Eye v-else class="size-4" />
            </button>
        </div>
        <p v-if="errors.password" id="password-error" class="au-error">
            {{ errors.password }}
        </p>

        <button
            type="submit"
            class="au-btn au-btn-primary mt-3"
            :disabled="processing"
            data-test="confirm-password-button"
        >
            <LoaderCircle v-if="processing" class="size-4 animate-spin" />
            {{ $t('Confirm') }}
        </button>
    </Form>

    <template v-if="passkeySupported">
        <p class="au-or">{{ $t('or') }}</p>
        <button
            type="button"
            class="au-btn au-btn-secondary"
            :disabled="passkeyBusy"
            @click="verifyPasskey"
        >
            <LoaderCircle v-if="passkeyBusy" class="size-4 animate-spin" />
            <KeyRound v-else class="size-4" />
            {{ $t('Confirm with a passkey') }}
        </button>
    </template>

    <p class="au-foot">
        {{ $t('Not you?') + ' ' }}
        <Link :href="logout()" as="button" class="au-link">{{
            $t('Sign out')
        }}</Link>
    </p>
</template>
