<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashTray from '@/components/dash/DashTray.vue';
import HomeAllLink from '@/components/home/HomeAllLink.vue';
import MeterBlocks from '@/components/machines/MeterBlocks.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import { timeAgo } from '@/lib/timeAgo';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';

// The new dashboard's Home opens on everything you run: one row per machine with how it's
// doing, what runs on it, and whether it's patched and backed up.

export type InfraService = {
    key: string;
    name: string;
    logo: string;
    icon: string | null;
};

export type InfraMachine = {
    id: number;
    name: string;
    provider: string | null;
    region: string | null;
    environment: string;
    connection: string;
    cpu: number | null;
    memory: number | null;
    disk: number | null;
    services: InfraService[];
    total: number;
    running: number;
    failing: number;
    securityUpdates: number;
    updatesChecked: boolean;
    lastBackupAt: string | null;
};

const { infra, slug } = defineProps<{
    infra: { machines: InfraMachine[]; more: number };
    slug: string;
}>();

const CONNECTION: Record<string, { tone: string; label: string }> = {
    online: { tone: 'text-fg-muted', label: trans('Online') },
    demo: { tone: 'text-fg-muted', label: trans('Online') },
    degraded: { tone: 'text-status-pending', label: trans('Degraded') },
    offline: { tone: 'text-status-down', label: trans('Offline') },
};
const connecting = { tone: 'text-fg-muted', label: trans('Connecting') };

function connection(machine: InfraMachine): { tone: string; label: string } {
    return CONNECTION[machine.connection] ?? connecting;
}

function machineHref(id: number): string {
    return onWorkspace(machinesRoutes.show({ workspace: slug, machine: id }))
        .url;
}

function open(id: number, event: MouseEvent): void {
    if (event.metaKey || event.ctrlKey) {
        window.open(machineHref(id), '_blank');

        return;
    }
    router.visit(machineHref(id));
}

// The ones with a problem first, then by name. The rest are on the Machines page.
const SHOWN = 8;
const rank = (machine: InfraMachine): number =>
    machine.connection === 'offline'
        ? 0
        : machine.connection === 'degraded' || machine.failing
          ? 1
          : 2;
const shown = computed(() =>
    [...infra.machines].sort((a, b) => rank(a) - rank(b)).slice(0, SHOWN),
);
const more = computed(
    () => infra.more + infra.machines.length - shown.value.length,
);

const allMachines = computed(() => onWorkspace(machinesRoutes.index(slug)).url);
// One grid for the whole table: columns fit their content and spare room goes between them.
const tableGrid =
    '@min-[760px]:grid @min-[760px]:justify-between @min-[760px]:gap-x-4 @min-[760px]:px-4 @min-[760px]:grid-cols-[minmax(118px,max-content)_max-content_220px_max-content_max-content] @min-[880px]:grid-cols-[minmax(118px,max-content)_max-content_220px_max-content_max-content_max-content]';
</script>

