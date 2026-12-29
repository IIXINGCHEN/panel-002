<script setup lang="ts">
import { Ellipsis } from '@lucide/vue';
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTr from '@/components/dash/DashTr.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { WorkspaceService } from '@/components/machines/serviceFilters';
import UsageMeter from '@/components/machines/UsageMeter.vue';
import { bytesLabel } from '@/components/machines/machineFormat';
import { backgroundName } from '@/components/services/backgroundServices';
import {
    cpuOf,
    groupStatus,
    memoryOf,
    portsLabel,
} from '@/components/services/serviceList';
import type { ListMachine } from '@/components/services/serviceList';
import TreeGuide from '@/components/services/TreeGuide.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import {
    SolarPlay as Play,
    SolarRotateCw as RotateCw,
    SolarSquare as Square,
    SolarTrash2 as Trash2,
} from '@/lib/solarIcons';

export type StackAction = 'start' | 'stop' | 'restart' | 'remove';

const {
    name,
    kind,
    iconUrl = null,
    services,
    machine,
    open,
    canManage = false,
    showMachine = true,
    showUsage = true,
} = defineProps<{
    name: string;
    /** `background` holds the system's own services, folded away. */
    kind: 'group' | 'stack' | 'background';
    iconUrl?: string | null;
    services: WorkspaceService[];
    machine: ListMachine | undefined;
    open: boolean;
    canManage?: boolean;
    showMachine?: boolean;
    showUsage?: boolean;
}>();

const emit = defineEmits<{ toggle: []; action: [action: StackAction] }>();

const { isNew } = useDashboardDesign();

const offline = computed(() => machine?.connection === 'offline');
const status = computed(() => groupStatus(services, offline.value));
const stats = computed(() => services.map((service) => service.stat));
const cpu = computed(() => (offline.value ? null : cpuOf(stats.value)));
const memory = computed(() =>
    offline.value ? null : memoryOf(stats.value, machine?.memoryBytes ?? null),
);
const ports = computed(() =>
    portsLabel(services.flatMap((service) => service.ports)),
);
const anyRunning = computed(() =>
    services.some((service) => service.status === 'running'),
);
const allRunning = computed(() =>
    services.every((service) => service.status === 'running'),
);
const names = computed(() =>
    [...new Set(services.map(backgroundName))].join(', '),
);
const actionable = computed(
    () =>
        canManage && kind === 'stack' && !offline.value && services.length > 0,
);
</script>

