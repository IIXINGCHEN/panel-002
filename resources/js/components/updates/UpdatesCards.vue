<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashTray from '@/components/dash/DashTray.vue';
import GaugeDial from '@/components/dash/GaugeDial.vue';
import CardLine from '@/components/summary/CardLine.vue';
import type { CardLineState } from '@/components/summary/CardLine.vue';
import SeverityRing from '@/components/summary/SeverityRing.vue';
import StatGrid from '@/components/summary/StatGrid.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { severityColour, severityLabel, shortAgo } from './updates';
import type {
    RolloutDetail,
    SecuritySummary,
    UpdatesMachine,
    UpdatesSummary,
} from './updates';

const { summary, security, machines, rollout, checking } = defineProps<{
    summary: UpdatesSummary;
    security: SecuritySummary;
    machines: UpdatesMachine[];
    rollout: RolloutDetail | null;
    checking: number;
}>();

defineEmits<{ openRollout: [id: number] }>();

const checkedNote = computed(() => {
    if (checking > 0) {
        return checking === 1
            ? trans('checking 1 machine')
            : trans('checking :count machines', { count: String(checking) });
    }

    return summary.newestCheck
        ? trans('checked :when', { when: shortAgo(summary.newestCheck) })
        : trans('not checked yet');
});

const share = (part: number, whole: number) =>
    whole > 0 ? Math.min(100, (100 * part) / whole) : 0;

const stats = computed(
    () =>
        [
            { label: trans('Packages'), value: summary.packages },
            {
                label: trans('Machines'),
                value: summary.machines,
                unit: trans('of :total', { total: String(summary.total) }),
            },
            {
                label: trans('Restarts'),
                value: summary.restartNeeded,
                title: trans(
                    'Machines that need a restart, of the machine or of some services, to finish updating',
                ),
            },
            {
                label: trans('Held'),
                value: summary.held,
                title: trans('Packages held back on at least one machine'),
            },
        ] as const,
);

const levels = computed(() =>
    (['critical', 'high', 'medium'] as const).map((severity) => {
        const level = security.levels[severity];
        const where =
            level.packages.length === 1
                ? trans('in :name', { name: level.packages[0] })
                : trans('in :count packages', {
                      count: String(level.packages.length),
                  });

        return {
            severity,
            label: severityLabel(severity),
            colour: severityColour[severity],
            share: security.cves > 0 ? level.cves / security.cves : 0,
            count:
                level.cves === 1
                    ? trans('1 CVE')
                    : trans(':count CVEs', { count: String(level.cves) }),
            detail:
                level.cves === 0
                    ? trans('none known')
                    : level.exploited
                      ? trans(':where, :count exploited', {
                            where,
                            count: String(level.exploited),
                        })
                      : where,
        };
    }),
);

const { isNew } = useDashboardDesign();

const SHOWN = 3;
const insecure = computed(() =>
    machines
        .filter((machine) => machine.security > 0)
        .sort(
            (a, b) => b.security - a.security || a.name.localeCompare(b.name),
        ),
);
/** With no CVEs known there are no severities to show, so the card says where the updates are. */
const byMachine = computed(
    () => isNew.value && security.cves === 0 && insecure.value.length > 0,
);

const securityNote = computed(() =>
    security.updates === 0
        ? trans('nothing waiting')
        : trans(':updates updates in :packages packages', {
              updates: String(security.updates),
              packages: String(security.packages),
          }),
);

type Line = {
    key: string;
    state: CardLineState;
    label: string;
    value?: string;
};

const lines = computed<Line[]>(() => {
    if (!rollout) return [];
    const targets = rollout.machines;
    const running: Line[] = targets
        .filter((t) => t.state === 'running')
        .map((t) => ({
            key: `r${t.machineId}`,
            state: 'running',
            label: t.rebootJobId
                ? trans('Restarting :name…', { name: t.name })
                : trans('Installing on :name…', { name: t.name }),
        }));
    const finished: Line[] = targets
        .filter((t) => ['done', 'failed', 'skipped'].includes(t.state))
        .sort((a, b) => (b.finishedAt ?? '').localeCompare(a.finishedAt ?? ''))
        .map((t) => ({
            key: `f${t.machineId}`,
            state: t.state as CardLineState,
            label: t.name,
            value:
                t.state === 'done'
                    ? t.installed.length === 1
                        ? trans('1 update')
                        : trans(':count updates', {
                              count: String(t.installed.length),
                          })
                    : t.state === 'failed'
                      ? trans('failed')
                      : trans('skipped'),
        }));
    const waiting = targets.filter((t) => t.state === 'pending');
    const tail: Line[] = waiting.length
        ? [
              {
                  key: 'waiting',
                  state: 'waiting',
                  label: trans(':count waiting', {
                      count: String(waiting.length),
                  }),
                  value: trans('next: :name', { name: waiting[0].name }),
              },
          ]
        : [];

    return [
        ...running,
        ...finished.slice(0, Math.max(0, 5 - running.length - tail.length)),
        ...tail,
    ].slice(0, 5);
});