<template>
    <DashTray icon="machines-fill" :title="$t('Machines')">
        <template #actions>
            <HomeAllLink :href="allMachines" :label="$t('All machines')" />
        </template>

        <div :class="tableGrid" role="table">
            <div
                class="hidden h-9 items-center border-b-[0.5px] border-edge-row px-4 text-[12px]/4 text-fg-muted @min-[760px]:col-span-full @min-[760px]:-mx-4 @min-[760px]:grid @min-[760px]:grid-cols-subgrid"
                role="row"
            >
                <span role="columnheader">{{ $t('Machine') }}</span>
                <span role="columnheader" class="min-h-4 min-w-0 truncate">
                    <span class="sr-only @min-[980px]:not-sr-only">{{
                        $t('Where')
                    }}</span>
                </span>
                <span role="columnheader">{{ $t('Load') }}</span>
                <span role="columnheader">{{ $t('Services') }}</span>
                <span role="columnheader">{{ $t('Updates') }}</span>
                <span
                    role="columnheader"
                    class="hidden text-right @min-[880px]:block"
                    >{{ $t('Backup') }}</span
                >
            </div>

            <div
                v-for="machine in shown"
                :key="machine.id"
                class="grid min-h-14 cursor-pointer items-center border-edge-row px-4 py-2.5 transition-colors not-last:border-b-[0.5px] hover:bg-surface-hover @max-[760px]:grid-cols-[minmax(0,1fr)_auto] @max-[760px]:gap-x-3 @max-[760px]:gap-y-3 @max-[760px]:py-3.5 @min-[760px]:col-span-full @min-[760px]:-mx-4 @min-[760px]:grid-cols-subgrid"
                role="row"
                @click="open(machine.id, $event)"
            >
                <Link
                    :href="machineHref(machine.id)"
                    class="flex min-w-0 items-center gap-2.5 rounded-[4px] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                    role="cell"
                    @click.stop
                >
                    <span class="flex min-w-0 flex-col">
                        <span
                            class="truncate text-[13.5px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                            >{{ machine.name }}</span
                        >
                        <!-- The figures above count the ones online, so only the rest say so. -->
                        <span
                            v-if="
                                !['online', 'demo'].includes(machine.connection)
                            "
                            class="text-[12px]/4"
                            :class="connection(machine).tone"
                            >{{ connection(machine).label }}</span
                        >
                    </span>
                </Link>

                <span
                    class="flex min-w-0 items-center gap-2 text-[13px]/5 text-fg-secondary @max-[760px]:justify-end @min-[760px]:max-w-[110px]"
                    role="cell"
                    :title="machine.region ?? machine.provider ?? '–'"
                >
                    <BrandLogo
                        v-if="machine.provider"
                        :name="machine.provider"
                        :size="16"
                    />
                    <span
                        class="sr-only min-w-0 @max-[760px]:not-sr-only @min-[980px]:not-sr-only"
                        ><span class="block truncate">{{
                            machine.region ?? machine.provider ?? '–'
                        }}</span></span
                    >
                </span>

                <span
                    v-if="machine.connection === 'offline'"
                    class="text-[12.5px]/4 text-fg-muted @max-[760px]:hidden"
                    role="cell"
                    :title="$t('No readings while it’s offline')"
                    >–</span
                >
                <span
                    v-else
                    class="grid grid-cols-3 gap-2 @max-[760px]:col-span-2 @min-[760px]:min-w-0 @min-[760px]:[contain:inline-size]"
                    role="cell"
                >
                    <span
                        v-for="[label, value] in [
                            [$t('CPU'), machine.cpu],
                            [$t('Memory'), machine.memory],
                            [$t('Disk'), machine.disk],
                        ] as const"
                        :key="label"
                        class="flex min-w-0 flex-col gap-1"
                        :title="value === null ? label : `${label} ${value}%`"
                    >
                        <span
                            class="flex items-baseline justify-between text-[11px]/3.5 text-fg-muted"
                        >
                            <span
                                class="@min-[760px]:min-w-0 @min-[760px]:truncate"
                                >{{ label }}</span
                            >
                            <span
                                class="text-fg-secondary tabular-nums @min-[760px]:shrink-0"
                                >{{ value === null ? '–' : `${value}%` }}</span
                            >
                        </span>
                        <MeterBlocks :percent="value ?? 0" wide />
                    </span>
                </span>

                <span
                    class="flex min-w-0 items-center gap-2.5 @max-[760px]:col-span-2"
                    role="cell"
                >
                    <span
                        v-if="machine.services.length"
                        class="hidden shrink-0 items-center @max-[760px]:flex @min-[1100px]:flex"
                    >
                        <IconTip
                            v-for="(service, index) in machine.services"
                            :key="service.key"
                            :label="service.name"
                            side="top"
                        >
                            <span
                                class="flex size-6 shrink-0 items-center justify-center overflow-clip rounded-full border-[1.5px] border-surface-tray-panel bg-surface-tile not-last:-mr-1.5"
                                :style="{
                                    zIndex: machine.services.length - index,
                                }"
                            >
                                <BrandLogo
                                    :name="service.logo"
                                    :src="service.icon"
                                    :size="13"
                                    :titled="false"
                                />
                            </span>
                        </IconTip>
                    </span>
                    <span class="min-w-0 truncate text-[12.5px]/4">
                        <!-- What ran when it was last heard from says nothing about now. -->
                        <span
                            v-if="
                                machine.connection === 'offline' &&
                                machine.total
                            "
                            class="text-fg-muted"
                            >{{
                                machine.total === 1
                                    ? $t('1 service')
                                    : $t(':count services', {
                                          count: String(machine.total),
                                      })
                            }}</span
                        >
                        <span
                            v-else-if="machine.failing"
                            class="font-medium text-status-down"
                            >{{
                                $t(':count failing', {
                                    count: String(machine.failing),
                                })
                            }}</span
                        >
                        <span
                            v-else-if="machine.total"
                            class="text-fg-tertiary"
                            >{{
                                $t(':running of :total running', {
                                    running: String(machine.running),
                                    total: String(machine.total),
                                })
                            }}</span
                        >
                        <span v-else class="text-fg-muted">{{
                            $t('No services yet')
                        }}</span>
                    </span>
                </span>

                <span class="text-[12.5px]/4" role="cell">
                    <span
                        v-if="machine.securityUpdates"
                        class="text-status-pending"
                    >
                        <span class="hidden @min-[760px]:inline">{{
                            $t(':count security', {
                                count: String(machine.securityUpdates),
                            })
                        }}</span>
                        <span class="@min-[760px]:hidden">{{
                            machine.securityUpdates === 1
                                ? $t('1 security update')
                                : $t(':count security updates', {
                                      count: String(machine.securityUpdates),
                                  })
                        }}</span>
                    </span>
                    <span v-else class="text-fg-muted">{{
                        machine.updatesChecked
                            ? $t('No security updates')
                            : $t('Not checked yet')
                    }}</span>
                </span>

                <span
                    class="hidden text-right text-[12.5px]/4 whitespace-nowrap tabular-nums @max-[760px]:block @min-[880px]:block"
                    role="cell"
                >
                    <span class="mr-1 text-fg-muted @min-[880px]:hidden">{{
                        $t('Backup')
                    }}</span>
                    <span
                        v-if="machine.lastBackupAt"
                        class="text-fg-tertiary"
                        >{{ timeAgo(machine.lastBackupAt) }}</span
                    >
                    <span v-else class="text-status-pending">{{
                        $t('Never')
                    }}</span>
                </span>
            </div>
        </div>

        <Link
            v-if="more"
            :href="allMachines"
            class="border-t-[0.5px] border-edge-row px-4 py-2.5 text-[12px]/4 font-medium text-fg-tertiary transition-colors hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
            >{{ $t('+:count more', { count: String(more) }) }}</Link
        >
    </DashTray>
</template>
