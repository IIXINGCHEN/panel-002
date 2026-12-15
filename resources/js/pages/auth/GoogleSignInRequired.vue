<script setup lang="ts">
import { Form, Head, setLayoutProps, Link } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import ProviderLogo from '@/components/ProviderLogo.vue';
import { logout } from '@/routes';

const props = defineProps<{
    workspace: string;
    domains: string[];
    email: string;
    switchUrl: string;
}>();

const domainList = props.domains.join(', ');

setLayoutProps({
    title: trans('Sign in with Google to open :workspace', {
        workspace: props.workspace,
    }),
    description:
        props.domains.length === 1
            ? trans(
                  ':workspace asks you to sign in with Google using your :domain account.',
                  { workspace: props.workspace, domain: domainList },
              )
            : trans(
                  ':workspace asks you to sign in with Google using an account on :domains.',
                  { workspace: props.workspace, domains: domainList },
              ),
});
</script>

<template>
    <Head :title="$t('Sign in with Google')" />

    <Form :action="switchUrl" method="post" v-slot="{ processing }">
        <button
            type="submit"
            class="au-btn au-btn-primary"
            :disabled="processing"
        >
            <LoaderCircle v-if="processing" class="size-4 animate-spin" />
            <ProviderLogo v-else provider="google" class="size-4" />
            {{ $t('Sign in with Google') }}
        </button>
    </Form>

    <p class="au-foot">
        {{ $t('You’re signed in as :email.', { email }) + ' ' }}
        <Link :href="logout()" as="button" class="au-link">{{
            $t('Sign out')
        }}</Link>
    </p>
</template>
