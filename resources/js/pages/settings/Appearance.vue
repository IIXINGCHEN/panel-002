<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head } from '@inertiajs/vue3';
import type { Component } from 'vue';
import AppearanceTabs from '@/components/AppearanceTabs.vue';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import Heading from '@/components/Heading.vue';
import NavLayoutTabs from '@/components/NavLayoutTabs.vue';
import { edit } from '@/routes/appearance';

defineOptions({
    inheritAttrs: false,
    layout: {
        breadcrumbs: [
            {
                title: trans('Appearance settings'),
                href: edit(),
            },
        ],
    },
});

// Sections a package adds at the end of the page, with props it adds through pagePropsFor.
const slotParts = import.meta.glob<Component>(
    '../../../../vendor/serveroshq/*/resources/js/slots/settings/Appearance/**/*.vue',
    { eager: true, import: 'default' },
);
</script>

<template>
    <Head :title="$t('Appearance settings')" />

    <h1 class="sr-only">{{ $t('Appearance settings') }}</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            :title="$t('Appearance settings')"
            :description="$t('Update the appearance settings for your account')"
        />
        <AppearanceTabs />
    </div>

    <div class="space-y-6">
        <Heading
            variant="small"
            :title="$t('Navigation')"
            :description="
                $t(
                    'Where the dashboard’s sections go: tabs along the top, or a sidebar down the left. Phones always use the menu.',
                )
            "
        />
        <NavLayoutTabs />
    </div>

    <ExtensionSlot name="settings/Appearance/end" :parts="slotParts" />
</template>
