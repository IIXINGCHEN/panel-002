<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Form, Head, Link } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

defineOptions({
    layout: {
        title: trans('Check your email'),
        description: trans(
            'We sent you a link to confirm your email address. Open it to carry on.',
        ),
    },
});

defineProps<{
    status?: string;
}>();
</script>

<template>
    <Head :title="$t('Check your email')" />

    <p
        v-if="status === 'verification-link-sent'"
        role="status"
        class="au-notice mt-0! mb-6"
    >
        {{ $t('We sent a new link. Check your inbox.') }}
    </p>

    <Form v-bind="send.form()" v-slot="{ processing }">
        <button
            type="submit"
            class="au-btn au-btn-secondary"
            :disabled="processing"
        >
            <LoaderCircle v-if="processing" class="size-4 animate-spin" />
            {{ $t('Resend the link') }}
        </button>
    </Form>

    <p class="au-foot">
        {{ $t('Not you?') + ' ' }}
        <Link :href="logout()" as="button" class="au-link">{{
            $t('Sign out')
        }}</Link>
    </p>
</template>