<template>
    <DashTr
        clickable
        :class="!isNew && 'bg-surface-card-footer'"
        class="focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
        tabindex="0"
        :aria-expanded="open"
        @click="emit('toggle')"
        @keydown.enter.self.prevent="emit('toggle')"
        @keydown.space.self.prevent="emit('toggle')"
    >
        <DashTd first :height="47.5" class="relative">
            <TreeGuide v-if="open && services.length" kind="start" />
            <span
                class="flex min-w-0 items-center"
                :class="isNew ? '-ml-[3px] gap-[5px]' : '-ml-1 gap-2'"
            >
                <FilledIcon
                    v-if="!isNew"
                    :name="open ? 'chevron-down' : 'chevron-right'"
                    :size="14"
                    class="text-fg-muted"
                />
                <span
                    class="flex size-[26px] shrink-0 items-center justify-center overflow-hidden rounded-[7px] border-[0.5px] border-edge-strong bg-surface-badge shadow-tile dark:border-(color:--dark-38)"
                    aria-hidden="true"
                >
                    <img
                        v-if="iconUrl"
                        :src="iconUrl"
                        alt=""
                        class="size-full object-cover"
                    />
                    <BrandLogo
                        v-else-if="kind === 'stack'"
                        name="docker"
                        :size="15"
                    />
                    <FilledIcon
                        v-else
                        :name="
                            kind === 'background'
                                ? 'machines-fill'
                                : 'folder-fill'
                        "
                        :size="15"
                        class="text-fg-tertiary"
                    />
                </span>
                <span class="flex min-w-0 flex-col">
                    <span class="flex min-w-0 items-center gap-1.5">
                        <span
                            class="truncate font-medium tracking-[-0.005em] text-fg-primary"
                            >{{ name }}</span
                        >
                        <FilledIcon
                            v-if="isNew"
                            :name="open ? 'chevron-down' : 'chevron-right'"
                            :size="12"
                            class="text-fg-muted"
                        />
                    </span>
                    <span
                        class="truncate text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                        >{{
                            kind === 'background'
                                ? names
                                : kind === 'stack'
                                  ? services.length === 1
                                      ? $t('Compose stack · 1 service')
                                      : $t('Compose stack · :count services', {
                                            count: String(services.length),
                                        })
                                  : services.length === 1
                                    ? $t('Group · 1 service')
                                    : $t('Group · :count services', {
                                          count: String(services.length),
                                      })
                        }}</span
                    >
                </span>
            </span>
        </DashTd>
        <DashTd :height="47.5">
            <span
                v-if="!isNew"
                class="size-1.5 shrink-0 rounded-full"
                :class="status.dot"
            />
            <span
                v-if="!isNew || (!offline && kind !== 'background')"
                class="tracking-[-0.005em]"
                :class="status.tone"
                >{{ status.label }}</span
            >
        </DashTd>
        <DashTd v-if="showMachine" :height="47.5">
            <span
                class="truncate tracking-[-0.005em]"
                :class="{ 'text-fg-muted': offline }"
                >{{ machine?.name }}</span
            >
        </DashTd>
        <DashTd v-if="showUsage" :height="47.5">
            <UsageMeter
                v-if="cpu !== null"
                :percent="Math.min(100, cpu)"
                class="gap-2!"
                ><span class="text-fg-primary">{{ cpu }}%</span></UsageMeter
            >
            <span v-else class="text-fg-faint">–</span>
        </DashTd>
        <DashTd v-if="showUsage" :height="47.5">
            <UsageMeter v-if="memory" :percent="memory.percent" class="gap-2!"
                ><span class="text-fg-primary">{{
                    bytesLabel(memory.used)
                }}</span></UsageMeter
            >
            <span v-else class="text-fg-faint">–</span>
        </DashTd>
        <DashTd :height="47.5">
            <span
                v-if="ports.shown && kind !== 'background'"
                class="truncate font-ui-mono text-[12px]/4 text-fg-secondary"
                >{{ ports.shown
                }}<template v-if="ports.more">{{
                    ' +' + ports.more
                }}</template></span
            >
            <span v-else-if="kind !== 'background'" class="text-fg-faint"
                >–</span
            >
        </DashTd>
        <DashTd :height="47.5" class="border-r-0!">
            <span v-if="actionable" class="flex w-full justify-end">
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <button
                            type="button"
                            class="flex size-7 cursor-pointer items-center justify-center rounded-md text-fg-muted hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring) data-[state=open]:bg-surface-hover"
                            :aria-label="$t('Actions for :name', { name })"
                            @click.stop
                            @keydown.enter.stop
                            @keydown.space.stop
                        >
                            <Ellipsis class="size-4" />
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        class="ds-modal min-w-44 font-ui"
                        align="end"
                        @click.stop
                    >
                        <DropdownMenuItem
                            v-if="!allRunning"
                            @select="emit('action', 'start')"
                        >
                            <Play class="size-4" :stroke-width="1.75" />
                            {{ $t('Start all') + ' ' }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="anyRunning"
                            @select="emit('action', 'restart')"
                        >
                            <RotateCw class="size-4" :stroke-width="1.75" />
                            {{ $t('Restart all') + ' ' }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="anyRunning"
                            @select="emit('action', 'stop')"
                        >
                            <Square class="size-4" :stroke-width="1.75" />
                            {{ $t('Stop all') + ' ' }}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            class="text-(--ds-red) focus:bg-(--ds-red)/10 focus:text-(--ds-red)"
                            @select="emit('action', 'remove')"
                        >
                            <Trash2
                                class="size-4 text-current"
                                :stroke-width="1.75"
                            />
                            {{ $t('Remove stack…') + ' ' }}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </span>
        </DashTd>
    </DashTr>
</template>
