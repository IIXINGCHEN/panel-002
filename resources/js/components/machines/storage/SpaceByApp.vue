<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { bytesLabel } from '@/components/machines/machineFormat';
import ServiceLogo from '@/components/machines/ServiceLogo.vue';
import type { DiskApp } from '@/components/machines/storage/storage';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';

const { apps, workspaceSlug, machineId } = defineProps<{
    apps: DiskApp[];
    workspaceSlug: string;
    machineId: number;
}>();

const SHORT = 12;
const all = ref(false);

const biggest = computed(() => apps[0]?.bytes ?? 0);
const shown = computed(() => (all.value ? apps : apps.slice(0, SHORT)));

function name(app: DiskApp): string {
    if (app.kind !== 'volumes') return app.name;

    return app.count === 1
        ? trans('1 volume nothing uses')
        : trans(':count volumes nothing uses', { count: String(app.count) });
}

function detail(app: DiskApp): string | null {
    if (app.kind === 'volumes')
        return trans('Listed below, to check and remove.');
    if (app.path) return app.path;
    if (app.running === false) return trans('Not running');
    if (app.kind === 'project' && app.count > 1)
        return trans(':count containers', { count: String(app.count) });

    return null;
}

function href(app: DiskApp): string | null {
    return app.service
        ? onWorkspace(
              machinesRoutes.services.show({
                  workspace: workspaceSlug,
                  machine: machineId,
                  service: app.service,
              }),
          ).url
        : null;
}

const size = (bytes: number) => (bytes > 0 ? bytesLabel(bytes) : '–');
</script>

<template>
    <EmptyNote
        v-if="!apps.length"
        :title="
            $t(
                'No apps on this disk. Containers, databases and sites show up here once there are some.',
            )
        "
    />
    <template v-else>
        <DashTable class="border-t-[0.5px] border-edge-row">
            <template #head>
                <DashTh icon="layers-fill" :width="280" first>{{
                    $t('App')
                }}</DashTh>
                <DashTh :drops="3" icon="database-fill" :width="110">{{
                    $t('Data')
                }}</DashTh>
                <DashTh :drops="2" icon="package-fill" :width="130">{{
                    $t('Docker image')
                }}</DashTh>
                <DashTh :drops="1" icon="file-fill" :width="130">{{
                    $t('Logs and temp')
                }}</DashTh>
                <DashTh icon="activity-fill" fill class="border-r-0!">{{
                    $t('Total')
                }}</DashTh>
            </template>
            <DashTr v-for="app in shown" :key="app.key">
                <DashTd first :height="52">
                    <template #lead>
                        <FilledIcon
                            v-if="
                                app.kind === 'folder' || app.kind === 'volumes'
                            "
                            :name="
                                app.kind === 'folder'
                                    ? 'folder-fill'
                                    : 'archive'
                            "
                            :size="16"
                            class="mx-1.5 text-fg-muted"
                        />
                        <ServiceLogo
                            v-else
                            class="size-7! rounded-[6px]!"
                            :name="app.name"
                            :image="app.image"
                            :icon-url="app.icon"
                        />
                    </template>
                    <span class="flex min-w-0 flex-col">
                        <component
                            :is="href(app) ? Link : 'span'"
                            :href="href(app) ?? undefined"
                            class="max-w-[220px] truncate rounded-[3px] font-medium tracking-[-0.01em] text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                            :class="{ 'hover:underline': href(app) }"
                            :title="name(app)"
                            >{{ name(app) }}</component
                        >
                        <span
                            v-if="detail(app)"
                            class="max-w-[220px] truncate text-[12px]/4 text-fg-muted"
                            :title="detail(app) ?? undefined"
                            >{{ detail(app) }}</span
                        >
                    </span>
                </DashTd>
                <DashTd :height="52"
                    ><span class="tabular-nums">{{
                        size(app.data)
                    }}</span></DashTd
                >
                <DashTd :height="52"
                    ><span class="tabular-nums">{{
                        size(app.images)
                    }}</span></DashTd
                >
                <DashTd :height="52"
                    ><span class="tabular-nums">{{
                        size(app.logs + app.written)
                    }}</span></DashTd
                >
                <DashTd :height="52" class="border-r-0! max-sm:basis-full">
                    <span
                        class="w-16 shrink-0 font-medium text-fg-primary tabular-nums"
                        >{{ bytesLabel(app.bytes) }}</span
                    >
                    <span
                        class="h-2 min-w-16 flex-1 overflow-hidden rounded-full"
                        aria-hidden="true"
                    >
                        <span
                            class="block h-full min-w-[3px] rounded-full bg-[#4c5ee6] dark:bg-[#7181ee]"
                            :style="{
                                width: `${biggest ? (app.bytes / biggest) * 100 : 0}%`,
                            }"
                        />
                    </span>
                </DashTd>
            </DashTr>
        </DashTable>
        <button
            v-if="apps.length > SHORT"
            type="button"
            class="w-full cursor-pointer px-5 py-2.5 text-left text-[13px]/5 text-fg-tertiary transition-colors duration-150 hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
            @click="all = !all"
        >
            {{
                all
                    ? $t('Show fewer')
                    : $t('Show all :count', { count: String(apps.length) })
            }}
        </button>
    </template>
</template>
