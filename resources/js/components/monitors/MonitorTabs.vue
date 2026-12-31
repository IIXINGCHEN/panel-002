<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import DashTab from '@/components/dash/DashTab.vue';
import DashTabs from '@/components/dash/DashTabs.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { onWorkspace } from '@/lib/workspaceRoute';
import alertsRoutes from '@/routes/workspace/alerts';
import dashboardsRoutes from '@/routes/workspace/dashboards';
import exploreRoutes from '@/routes/workspace/explore';
import logsRoutes from '@/routes/workspace/logs';
import monitorsRoutes from '@/routes/workspace/monitors';
import settingsRoutes from '@/routes/workspace/settings';
import telemetryRoutes from '@/routes/workspace/telemetry';
import tracesRoutes from '@/routes/workspace/traces';

export type MonitorTab =
    | 'monitors'
    | 'incidents'
    | 'dashboards'
    | 'explore'
    | 'alerts'
    | 'logs'
    | 'traces'
    | 'telemetry';

const { active, local = false } = defineProps<{
    active: MonitorTab;
    local?: boolean;
}>();

const emit = defineEmits<{ select: [tab: 'monitors' | 'incidents'] }>();

const { isNew } = useDashboardDesign();
const page = usePage<{ workspace: { slug: string } }>();
const slug = computed(() => page.props.workspace.slug);

const monitorsHref = computed(
    () => onWorkspace(monitorsRoutes.index(slug.value)).url,
);
const incidentsHref = computed(
    () =>
        onWorkspace(
            monitorsRoutes.index(slug.value, { query: { tab: 'incidents' } }),
        ).url,
);
const dashboardsHref = computed(
    () => onWorkspace(dashboardsRoutes.index(slug.value)).url,
);
const exploreHref = computed(
    () => onWorkspace(exploreRoutes.index(slug.value)).url,
);
const alertsHref = computed(
    () => onWorkspace(alertsRoutes.index(slug.value)).url,
);
const logsHref = computed(() => onWorkspace(logsRoutes.index(slug.value)).url);
const tracesHref = computed(
    () => onWorkspace(tracesRoutes.index(slug.value)).url,
);
const telemetryHref = computed(
    () => onWorkspace(telemetryRoutes.index(slug.value)).url,
);
const statusPageHref = computed(
    () => onWorkspace(settingsRoutes.statusPage(slug.value)).url,
);

function pick(tab: 'monitors' | 'incidents', event: MouseEvent): void {
    if (!local) return;
    event.preventDefault();
    emit('select', tab);
}
</script>

<template>
    <DashTabs>
        <DashTab
            :label="$t('Monitors')"
            icon="monitors-fill"
            :active="active === 'monitors'"
            :href="local ? undefined : monitorsHref"
            @click="pick('monitors', $event)"
        />
        <DashTab
            :label="$t('Incidents')"
            :icon="isNew ? 'history' : 'activity-fill'"
            :active="active === 'incidents'"
            :href="local ? undefined : incidentsHref"
            @click="pick('incidents', $event)"
        />
        <DashTab
            :label="$t('Dashboards')"
            icon="layout-grid"
            :active="active === 'dashboards'"
            :href="dashboardsHref"
        />
        <DashTab
            :label="$t('Explore')"
            icon="search-fill"
            :active="active === 'explore'"
            :href="exploreHref"
        />
        <DashTab
            :label="$t('Alerts')"
            icon="mail-fill"
            :active="active === 'alerts'"
            :href="alertsHref"
        />
        <DashTab
            :label="$t('Logs')"
            icon="file-fill"
            :active="active === 'logs'"
            :href="logsHref"
        />
        <DashTab
            :label="$t('Traces')"
            icon="layers-fill"
            :active="active === 'traces'"
            :href="tracesHref"
        />
        <DashTab
            :label="$t('Telemetry')"
            icon="plug"
            :active="active === 'telemetry'"
            :href="telemetryHref"
        />
        <DashTab
            :label="$t('Status page')"
            icon="globe-fill"
            :href="statusPageHref"
        />
    </DashTabs>
</template>
