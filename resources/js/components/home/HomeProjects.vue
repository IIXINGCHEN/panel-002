<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import HomeAllLink from '@/components/home/HomeAllLink.vue';
import {
    ago,
    logoName,
    stackLabel,
    stateBadge,
} from '@/components/projects/format';
import ProjectIcon from '@/components/projects/ProjectIcon.vue';
import type { Summary } from '@/components/projects/types';
import { onWorkspace } from '@/lib/workspaceRoute';
import projectRoutes from '@/routes/workspace/projects';

// The new dashboard's Home starts with what you run: each project, whether it's up, where it lives
// and when it was last deployed.
export type HomeProject = Summary & {
    uid: string;
    name: string;
    projectIcon: string | null;
};

const { projects, slug } = defineProps<{
    projects: { list: HomeProject[]; more: number };
    slug: string;
    canManage: boolean;
}>();

defineEmits<{ create: [] }>();

const all = computed(() => onWorkspace(projectRoutes.index(slug)).url);

function href(project: HomeProject): string {
    return onWorkspace(
        projectRoutes.show({ workspace: slug, project: project.uid }),
    ).url;
}

function open(project: HomeProject, event: MouseEvent): void {
    if (event.metaKey || event.ctrlKey) {
        window.open(href(project), '_blank');

        return;
    }
    router.visit(href(project));
}

/** What's in it, in words: "Postgres, Valkey". */
function works(project: HomeProject): string {
    const names = project.stack.map((item) =>
        item.kind === 'storage' ? trans('storage') : stackLabel(item),
    );

    return names.length
        ? trans('With :rest', { rest: [...new Set(names)].join(', ') })
        : '';
}

const grid =
    'grid grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)_minmax(0,1.2fr)_minmax(0,1fr)_110px] items-center gap-4 px-4 @max-[760px]:grid-cols-[minmax(0,1fr)_auto]';
</script>

<template>
    <DashTray icon="folder-fill" :title="$t('Projects')" class="@container">
        <template #actions>
            <HomeAllLink
                v-if="projects.list.length"
                :href="all"
                :label="$t('All projects')"
            />
        </template>

        <div v-if="projects.list.length" role="table">
            <div
                :class="grid"
                class="h-9 border-b-[0.5px] border-edge-row text-[12px]/4 text-fg-muted @max-[760px]:hidden"
                role="row"
            >
                <span role="columnheader">{{ $t('Project') }}</span>
                <span role="columnheader">{{ $t('Status') }}</span>
                <span role="columnheader">{{ $t('Domain') }}</span>
                <span role="columnheader">{{ $t('Machine') }}</span>
                <span role="columnheader" class="text-right">{{
                    $t('Last deployed')
                }}</span>
            </div>
            <div
                v-for="project in projects.list"
                :key="project.uid"
                :class="grid"
                class="min-h-14 cursor-pointer border-edge-row py-2.5 transition-colors not-last:border-b-[0.5px] hover:bg-surface-hover"
                role="row"
                @click="open(project, $event)"
            >
                <Link
                    :href="href(project)"
                    class="flex min-w-0 items-center gap-3 rounded-[4px] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                    role="cell"
                    @click.stop
                >
                    <ProjectIcon
                        :name="logoName(project.kind, null, project.image)"
                        :chosen="project.icon"
                        :favicon="project.projectIcon"
                        :size="20"
                    />
                    <span class="flex min-w-0 flex-col">
                        <span
                            class="truncate text-[13.5px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                            >{{ project.name }}</span
                        >
                        <span
                            v-if="works(project)"
                            class="truncate text-[12px]/4 text-fg-muted"
                            >{{ works(project) }}</span
                        >
                    </span>
                </Link>
                <span role="cell" class="flex">
                    <StatusBadge
                        v-if="project.state"
                        v-bind="stateBadge(project)"
                    />
                    <span v-else class="text-[12.5px]/4 text-fg-muted">{{
                        $t('Nothing in it yet')
                    }}</span>
                </span>
                <span
                    class="truncate text-[13px]/5 text-fg-secondary @max-[760px]:hidden"
                    role="cell"
                    >{{ project.domain ?? '–' }}</span
                >
                <span
                    class="flex min-w-0 items-center gap-2 text-[13px]/5 text-fg-secondary @max-[760px]:hidden"
                    role="cell"
                >
                    <template v-if="project.machine">
                        <BrandLogo
                            :name="project.machine.provider"
                            :size="16"
                            :fallback="false"
                        />
                        <span class="truncate">{{ project.machine.name }}</span>
                    </template>
                    <template v-else>–</template>
                </span>
                <span
                    class="truncate text-right text-[12.5px]/4 text-fg-tertiary @max-[760px]:hidden"
                    role="cell"
                    >{{ ago(project.at) || '–' }}</span
                >
            </div>
        </div>
        <div
            v-else
            class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 px-4 py-4"
        >
            <p class="max-w-xl text-[13px]/5 text-pretty text-fg-tertiary">
                {{
                    $t(
                        'A project is one app and what it needs to run, like its database and cache. They can be on different machines.',
                    )
                }}
            </p>
            <DashButton
                v-if="canManage"
                :icon="Plus"
                :label="$t('New project')"
                aria-haspopup="dialog"
                @click="$emit('create')"
            />
        </div>
        <Link
            v-if="projects.more"
            :href="all"
            class="border-t-[0.5px] border-edge-row px-4 py-2.5 text-[12px]/4 text-fg-tertiary transition-colors hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
            >{{ $t('+:count more', { count: String(projects.more) }) }}</Link
        >
    </DashTray>
</template>
