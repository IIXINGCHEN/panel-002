<script setup lang="ts">
import { Head, setLayoutProps, Link } from '@inertiajs/vue3';
import { KeyRound } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { login } from '@/routes';

const props = defineProps<{
    workspace: string;
    connections: { name: string; url: string }[];
}>();

setLayoutProps({
    title: trans('Sign in to :workspace', { workspace: props.workspace }),
    description: trans('Pick the account your company gave you.'),
    terms: true,
});
</script>

<template>
    <Head :title="$t('Sign in with SSO')" />

    <div class="grid gap-2">
        <a
            v-for="connection in connections"
            :key="connection.url"
            :href="connection.url"
            class="au-btn au-btn-secondary"
        >
            <KeyRound class="size-4" :stroke-width="1.75" />
            {{ connection.name }}
        </a>
    </div>

    <p class="au-foot">
        <Link :href="login()" class="au-link">{{
            $t('Sign in another way')
        }}</Link>
    </p>
</template>
