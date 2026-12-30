<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { seconds, shortSha, triggerLabel } from '@/components/apps/appTypes';
import DashTd from '@/components/dash/DashTd.vue';
import DashTr from '@/components/dash/DashTr.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import { clock, hasFailed, reason } from '@/components/deployments/deployments';
import type { Deployment } from '@/components/deployments/deployments';
import ServiceLogo from '@/components/machines/ServiceLogo.vue';
import { deployBadge } from '@/lib/deployment';

const { row, failing, nested, selected } = defineProps<{
    row: Deployment;
    /** Its app's last deploy failed and nothing has fixed it since. */
    failing: boolean;
    /** An earlier try, under the one that came after it. */
    nested?: boolean;
    selected: boolean;
}>();
const emit = defineEmits<{ open: [event: MouseEvent | KeyboardEvent] }>();

const why = computed(() => reason(row));
const version = computed(() => shortSha(row.commit) ?? row.image);
const badge = computed(() => ({
    ...deployBadge(row),
    ...(row.live ? { label: trans('Live') } : {}),
    muted: hasFailed(row) ? !failing : row.state === 'succeeded' && !row.live,
}));
const height = computed(() => (nested ? 44 : 58));
</script>

<template>
    <DashTr
        clickable
        tabindex="0"
        :selected="selected"
        :aria-label="$t('Open :name', { name: row.name })"
        class="focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
        @click="emit('open', $event)"
        @keydown.enter="emit('open', $event)"
    >
        <DashTd first :height="height">
            <template v-if="!nested">
                <ServiceLogo
                    :name="row.service"
                    :image="row.logo ?? row.image"
                    :icon-url="row.icon"
                    class="size-8!"
                />
                <span class="flex min-w-0 flex-col">
                    <span
                        class="max-w-[230px] truncate font-medium text-fg-primary"
                        :title="row.name"
                        >{{ row.name }}</span
                    >
                    <span
                        class="max-w-[230px] truncate text-[12.5px]/[18px] text-fg-muted"
                        :title="row.machine.name"
                        >{{ row.machine.name
                        }}<span class="sm:hidden">
                            · {{ clock(row.createdAt) }}</span
                        ></span
                    >
                </span>
            </template>
            <span v-else class="pl-11 text-fg-muted"
                >{{ $t('Earlier try')
                }}<span class="sm:hidden">
                    · {{ clock(row.createdAt) }}</span
                ></span
            >
            <StatusBadge v-bind="badge" class="ml-auto sm:hidden!" />
        </DashTd>
        <!-- On a phone its state is beside its name, and only why it failed goes under them. -->
        <DashTd
            class="max-w-0 max-sm:basis-full max-sm:pl-11! max-sm:before:hidden!"
            :class="{ 'max-sm:hidden!': !why || nested }"
            :height="height"
        >
            <StatusBadge v-bind="badge" class="max-sm:hidden!" />
            <span
                v-if="why"
                class="min-w-0 truncate text-fg-muted max-sm:line-clamp-2 max-sm:whitespace-normal"
                :title="why"
                >{{ why }}</span
            >
        </DashTd>
        <DashTd class="max-[1240px]:hidden!" :height="height">
            <span
                class="max-w-[150px] truncate font-ui-mono text-[12.5px] text-fg-muted"
                :title="row.commit ?? row.image ?? undefined"
                >{{ version ?? '–' }}</span
            >
        </DashTd>
        <DashTd class="max-sm:hidden!" :height="height">
            <span class="max-w-[180px] truncate">
                <template v-if="row.by">{{ row.by }}</template>
                <span
                    v-if="
                        row.kind === 'rollback' || row.trigger !== 'dashboard'
                    "
                    :class="{ 'text-fg-muted': row.by }"
                    >{{ row.by ? ' · ' : ''
                    }}{{ triggerLabel(row.trigger, row.kind) }}</span
                >
            </span>
        </DashTd>
        <DashTd class="max-sm:hidden!" :height="height">
            <span class="text-fg-muted tabular-nums">{{
                row.durationSecs === null ? '–' : seconds(row.durationSecs)
            }}</span>
        </DashTd>
        <DashTd class="max-sm:hidden!" :height="height">
            <span
                class="tabular-nums"
                :title="
                    row.createdAt
                        ? new Date(row.createdAt).toLocaleString()
                        : undefined
                "
                >{{ clock(row.createdAt) }}</span
            >
        </DashTd>
    </DashTr>
</template>
