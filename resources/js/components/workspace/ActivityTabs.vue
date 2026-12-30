<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import DashTab from '@/components/dash/DashTab.vue';
import DashTabs from '@/components/dash/DashTabs.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { onWorkspace } from '@/lib/workspaceRoute';
import activityRoutes from '@/routes/workspace/activity';
import evidenceRoutes from '@/routes/workspace/evidence';
import fixesRoutes from '@/routes/workspace/fixes';
import type { Workspace, WorkspaceAccess } from '@/types';

// Everything that happened, and what the agent looked into. Evidence has its own row in the new
// dashboard's sidebar; the original has no such row, so it stays a tab there.
const { active } = defineProps<{ active: 'activity' | 'fixes' | 'evidence' }>();

const { isNew } = useDashboardDesign();
const page = usePage<{
    workspace: Workspace;
    workspaceAccess: WorkspaceAccess | null;
}>();
const slug = computed(() => page.props.workspace.slug);
const canSeeEvidence = computed(
    () =>
        !isNew.value &&
        (page.props.workspaceAccess?.permissions.includes('manage-settings') ??
            false),
);
</script>

<template>
    <DashTabs>
        <DashTab
            :label="$t('Activity')"
            icon="activity-fill"
            :active="active === 'activity'"
            :href="onWorkspace(activityRoutes.index(slug)).url"
        />
        <DashTab
            :label="$t('Fixes')"
            icon="sparkle-fill"
            :active="active === 'fixes'"
            :href="onWorkspace(fixesRoutes.index(slug)).url"
        />
        <DashTab
            v-if="canSeeEvidence"
            :label="$t('Evidence')"
            icon="lock-fill"
            :active="active === 'evidence'"
            :href="onWorkspace(evidenceRoutes.index(slug)).url"
        />
    </DashTabs>
</template>
