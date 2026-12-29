<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import type { HomeOverview } from '@/components/home/home';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';
import monitorsRoutes from '@/routes/workspace/monitors';
import servicesRoutes from '@/routes/workspace/services';

// The new dashboard's Home: a few figures beside the greeting. Uptime and CPU show once there's
// something to say.
const { overview } = defineProps<{ overview: HomeOverview }>();

const page = usePage<{ workspace: { slug: string } }>();

type Figure = {
    key: string;
    label: string;
    value: string;
    href: string;
    bad?: boolean;
};

function percent(value: number): string {
    return value >= 100
        ? '100%'
        : `${(Math.floor(value * 100) / 100).toFixed(2)}%`;
}

const figures = computed<Figure[]>(() => {
    const slug = page.props.workspace.slug;
    const list: Figure[] = [
        {
            key: 'machines',
            label: trans('Machines online'),
            value: `${overview.online}/${overview.machines}`,
            href: onWorkspace(machinesRoutes.index(slug)).url,
            bad: overview.offline.length > 0,
        },
        {
            key: 'services',
            label: trans('Services running'),
            value: `${overview.running}/${overview.services}`,
            href: onWorkspace(servicesRoutes.index(slug)).url,
            bad: overview.serviceProblems > 0,
        },
    ];
    if (overview.uptime !== null) {
        list.push({
            key: 'uptime',
            label: trans('Uptime, 30 days'),
            value: percent(overview.uptime),
            href: onWorkspace(monitorsRoutes.index(slug)).url,
            bad: overview.monitorsDown > 0,
        });
    }
    if (overview.averageCpu !== null) {
        list.push({
            key: 'cpu',
            label: trans('Average CPU'),
            value: `${overview.averageCpu}%`,
            href: onWorkspace(machinesRoutes.index(slug)).url,
        });
    }

    return list;
});
</script>

<template>
    <dl class="flex flex-wrap gap-x-8 gap-y-3">
        <div
            v-for="figure in figures"
            :key="figure.key"
            class="relative flex flex-col-reverse gap-0.5"
        >
            <dt class="text-[12.5px]/4 whitespace-nowrap text-fg-muted">
                <Link
                    :href="figure.href"
                    class="rounded-[4px] transition-colors after:absolute after:inset-0 hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                    >{{ figure.label }}</Link
                >
            </dt>
            <dd
                class="text-[17px]/6 font-medium tracking-[-0.015em] tabular-nums"
                :class="figure.bad ? 'text-status-down' : 'text-fg-primary'"
            >
                {{ figure.value }}
            </dd>
        </div>
    </dl>
</template>
