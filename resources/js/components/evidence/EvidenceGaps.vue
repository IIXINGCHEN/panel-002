<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import { onWorkspace } from '@/lib/workspaceRoute';
import backupRoutes from '@/routes/workspace/backups';
import memberRoutes from '@/routes/workspace/members';
import updateRoutes from '@/routes/workspace/updates';
import type { Workspace } from '@/types';
import type { EvidenceGap, EvidenceSummary } from './evidence';

const { gaps, summary, unprotected, toReview } = defineProps<{
    gaps: EvidenceGap[];
    summary: EvidenceSummary;
    /** Members with neither two-factor nor single sign-on. */
    unprotected: number;
    /** How many people and keys a review goes through. */
    toReview: number;
}>();

const emit = defineEmits<{ review: [] }>();

const page = usePage<{ workspace: Workspace }>();

type Row = { title: string; detail: string; action: string; href?: string };

const rows = computed<(Row & { key: EvidenceGap })[]>(() => {
    const slug = page.props.workspace.slug;
    const uncovered = summary.backups.machines - summary.backups.covered;
    const text: Record<EvidenceGap, Row> = {
        overdue: {
            title:
                summary.patches.overdue === 1
                    ? trans('1 security fix is past its target')
                    : trans(':count security fixes are past their target', {
                          count: String(summary.patches.overdue),
                      }),
            detail: trans('Install it, or be ready to say why it’s waiting.'),
            action: trans('See updates'),
            href: onWorkspace(updateRoutes.index(slug)).url,
        },
        twoFactor: {
            title:
                unprotected === 1
                    ? trans('1 member signs in without two-factor')
                    : trans(':count members sign in without two-factor', {
                          count: String(unprotected),
                      }),
            detail: trans(
                'Everyone turns it on for themselves, in their own security settings.',
            ),
            action: trans('See members'),
            href: onWorkspace(memberRoutes.index(slug)).url,
        },
        review: {
            title: trans('Nobody has reviewed who has access'),
            detail:
                toReview === 1
                    ? trans(
                          'There’s one person or key to go through. Most auditors want this every quarter.',
                      )
                    : trans(
                          'There are :count people and keys to go through. Most auditors want this every quarter.',
                          { count: String(toReview) },
                      ),
            action: trans('Start a review'),
        },
        backups: {
            title:
                uncovered === 1
                    ? trans('1 machine wasn’t backed up')
                    : trans(':count machines weren’t backed up', {
                          count: String(uncovered),
                      }),
            detail: trans(
                'Turn on a schedule, or say why it doesn’t need one.',
            ),
            action: trans('Set up backups'),
            href: onWorkspace(backupRoutes.index(slug)).url,
        },
        restores: {
            title: trans('No backup has been restored'),
            detail: trans('Restore one to show that your backups work.'),
            action: trans('See backups'),
            href: onWorkspace(backupRoutes.index(slug)).url,
        },
    };

    return gaps.map((key) => ({ key, ...text[key] }));
});
</script>

<template>
    <DashTray
        icon="info-fill"
        :title="$t('Sort these out first')"
        :meta="String(rows.length)"
    >
        <ul class="divide-y divide-edge">
            <li
                v-for="row in rows"
                :key="row.key"
                class="flex items-center gap-3 px-4 py-3"
            >
                <span
                    class="flex size-5 shrink-0 items-center justify-center"
                    aria-hidden="true"
                >
                    <span
                        class="size-2 rounded-full"
                        :class="
                            row.key === 'overdue'
                                ? 'bg-status-down'
                                : 'bg-status-pending'
                        "
                    />
                </span>
                <div class="flex min-w-0 grow flex-col">
                    <span class="text-[13px]/5 font-medium text-fg-primary">{{
                        row.title
                    }}</span>
                    <span class="text-[12px]/4 text-pretty text-fg-tertiary">{{
                        row.detail
                    }}</span>
                </div>
                <DashButton
                    size="sm"
                    class="shrink-0"
                    :href="row.href"
                    :label="row.action"
                    v-on="row.href ? {} : { click: () => emit('review') }"
                />
            </li>
        </ul>
    </DashTray>
</template>
