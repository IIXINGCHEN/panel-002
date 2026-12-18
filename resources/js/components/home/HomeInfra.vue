<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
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
    lastBackupAt: string | null;
};

const { infra, slug } = defineProps<{
    infra: { machines: InfraMachine[]; more: number };
    slug: string;
}>();

const CONNECTION: Record<string, { dot: string; label: string }> = {
    online: { dot: 'bg-status-live', label: trans('Online') },
    demo: { dot: 'bg-status-live', label: trans('Online') },
    degraded: { dot: 'bg-status-pending', label: trans('Degraded') },
    offline: { dot: 'bg-status-down', label: trans('Offline') },
};
const connecting = { dot: 'bg-fg-faint', label: trans('Connecting') };

function connection(machine: InfraMachine): { dot: string; label: string } {
    return CONNECTION[machine.connection] ?? connecting;
}

function meterTone(value: number): string {
    if (value >= 90) return 'bg-status-down';
    if (value >= 75) return 'bg-status-pending';

    return 'bg-fg-tertiary';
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

const allMachines = computed(() => onWorkspace(machinesRoutes.index(slug)).url);
const grid =
    'grid grid-cols-[minmax(0,1.5fr)_minmax(0,0.8fr)_minmax(220px,1fr)_minmax(240px,1.2fr)_140px_80px] items-center gap-4 px-4 max-lg:grid-cols-[minmax(0,1fr)_auto] max-lg:gap-x-3 max-lg:gap-y-3 max-lg:py-3.5';
</script>

<template>
    <DashTray icon="machines-fill" :title="$t('Infrastructure')">
        <template #actions>
            <Link
                :href="allMachines"
                class="flex items-center gap-[9px] rounded-md text-[13px]/5 tracking-[-0.005em] text-fg-secondary transition-colors hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            >
                {{ $t('All machines') }}
                <FilledIcon
                    name="chevron-right"
                    :size="14"
                    class="text-fg-muted"
                />
            </Link>
        </template>

        <div role="table">
            <div
                :class="grid"
                class="h-9 border-b-[0.5px] border-edge-row text-[12px]/4 text-fg-muted max-lg:hidden"
                role="row"
            >
                <span role="columnheader">{{ $t('Machine') }}</span>
                <span role="columnheader">{{ $t('Where') }}</span>
                <span role="columnheader">{{ $t('Load') }}</span>
                <span role="columnheader">{{ $t('Services') }}</span>
                <span role="columnheader">{{ $t('Updates') }}</span>
                <span role="columnheader" class="text-right">{{
                    $t('Backup')
                }}</span>
            </div>

            <div
                v-for="machine in infra.machines"
                :key="machine.id"
                :class="grid"
                class="min-h-[60px] cursor-pointer border-edge-row py-3 transition-colors not-last:border-b-[0.5px] hover:bg-surface-hover"
                role="row"
                @click="open(machine.id, $event)"
            >
                <Link
                    :href="machineHref(machine.id)"
                    class="flex min-w-0 items-center gap-2.5 rounded-[4px] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                    role="cell"
                    @click.stop
                >
                    <span
                        class="size-2 shrink-0 rounded-full"
                        :class="connection(machine).dot"
                        :title="connection(machine).label"
                    />
                    <span class="flex min-w-0 flex-col">
                        <span
                            class="truncate text-[13.5px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                            >{{ machine.name }}</span
                        >
                        <span class="text-[12px]/4 text-fg-muted">{{
                            connection(machine).label
                        }}</span>
                    </span>
                </Link>

                <span
                    class="flex min-w-0 items-center gap-2 text-[13px]/5 text-fg-secondary max-lg:justify-end"
                    role="cell"
                >
                    <BrandLogo
                        v-if="machine.provider"
                        :name="machine.provider"
                        :size="16"
                    />
                    <span class="truncate">{{
                        machine.region ?? machine.provider ?? '–'
                    }}</span>
                </span>

                <span
                    class="grid grid-cols-3 gap-2 max-lg:col-span-2"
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
                            <span>{{ label }}</span>
                            <span class="text-fg-secondary tabular-nums">{{
                                value === null ? '–' : `${value}%`
                            }}</span>
                        </span>
                        <span
                            class="h-1 overflow-hidden rounded-full bg-black/[0.06] dark:bg-white/[0.07]"
                        >
                            <span
                                v-if="value !== null"
                                class="block h-full rounded-full"
                                :class="meterTone(value)"
                                :style="{ width: `${Math.max(2, value)}%` }"
                            />
                        </span>
                    </span>
                </span>

                <span
                    class="flex min-w-0 items-center gap-2.5 max-lg:col-span-2"
                    role="cell"
                >
                    <span
                        v-if="machine.services.length"
                        class="flex shrink-0 items-center"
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
                        <span
                            v-if="machine.failing"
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
                        >{{
                            machine.securityUpdates === 1
                                ? $t('1 security update')
                                : $t(':count security updates', {
                                      count: String(machine.securityUpdates),
                                  })
                        }}</span
                    >
                    <span v-else class="text-fg-muted">{{
                        $t('Up to date')
                    }}</span>
                </span>

                <span
                    class="text-right text-[12.5px]/4 tabular-nums"
                    role="cell"
                >
                    <span class="mr-1 text-fg-muted lg:hidden">{{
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
            v-if="infra.more"
            :href="allMachines"
            class="border-t-[0.5px] border-edge-row px-4 py-2.5 text-[12px]/4 font-medium text-fg-tertiary transition-colors hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
            >{{ $t('+:count more', { count: String(infra.more) }) }}</Link
        >
    </DashTray>
</template>
