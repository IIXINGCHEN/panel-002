<script setup lang="ts">
import { computed } from 'vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import { DARK, LIGHT } from '@/components/explore/explore';
import { useDark } from '@/components/explore/useDark';
import type { Groups, LogGroup, Named } from '@/components/logs/lines';
import { fullTime } from '@/components/logs/lines';
import LogLevel from '@/components/logs/LogLevel.vue';
import { relative } from '@/components/monitors/monitors';

/** The same message again and again is one row here, whatever number or id is different in each. */
const {
    groups,
    services,
    one = false,
    clearable = false,
} = defineProps<{
    /** Undefined until they're here, and null when they can't be had. */
    groups: Groups | null | undefined;
    services: Map<string, Named>;
    one?: boolean;
    clearable?: boolean;
}>();

const emit = defineEmits<{ open: [group: LogGroup]; clear: [] }>();

const dark = useDark();

const nameOf = (group: LogGroup): string =>
    services.get(group.service)?.label ?? group.service;
const colorOf = (group: LogGroup): string =>
    services.get(group.service)?.color ?? 'var(--dash-fg-faint)';

const WIDE = 96;
const TALL = 22;

const bars = computed(() => {
    const drawn = new Map<string, string>();
    for (const group of groups?.groups ?? []) {
        const top = Math.max(1, ...group.points);
        const slot = WIDE / group.points.length;
        drawn.set(
            group.key,
            group.points
                .map((n, i) => {
                    if (n === 0) return '';
                    const tall = Math.max(2, (n / top) * TALL);

                    return `M${(i * slot).toFixed(1)} ${TALL}V${(TALL - tall).toFixed(1)}H${((i + 1) * slot - 1).toFixed(1)}V${TALL}Z`;
                })
                .join(''),
        );
    }

    return drawn;
});
const barColor = (group: LogGroup): string =>
    group.level === 'error'
        ? (dark.value ? DARK : LIGHT)[7]
        : group.level === 'warn'
          ? (dark.value ? DARK : LIGHT)[3]
          : (dark.value ? DARK : LIGHT)[0];
</script>

<template>
    <div v-if="groups === undefined" class="flex flex-col gap-2 px-5 py-2">
        <span
            v-for="i in 6"
            :key="i"
            class="explore-ghost h-9 animate-pulse rounded-[7px] opacity-60 motion-reduce:animate-none"
            :aria-label="i === 1 ? $t('Loading…') : undefined"
        />
    </div>
    <EmptyNote
        v-else-if="!groups?.groups.length"
        :title="
            clearable
                ? $t('No lines match these filters.')
                : $t('No lines in this range.')
        "
        :clearable="clearable"
        @clear="emit('clear')"
    />
    <template v-else>
        <DashTable class="border-t-[0.5px] border-edge-tabs">
            <template #head>
                <DashTh icon="terminal-fill" :width="560" first>{{
                    $t('Message')
                }}</DashTh>
                <DashTh :drops="2" icon="info-fill" :width="90">{{
                    $t('Level')
                }}</DashTh>
                <DashTh v-if="!one" icon="layers-fill" :width="170">{{
                    $t('Service')
                }}</DashTh>
                <DashTh :drops="1" icon="activity-fill" :width="130">{{
                    $t('When')
                }}</DashTh>
                <DashTh icon="sort-fill" :width="90">{{ $t('Lines') }}</DashTh>
                <DashTh icon="history" fill>{{ $t('Last seen') }}</DashTh>
            </template>
            <DashTr
                v-for="group in groups.groups"
                :key="group.key"
                clickable
                @click="emit('open', group)"
            >
                <DashTd first>
                    <button
                        type="button"
                        class="max-w-[520px] cursor-pointer truncate font-ui-mono text-[12.5px]/5 text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                        :title="group.line"
                    >
                        <template v-for="(part, i) in group.parts" :key="i"
                            ><template v-if="part !== null">{{ part }}</template
                            ><span
                                v-else
                                class="mx-px inline-block rounded-[4px] bg-surface-badge px-1 text-fg-muted"
                                :title="$t('Different in each line')"
                                >…</span
                            ></template
                        >
                    </button>
                </DashTd>
                <DashTd><LogLevel :level="group.level" /></DashTd>
                <DashTd v-if="!one">
                    <span
                        class="size-[7px] shrink-0 rounded-[2px]"
                        :style="{ backgroundColor: colorOf(group) }"
                        aria-hidden="true"
                    />
                    <span class="truncate" :title="group.service">{{
                        nameOf(group)
                    }}</span>
                </DashTd>
                <DashTd>
                    <svg
                        :width="WIDE"
                        :height="TALL"
                        class="block"
                        aria-hidden="true"
                    >
                        <path
                            :d="bars.get(group.key)"
                            :fill="barColor(group)"
                        />
                    </svg>
                </DashTd>
                <DashTd
                    ><span class="font-medium text-fg-primary tabular-nums">{{
                        group.count.toLocaleString()
                    }}</span></DashTd
                >
                <DashTd
                    ><span
                        class="text-fg-tertiary"
                        :title="fullTime(group.last)"
                        >{{
                            relative(new Date(group.last).toISOString())
                        }}</span
                    ></DashTd
                >
            </DashTr>
        </DashTable>
        <p
            v-if="groups.more"
            class="px-5 py-3 text-[12px]/4 text-pretty text-fg-muted"
        >
            {{
                $t(
                    'From the newest :count lines. Pick a shorter time or one service to go through more of it.',
                    { count: groups.read.toLocaleString() },
                )
            }}
        </p>
    </template>
</template>
