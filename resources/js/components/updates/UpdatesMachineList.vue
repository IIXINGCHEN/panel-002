<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import MachineRobot from '@/components/machines/MachineRobot.vue';
import SpinnerArc from '@/components/summary/SpinnerArc.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import { daysAgo, machineOnline, staleCheck } from './updates';
import type { UpdatesMachine } from './updates';

/** The new dashboard's machines: what waits on each, and the button that installs it. */
const { machines, checking, canManage } = defineProps<{
    machines: UpdatesMachine[];
    checking: number[];
    canManage: boolean;
}>();

defineEmits<{ open: [machine: UpdatesMachine] }>();

const needsRestart = (m: UpdatesMachine) =>
    m.rebootRequired || m.staleServices > 0;

// A column every row would leave empty isn't drawn.
const anyRestart = computed(() => machines.some(needsRestart));
const anyChecked = computed(
    () => checking.length > 0 || machines.some((machine) => machine.checkedAt),
);

// The ones that need doing first.
const sorted = computed(() =>
    [...machines].sort(
        (a, b) =>
            b.security - a.security ||
            b.updates - a.updates ||
            Number(needsRestart(b)) - Number(needsRestart(a)) ||
            a.name.localeCompare(b.name),
    ),
);

function others(machine: UpdatesMachine): string | null {
    const count = machine.updates - machine.security;
    if (count <= 0) return null;
    if (machine.security > 0) {
        return trans('and :count other', { count: String(count) });
    }

    return count === 1
        ? trans('1 update')
        : trans(':count updates', { count: String(count) });
}

function restart(machine: UpdatesMachine): string | null {
    if (machine.rebootRequired) return trans('Whole machine');
    if (!machine.staleServices) return null;

    return machine.staleServices === 1
        ? trans('1 service')
        : trans(':count services', { count: String(machine.staleServices) });
}
</script>

<template>
    <DashTable>
        <template #head>
            <DashTh :width="300" first>{{ $t('Machine') }}</DashTh>
            <DashTh :width="260">{{ $t('Waiting') }}</DashTh>
            <DashTh v-if="anyRestart" :width="150">{{
                $t('Needs a restart')
            }}</DashTh>
            <DashTh v-if="anyChecked" :width="150">{{
                $t('Last checked')
            }}</DashTh>
            <DashTh fill />
        </template>
        <DashTr
            v-for="machine in sorted"
            :key="machine.id"
            clickable
            @click="$emit('open', machine)"
        >
            <DashTd first :height="60">
                <MachineRobot
                    :seed="machine.id"
                    :name="machine.name"
                    :icon-url="machine.iconUrl"
                    :asleep="!machineOnline(machine)"
                />
                <span class="flex min-w-0 flex-col">
                    <span
                        class="truncate font-medium tracking-[-0.01em] text-fg-primary"
                        >{{ machine.name }}</span
                    >
                    <span class="truncate text-[12px]/4 text-fg-tertiary">
                        <span
                            v-if="!machineOnline(machine)"
                            class="text-status-down"
                            >{{ $t('Offline') }}</span
                        >
                        {{
                            [!machineOnline(machine) && '·', machine.os]
                                .filter(Boolean)
                                .join(' ')
                        }}
                    </span>
                </span>
            </DashTd>
            <DashTd :height="60">
                <span v-if="!machine.checkedAt" class="text-fg-muted">{{
                    $t('Not checked yet')
                }}</span>
                <span v-else-if="!machine.updates" class="text-fg-muted">{{
                    $t('Up to date')
                }}</span>
                <span v-else class="tabular-nums">
                    <span
                        v-if="machine.security"
                        class="font-medium text-status-down"
                        >{{
                            $t(':count security', {
                                count: String(machine.security),
                            })
                        }}</span
                    >
                    {{ others(machine) }}
                </span>
            </DashTd>
            <DashTd v-if="anyRestart" :height="60">
                <span v-if="restart(machine)" class="text-status-pending">{{
                    restart(machine)
                }}</span>
                <span v-else class="text-fg-faint">–</span>
            </DashTd>
            <DashTd v-if="anyChecked" :height="60">
                <template v-if="checking.includes(machine.id)">
                    <SpinnerArc />
                    <span class="text-fg-tertiary">{{ $t('Checking…') }}</span>
                </template>
                <span
                    v-else-if="machine.checkedAt"
                    :class="
                        machineOnline(machine) && staleCheck(machine.checkedAt)
                            ? 'text-status-pending'
                            : 'text-fg-tertiary'
                    "
                    :title="new Date(machine.checkedAt).toLocaleString()"
                    >{{ daysAgo(machine.checkedAt) }}</span
                >
                <span v-else class="text-fg-faint">–</span>
            </DashTd>
            <DashTd :height="60" class="[&>div]:justify-end [&>div]:pr-4">
                <IconTip
                    v-if="
                        canManage && (machine.updates || needsRestart(machine))
                    "
                    :label="$t('This machine is offline')"
                    :hint="$t('It can update once it’s back.')"
                    :disabled="machineOnline(machine)"
                    stays
                >
                    <span @click.stop>
                        <DashButton
                            size="sm"
                            :label="
                                machine.updates ? $t('Update') : $t('Restart')
                            "
                            :disabled="!machineOnline(machine)"
                            @click="$emit('open', machine)"
                        />
                    </span>
                </IconTip>
            </DashTd>
        </DashTr>
    </DashTable>
</template>
