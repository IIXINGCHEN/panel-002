<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import DashTray from '@/components/dash/DashTray.vue';
import type { HomeOverview } from '@/components/home/home';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';
import monitorsRoutes from '@/routes/workspace/monitors';
import servicesRoutes from '@/routes/workspace/services';
import type { Workspace } from '@/types';

const { overview, workspace, licenseMachines } = defineProps<{
    overview: HomeOverview;
    workspace: Workspace;
    licenseMachines?: {
        allowed: number;
        connected: number;
        over: number;
    } | null;
}>();

const page = usePage<{ workspace: { slug: string } }>();
const slug = computed(() => page.props.workspace.slug);

type Figure = {
    key: string;
    label: string;
    icon: FilledIconName;
    value: string;
    suffix?: string;
    foot: string;
    tone?: 'red' | 'blue';
    href: string;
};

const tones = {
    red: 'text-status-down',
    blue: 'text-status-deploying',
};

function allowance(): string {
    const count = String(overview.machines);
    if (licenseMachines) {
        return trans(':count of :limit in your license', {
            count,
            limit: String(licenseMachines.allowed),
        });
    }
    const limit = workspace.billing.machineLimit;
    if (limit === null) {
        return trans('All online');
    }

    return workspace.billing.selfHosted
        ? trans(':count of :limit on this install', {
              count,
              limit: String(limit),
          })
        : trans(':count of :limit included', {
              count,
              limit: String(limit),
          });
}

function machinesFoot(): Pick<Figure, 'foot' | 'tone'> {
    const { offline, connecting } = overview;
    if (offline.length === 1) {
        return {
            foot: trans(':name is offline', { name: offline[0] }),
            tone: 'red',
        };
    }
    if (offline.length === 2) {
        return {
            foot: trans(':first and :second are offline', {
                first: offline[0],
                second: offline[1],
            }),
            tone: 'red',
        };
    }
    if (offline.length > 2) {
        return {
            foot: trans(':count are offline', {
                count: String(offline.length),
            }),
            tone: 'red',
        };
    }
    if (connecting > 0) {
        return {
            foot:
                connecting === 1
                    ? trans('1 is connecting')
                    : trans(':count are connecting', {
                          count: String(connecting),
                      }),
            tone: 'blue',
        };
    }

    return { foot: allowance() };
}

function servicesFoot(): Pick<Figure, 'foot' | 'tone'> {
    const { services, running, serviceProblems } = overview;
    if (serviceProblems > 0) {
        return {
            foot:
                serviceProblems === 1
                    ? trans('1 has a problem')
                    : trans(':count have problems', {
                          count: String(serviceProblems),
                      }),
            tone: 'red',
        };
    }
    if (services === 0) {
        return { foot: trans('No services yet') };
    }

    if (overview.offline.length > 0) {
        return { foot: trans('Offline machines aren’t counted') };
    }

    return {
        foot:
            running < services
                ? trans(':count stopped', { count: String(services - running) })
                : trans('All running'),
    };
}

function uptimeFoot(): Pick<Figure, 'foot' | 'tone'> {
    const { monitors, monitorsDown } = overview;
    if (monitors === 0) {
        return { foot: trans('No monitors yet') };
    }
    const count =
        monitors === 1
            ? trans('1 monitor')
            : trans(':count monitors', { count: String(monitors) });

    return monitorsDown > 0
        ? {
              foot: trans(':monitors, :down down', {
                  monitors: count,
                  down: String(monitorsDown),
              }),
              tone: 'red',
          }
        : { foot: trans(':monitors, all up', { monitors: count }) };
}

function percent(value: number): string {
    if (value >= 100) return '100%';

    return `${(Math.floor(value * 100) / 100).toFixed(2)}%`;
}

// Uptime and CPU only once there's something to say: a dash in a box tells nobody anything.
const figures = computed<Figure[]>(() =>
    allFigures.value.filter(
        (figure) =>
            !(figure.key === 'uptime' && overview.uptime === null) &&
            !(figure.key === 'cpu' && overview.averageCpu === null),
    ),
);

const allFigures = computed<Figure[]>(() => [
    {
        key: 'machines',
        label: trans('Machines'),
        icon: 'machines-fill',
        value: String(overview.online),
        suffix: trans('of :count', { count: String(overview.machines) }),
        ...machinesFoot(),
        href: onWorkspace(machinesRoutes.index(slug.value)).url,
    },
    {
        key: 'services',
        label: trans('Services'),
        icon: 'layers-fill',
        value: String(overview.running),
        suffix: trans('of :count running', {
            count: String(overview.services),
        }),
        ...servicesFoot(),
        href: onWorkspace(servicesRoutes.index(slug.value)).url,
    },
    {
        key: 'uptime',
        label: trans('Uptime, 30 days'),
        icon: 'monitors-fill',
        value: overview.uptime === null ? '–' : percent(overview.uptime),
        ...uptimeFoot(),
        href: onWorkspace(monitorsRoutes.index(slug.value)).url,
    },
    {
        key: 'cpu',
        label: trans('Average CPU'),
        icon: 'activity-fill',
        value: overview.averageCpu === null ? '–' : `${overview.averageCpu}%`,
        foot:
            overview.reporting > 0
                ? overview.reporting === 1
                    ? trans('across 1 machine')
                    : trans('across :count machines', {
                          count: String(overview.reporting),
                      })
                : trans('No readings yet'),
        href: onWorkspace(machinesRoutes.index(slug.value)).url,
    },
]);
</script>

<template>
    <DashTray icon="house-fill" :title="$t('Overview')">
        <template v-if="overview.online > 0" #meta>{{ $t('live') }}</template>
        <div class="@container">
            <dl
                class="grid grid-cols-2"
                :class="{
                    '@3xl:grid-cols-4': figures.length === 4,
                    '@3xl:grid-cols-3': figures.length === 3,
                }"
            >
                <div
                    v-for="figure in figures"
                    :key="figure.key"
                    class="relative flex min-w-0 flex-col border-(color:--light-e3) px-4 py-3.5 transition-colors hover:bg-surface-hover @max-3xl:odd:border-r-[0.5px] @3xl:not-last:border-r-[0.5px] dark:border-edge-row"
                    :class="{
                        '@max-3xl:[&:nth-child(-n+2)]:border-b-[0.5px]':
                            figures.length > 2,
                    }"
                >
                    <dt
                        class="flex min-w-0 items-center gap-[7px] text-[13px]/5 tracking-[-0.005em] text-fg-secondary"
                    >
                        <FilledIcon
                            :name="figure.icon"
                            :size="14"
                            class="text-fg-muted"
                        />
                        <Link
                            :href="figure.href"
                            class="truncate after:absolute after:inset-0 focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-(--ds-ring)"
                            >{{ figure.label }}</Link
                        >
                    </dt>
                    <dd class="mt-2 flex min-w-0 items-baseline gap-[5px]">
                        <span
                            class="text-[24px]/8 tracking-[-0.02em] text-fg-primary"
                            >{{ figure.value }}</span
                        >
                        <span
                            v-if="figure.suffix"
                            class="truncate text-[13px]/5 tracking-[-0.005em] text-fg-muted"
                            >{{ figure.suffix }}</span
                        >
                    </dd>
                    <dd
                        class="mt-2.5 truncate text-[12px]/4 tracking-[-0.005em]"
                        :class="
                            figure.tone ? tones[figure.tone] : 'text-fg-muted'
                        "
                    >
                        {{ figure.foot }}
                    </dd>
                </div>
            </dl>
        </div>
    </DashTray>
</template>
