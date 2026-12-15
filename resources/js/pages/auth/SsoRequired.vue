<script setup lang="ts">
import { Form, Head, setLayoutProps, Link } from '@inertiajs/vue3';
import { KeyRound, LoaderCircle } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { logout } from '@/routes';

const props = defineProps<{
    workspace: string;
    provider: string | null;
    email: string;
    switchUrl: string;
}>();

setLayoutProps({
    title: trans('Sign in with SSO to open :workspace', {
        workspace: props.workspace,
    }),
    description: props.provider
        ? trans(
              ':workspace asks you to sign in with your company account, through :provider.',
              { workspace: props.workspace, provider: props.provider },
          )
        : trans(':workspace asks you to sign in with your company account.', {
              workspace: props.workspace,
          }),
});
</script>

<template>
    <Head :title="$t('Continue with SSO')" />

    <Form :action="switchUrl" method="post" v-slot="{ processing }">
        <button
            type="submit"
            class="au-btn au-btn-primary"
            :disabled="processing"
        >
            <LoaderCircle v-if="processing" class="size-4 animate-spin" />
            <KeyRound v-else class="size-4" :stroke-width="1.75" />
            {{ $t('Continue with SSO') }}
        </button>
    </Form>

    <p class="au-foot">
        {{ $t('You’re signed in as :email.', { email }) + ' ' }}
        <Link :href="logout()" as="button" class="au-link">{{
            $t('Sign out')
        }}</Link>
    </p>
</template>
