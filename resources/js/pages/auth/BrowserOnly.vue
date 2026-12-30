<script setup lang="ts">
import { Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { logout } from '@/routes';
import { index as workspaces } from '@/routes/workspaces';

// A page the ServerOS app doesn't open (App\Http\Middleware\BrowserOnly).

const props = defineProps<{
    message: string;
}>();

setLayoutProps({
    title: trans('This isn’t in the app'),
    description: props.message,
});
</script>

<template>
    <Head :title="$t('This isn’t in the app')" />

    <Link :href="workspaces()" class="au-btn au-btn-secondary">
        {{ $t('Your workspaces') }}
    </Link>

    <p class="au-foot">
        <Link :href="logout()" as="button" class="au-link">{{
            $t('Sign out')
        }}</Link>
    </p>
</template>
