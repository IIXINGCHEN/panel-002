<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { DeployRow } from '@/components/apps/appTypes';
import { triggerLabel } from '@/components/apps/appTypes';
import DashTray from '@/components/dash/DashTray.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import { deployBadge, deployUrl } from '@/lib/deployment';
import { timeAgo } from '@/lib/timeAgo';

export type HomeDeploy = Pick<
    DeployRow,
    | 'id'
    | 'kind'
    | 'state'
    | 'phase'
    | 'progress'
    | 'trigger'
    | 'by'
    | 'createdAt'
> & {
    name: string;
    machine: string;
    machineId: number;
    serviceKey: string | null;
};

defineProps<{ slug: string; deploys: HomeDeploy[] }>();
</script>

<template>
    <DashTray icon="history" :title="$t('Recent deploys')">
        <ol v-if="deploys.length" class="divide-y divide-edge">
            <li v-for="deploy in deploys" :key="deploy.id">
                <component
                    :is="deploy.serviceKey ? Link : 'div'"
                    :href="
                        deploy.serviceKey
                            ? deployUrl(
                                  slug,
                                  deploy.machineId,
                                  deploy.serviceKey,
                              )
                            : undefined
                    "
                    class="flex items-center gap-3 px-4 py-3 text-[13px]/5"
                    :class="{ 'hover:bg-surface-hover': deploy.serviceKey }"
                >
                    <div class="min-w-0 grow">
                        <div class="truncate font-medium">
                            {{ deploy.name }}
                        </div>
                        <div class="truncate text-fg-muted">
                            {{ deploy.machine }} ·
                            {{ triggerLabel(deploy.trigger, deploy.kind) }}
                            <template v-if="deploy.by">
                                · {{ deploy.by }}</template
                            >
                        </div>
                    </div>
                    <div
                        class="flex shrink-0 flex-col items-end gap-1 @xl:flex-row @xl:items-center @xl:gap-4"
                    >
                        <StatusBadge v-bind="deployBadge(deploy)" />
                        <span
                            class="text-[12px] text-fg-muted @xl:w-28 @xl:text-right"
                        >
                            {{ timeAgo(deploy.createdAt) }}
                        </span>
                    </div>
                </component>
            </li>
        </ol>
        <p v-else class="px-4 py-10 text-center text-[13px]/5 text-fg-muted">
            {{ $t('No deploys yet.') }}
        </p>
    </DashTray>
</template>
