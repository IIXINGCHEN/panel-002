<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import LayoutThumb from '@/components/explore/LayoutThumb.vue';
import type { Template } from '@/components/explore/NewDashboard.vue';
import { useTemplate } from '@/components/explore/useTemplate';

/** The ready-made dashboards, in the table your own ones are listed in. */
const { templates, sources } = defineProps<{
    templates: Template[];
    sources: { key: string; label: string }[];
}>();

const { making, make } = useTemplate();

function looksAt(one: Template): string {
    return one.sources
        .map((key) =>
            trans(sources.find((source) => source.key === key)?.label ?? key),
        )
        .join(', ');
}
</script>

<template>
    <DashTable class="border-t-[0.5px] border-edge-tabs">
        <template #head>
            <DashTh icon="layout-grid" shrinks fill first>{{
                $t('Dashboard')
            }}</DashTh>
            <DashTh :drops="1" icon="activity-fill" :width="80">{{
                $t('Charts')
            }}</DashTh>
            <DashTh
                :drops="2"
                icon="search-fill"
                :width="240"
                class="max-lg:hidden"
                >{{ $t('Looks at') }}</DashTh
            >
            <DashTh :width="80" />
        </template>
        <DashTr
            v-for="one in templates"
            :key="one.key"
            clickable
            @click="make(one.key)"
        >
            <DashTd first :height="60">
                <LayoutThumb :charts="one.charts" class="w-[76px] shrink-0" />
                <span class="flex min-w-0 flex-col">
                    <span
                        class="truncate font-medium tracking-[-0.01em] text-fg-primary"
                        >{{ $t(one.name) }}</span
                    >
                    <span
                        class="truncate text-[12px]/4 text-fg-tertiary"
                        :title="$t(one.about)"
                        >{{ $t(one.about) }}</span
                    >
                </span>
            </DashTd>
            <DashTd :height="60">
                <span class="tabular-nums">{{ one.charts.length }}</span>
            </DashTd>
            <DashTd :height="60" class="max-lg:hidden">
                <span class="max-w-[214px] truncate" :title="looksAt(one)">{{
                    looksAt(one)
                }}</span>
            </DashTd>
            <DashTd
                :height="60"
                class="border-r-0! max-sm:ml-auto max-sm:self-end sm:[&>div]:justify-end"
            >
                <DashButton
                    size="sm"
                    :label="$t('Use')"
                    :aria-label="$t('Use :name', { name: $t(one.name) })"
                    :loading="making === one.key"
                    :disabled="making !== null"
                    @click.stop="make(one.key)"
                />
            </DashTd>
        </DashTr>
    </DashTable>
</template>
