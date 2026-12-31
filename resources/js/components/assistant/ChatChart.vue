<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { LayoutDashboard, Search } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import AddToDashboard from '@/components/explore/AddToDashboard.vue';
import ChartBody from '@/components/explore/ChartBody.vue';
import ChartSkeleton from '@/components/explore/ChartSkeleton.vue';
import type { When } from '@/components/explore/explore';
import { exploreHref, lastOf } from '@/components/explore/explore';
import { useAnswer } from '@/components/explore/useAnswer';
import { moment } from '@/components/explore/why';
import type { DrawnChart } from '@/composables/useAssistant';
import { headers } from '@/lib/install';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';
import type { WorkspaceAccess } from '@/types';

/** A chart Murphy drew. It's live, and can be kept on a dashboard or opened to change. */
const { chart } = defineProps<{ chart: DrawnChart }>();

const page = usePage<{ workspaceAccess: WorkspaceAccess | null }>();
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);

const when = computed<When>(() =>
    'range' in chart
        ? { range: chart.range }
        : { from: chart.from, to: chart.to },
);
const time = computed(() => {
    const now = when.value;

    return 'range' in now
        ? lastOf(now.range)
        : trans(':from to :to', {
              from: moment(now.from),
              to: moment(now.to),
          });
});
const { said, error } = useAnswer(() => ({
    text: chart.text,
    ...when.value,
    compare: true,
}));

const long = computed(() => chart.chart === 'list' || chart.chart === 'table');
const adding = ref(false);
const dashboards = ref<{ id: number; name: string }[] | null>(null);
const fetching = ref(false);

async function keep(): Promise<void> {
    fetching.value = true;
    try {
        const response = await fetch(workspacePath('/monitors/dashboards'), {
            headers: headers(),
            credentials: 'same-origin',
        });
        if (!response.ok) throw new Error();
        dashboards.value = (
            (await response.json()) as {
                dashboards: { id: number; name: string }[];
            }
        ).dashboards;
        adding.value = true;
    } catch {
        toast.error(trans('Couldn’t load your dashboards. Try again.'));
    } finally {
        fetching.value = false;
    }
}

function open(): void {
    router.visit(exploreHref(chart.text, when.value, chart.chart));
}
</script>

<template>
    <figure
        class="flex min-w-0 flex-col overflow-hidden rounded-[12px] border-[0.5px] border-edge-tray bg-surface-tray-panel shadow-card"
    >
        <figcaption
            class="flex min-w-0 items-baseline gap-2 px-3.5 pt-2.5 pb-1"
        >
            <span
                class="min-w-0 truncate text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                :title="chart.title"
                >{{ chart.title }}</span
            >
            <span class="shrink-0 text-[12px]/5 text-fg-muted">{{ time }}</span>
        </figcaption>
        <div
            :class="[
                long
                    ? 'max-h-72 overflow-y-auto pb-1'
                    : chart.chart === 'number'
                      ? 'h-24'
                      : 'h-52 pt-1 pb-1',
            ]"
        >
            <ChartBody
                v-if="said && !error"
                :answer="said.answer"
                :chart="chart.chart"
                :source="undefined"
                :zoomable="false"
            />
            <p
                v-else-if="error"
                class="flex h-full min-h-20 items-center justify-center px-4 text-center text-[13px]/5 text-pretty text-fg-muted"
            >
                {{ error.message || $t('This chart didn’t load.') }}
            </p>
            <ChartSkeleton v-else class="min-h-28" :chart="chart.chart" />
        </div>
        <div
            class="flex flex-wrap items-center gap-1.5 border-t-[0.5px] border-edge-row px-2.5 py-2"
        >
            <DashButton
                size="sm"
                :icon="Search"
                :label="$t('Open in Explore')"
                @click="open"
            />
            <DashButton
                v-if="canManage"
                size="sm"
                :icon="LayoutDashboard"
                :label="$t('Add to dashboard')"
                :loading="fetching"
                @click="keep"
            />
        </div>
        <AddToDashboard
            v-if="dashboards"
            v-model:open="adding"
            :query="chart.query"
            :chart="chart.chart"
            :dashboards="dashboards"
            :suggested="chart.title"
        />
    </figure>
</template>
