<script setup lang="ts">
import { Form, Head, setLayoutProps } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';

// The browser the ServerOS app opened to sign in was signed in already: is that the account to use?

const props = defineProps<{
    account: { name: string; email: string };
}>();

setLayoutProps({
    title: trans('Continue as :name?', { name: props.account.name }),
    description: trans('This signs the ServerOS app in as :email.', {
        email: props.account.email,
    }),
});
</script>

<template>
    <Head :title="$t('Open the app')" />

    <div class="flex flex-col gap-3">
        <Form action="/app/signed-in" method="post" v-slot="{ processing }">
            <button
                type="submit"
                class="au-btn au-btn-primary"
                :disabled="processing"
            >
                <LoaderCircle v-if="processing" class="size-4 animate-spin" />
                {{ $t('Continue') }}
            </button>
        </Form>
        <Form
            action="/app/signed-in/other"
            method="post"
            v-slot="{ processing }"
        >
            <button
                type="submit"
                class="au-btn au-btn-secondary"
                :disabled="processing"
            >
                <LoaderCircle v-if="processing" class="size-4 animate-spin" />
                {{ $t('Use another account') }}
            </button>
        </Form>
    </div>
</template>
