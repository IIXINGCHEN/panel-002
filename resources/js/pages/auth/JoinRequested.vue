<script setup lang="ts">
import { Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, watchEffect } from 'vue';
import { dashboard } from '@/routes';

const props = defineProps<{
    workspaces: string[];
}>();

const title = computed(() =>
    props.workspaces.length
        ? trans('Asked to join :workspace', {
              workspace: props.workspaces.join(', '),
          })
        : trans('Nothing waiting'),
);

watchEffect(() =>
    setLayoutProps({
        title: title.value,
        description: props.workspaces.length
            ? trans(
                  'An admin will let you in. Once they do, it shows up in your workspaces.',
              )
            : trans('You’re not waiting to join any workspace.'),
    }),
);
</script>

<template>
    <Head :title="title" />

    <Link :href="dashboard()" class="au-btn au-btn-secondary">
        {{ $t('Go to your dashboard') }}
    </Link>
</template>