const rolloutNote = computed(() => {
    if (!rollout) return null;
    if (rollout.state === 'pending' && rollout.scheduledFor) {
        return trans('starts :when', {
            when: new Date(rollout.scheduledFor).toLocaleString(undefined, {
                weekday: 'short',
                hour: '2-digit',
                minute: '2-digit',
            }),
        });
    }

    return trans(':finished of :total done', {
        finished: String(rollout.finished - rollout.skipped),
        total: String(rollout.total),
    });
});
</script>

<template>
    <div
        class="grid grid-cols-1 gap-3 px-5 pt-3.5 pb-1 md:grid-cols-2 xl:flex xl:items-stretch xl:[&>*]:min-h-[214px]"
    >
        <DashTray
            icon="update-fill"
            :title="$t('Updates')"
            class="shrink-0 md:col-span-2 xl:w-[480px]"
            panel-class="px-[18px] py-3"
        >
            <template #meta>
                <span class="text-fg-tertiary">{{ checkedNote }}</span>
            </template>
            <div class="flex items-center gap-[18px]">
                <GaugeDial
                    :value="share(summary.machines, summary.total)"
                    :readout="String(summary.updates)"
                    :label="$t('Waiting')"
                    tone="amber"
                />
                <GaugeDial
                    :value="share(summary.security, summary.updates)"
                    :readout="String(summary.security)"
                    :label="$t('Security')"
                    tone="red"
                />
                <StatGrid :stats="[...stats]" class="max-sm:hidden" />
            </div>
        </DashTray>

        <DashTray
            icon="lock-fill"
            :title="$t('Security')"
            class="min-w-0 flex-1"
            panel-class="gap-2.5 px-[18px] py-3"
        >
            <template #meta>
                <span class="text-fg-tertiary">{{ securityNote }}</span>
            </template>
            <template v-if="byMachine">
                <div
                    v-for="machine in insecure.slice(0, SHOWN)"
                    :key="machine.id"
                    class="flex items-start gap-3"
                >
                    <span class="pt-0.5">
                        <BrandLogo :name="machine.provider" />
                    </span>
                    <span class="flex min-w-0 flex-col">
                        <span
                            class="truncate text-[13px]/[18px] font-medium tracking-[-0.01em] text-fg-primary"
                            >{{ machine.name }}</span
                        >
                        <span class="text-[13px]/5 text-fg-secondary">{{
                            machine.security === 1
                                ? $t('1 security update')
                                : $t(':count security updates', {
                                      count: String(machine.security),
                                  })
                        }}</span>
                    </span>
                </div>
                <span
                    v-if="insecure.length > SHOWN"
                    class="text-[12px]/4 text-fg-tertiary"
                    >{{
                        $t(':count more', {
                            count: String(insecure.length - SHOWN),
                        })
                    }}</span
                >
            </template>
            <p
                v-else-if="isNew && security.cves === 0"
                class="text-[13px]/5 text-pretty text-fg-tertiary"
            >
                {{ $t('No security updates are waiting on any machine.') }}
            </p>
            <div
                v-for="level in byMachine || (isNew && !security.cves)
                    ? []
                    : levels"
                :key="level.severity"
                class="flex items-start gap-3"
            >
                <span class="pt-px">
                    <SeverityRing :value="level.share" :colour="level.colour" />
                </span>
                <span class="flex min-w-0 flex-col">
                    <span
                        class="text-[13px]/[18px] font-medium tracking-[-0.01em] text-fg-primary"
                        >{{ level.label }}</span
                    >
                    <span
                        class="flex min-w-0 gap-1 text-[13px]/5 tracking-[-0.005em] whitespace-nowrap"
                    >
                        <span class="text-fg-secondary">{{ level.count }}</span>
                        <span class="truncate text-fg-tertiary">{{
                            level.detail
                        }}</span>
                    </span>
                </span>
            </div>
        </DashTray>

        <DashTray
            v-if="rollout"
            icon="upload-fill"
            :title="isNew ? $t('Rollouts') : rollout.name"
            class="relative min-w-0 flex-1 transition-colors hover:border-edge-control"
            panel-class="gap-2.5 px-[18px] py-3"
        >
            <template #meta>
                <span class="text-fg-tertiary">{{ rolloutNote }}</span>
            </template>
            <button
                type="button"
                class="absolute inset-0 cursor-pointer rounded-[14px] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                :aria-label="
                    $t('Open the :name rollout', { name: rollout.name })
                "
                @click="$emit('openRollout', rollout.id)"
            />
            <span
                v-if="isNew"
                class="truncate text-[13px]/[18px] font-medium tracking-[-0.01em] text-fg-primary"
                :title="rollout.name"
                >{{ rollout.name }}</span
            >
            <CardLine
                v-for="line in lines"
                :key="line.key"
                :state="line.state"
                :label="line.label"
                :value="line.value"
            />
        </DashTray>
        <DashTray
            v-else
            icon="upload-fill"
            :title="$t('Rollouts')"
            class="min-w-0 flex-1"
            panel-class="px-[18px] py-3"
        >
            <template #meta>
                <span class="text-fg-tertiary">{{ $t('none yet') }}</span>
            </template>
            <p class="text-[13px]/5 text-pretty text-fg-tertiary">
                {{
                    $t(
                        'Pick packages below and roll them out to every machine that has them, all at once or a few at a time. Progress shows here.',
                    )
                }}
            </p>
        </DashTray>
    </div>
</template>
