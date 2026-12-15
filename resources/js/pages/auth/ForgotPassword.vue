<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Form, Head, Link } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { login } from '@/routes';
import { email } from '@/routes/password';

defineOptions({
    layout: {
        title: trans('Forgot your password?'),
        description: trans(
            'Enter your email and we’ll send you a link to reset it.',
        ),
    },
});

defineProps<{
    status?: string;
}>();
</script>

<template>
    <Head :title="$t('Forgot your password?')" />

    <p v-if="status" role="status" class="au-notice mt-0! mb-6">
        {{ status }}
    </p>

    <Form v-bind="email.form()" novalidate v-slot="{ errors, processing }">
        <label for="email" class="sr-only">{{ $t('Email address') }}</label>
        <input
            id="email"
            name="email"
            type="email"
            class="au-field"
            :placeholder="$t('email@example.com')"
            autocomplete="email"
            autocapitalize="off"
            spellcheck="false"
            autofocus
            required
            :aria-invalid="!!errors.email"
            aria-describedby="email-error"
        />
        <p v-if="errors.email" id="email-error" class="au-error">
            {{ errors.email }}
        </p>

        <button
            type="submit"
            class="au-btn au-btn-primary mt-3"
            :disabled="processing"
            data-test="email-password-reset-link-button"
        >
            <LoaderCircle v-if="processing" class="size-4 animate-spin" />
            {{ $t('Send reset link') }}
        </button>
    </Form>

    <p class="au-foot">
        {{ $t('Remembered it?') + ' ' }}
        <Link :href="login()" class="au-link">{{ $t('Sign in') }}</Link>
    </p>
</template>
