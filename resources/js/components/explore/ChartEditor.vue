<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import ChartBody from '@/components/explore/ChartBody.vue';
import ChartSkeleton from '@/components/explore/ChartSkeleton.vue';
import ChartPicker from '@/components/explore/ChartPicker.vue';
import { EXAMPLES } from '@/components/explore/examples';
import type {
    ChartKind,
    Query,
    SourceInfo,
    Tile,
    When,
} from '@/components/explore/explore';
import { kindsFor, ranges, ready, titleOf } from '@/components/explore/explore';
import type { PickOption } from '@/components/explore/PickMenu.vue';
import PickMenu from '@/components/explore/PickMenu.vue';
import QueryBuilder from '@/components/explore/QueryBuilder.vue';
import QueryEditor from '@/components/explore/QueryEditor.vue';
import { useAnswer } from '@/components/explore/useAnswer';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SelectMenu } from '@/components/ui/select';
import AppButton from '@/components/workspace/AppButton.vue';

/** A chart on a dashboard: what it shows, how it's drawn, and a look at it before it goes on. */
const { sources, tile, when } = defineProps<{
    sources: SourceInfo[];
    /** The one being changed, or null for a new one. */
    tile: Tile | null;
    /** What the dashboard is looking at. */
    when: When;
}>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ done: [tile: Omit<Tile, 'id'>] }>();

const FIRST: Query = {
    source: 'machines',
    show: ['avg(cpu)'],
    where: [],
    by: ['machine'],
    order: 'desc',
    limit: 10,
};

const mode = ref<'build' | 'write'>('build');
const title = ref('');
const about = ref('');
const chart = ref<ChartKind>('line');
const range = ref('');
const query = ref<Query>(FIRST);
/** Set while the question is text: an example, or something they wrote. */
const text = ref<string | null>(null);
const written = ref('');

watch(
    open,
    (is) => {
        if (!is) return;
        mode.value = 'build';
        title.value = tile?.title ?? '';
        about.value = tile?.about ?? '';
        chart.value = tile?.chart ?? 'line';
        range.value = tile?.range ?? '';
        query.value = tile?.query ?? FIRST;
        text.value = null;
        written.value = '';
    },
    { immediate: true },
);

const { said, error, loading, again } = useAnswer(
    () =>
        !open.value
            ? null
            : {
                  ...(text.value === null
                      ? { query: ready(query.value) }
                      : { text: text.value }),
                  ...(range.value ? { range: range.value } : when),
              },
    200,
);
watch(said, (one) => {
    if (!one) return;
    if (text.value !== null) {
        query.value = one.query;
        // "last 7d" in the text is this chart's own time.
        if (one.range) range.value = one.range;
    }
    if (mode.value === 'build' || written.value === '') {
        written.value = one.text;
    }
});

const source = computed(() =>
    sources.find((one) => one.key === said.value?.query.source),
);
const kinds = computed(() =>
    said.value ? kindsFor(said.value.query, source.value) : [],
);
const drawn = computed<ChartKind>(() =>
    kinds.value.includes(chart.value)
        ? chart.value
        : (kinds.value[0] ?? chart.value),
);
const usual = computed(() =>
    said.value ? titleOf(said.value.answer, source.value) : '',
);

const examples = computed<PickOption[]>(() =>
    sources.flatMap((one) =>
        (EXAMPLES[one.key] ?? []).map((example, i) => ({
            value: `${one.key}:${i}`,
            label: trans(example.title),
            group: trans(one.label),
        })),
    ),
);
const rangeOptions = computed(() => [
    { value: '', label: trans('The dashboard’s time') },
    ...ranges().map((one) => ({
        value: one.value,
        label:
            one.value === '1h'
                ? trans('Always the last hour')
                : trans('Always the last :time', { time: one.label }),
    })),
]);

function start(value: string): void {
    const [key, i] = value.split(':');
    const one = EXAMPLES[key]?.[Number(i)];
    if (!one) return;
    text.value = one.text;
    written.value = one.text;
    chart.value = one.chart;
    if (title.value === '') title.value = trans(one.title);
}

function build(next: Query): void {
    query.value = next;
    text.value = null;
}

function run(): void {
    if (text.value === written.value) again();
    else text.value = written.value;
}

function setMode(next: 'build' | 'write'): void {
    if (next === 'build' && written.value !== (said.value?.text ?? '')) run();
    mode.value = next;
}

/** What's written and not run yet isn't what's shown, so it can't go on. */
const settled = computed(
    () =>
        !!said.value &&
        !error.value &&
        !loading.value &&
        (mode.value === 'build' ||
            written.value === said.value.text ||
            written.value === text.value),
);

function finish(): void {
    if (!said.value) return;
    const number = drawn.value === 'number';
    emit('done', {
        kind: 'chart',
        title: title.value.trim() || usual.value,
        chart: drawn.value,
        query: said.value.query,
        range: range.value || null,
        ...(about.value.trim() ? { about: about.value.trim() } : {}),
        w: tile?.w ?? (number ? 3 : 6),
        h: tile?.h ?? (number ? 2 : 4),
    });
    open.value = false;
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal max-h-[92dvh] gap-0 overflow-y-auto p-0 font-ui text-foreground sm:max-w-3xl"
        >
            <div class="flex items-start gap-3 px-5 pt-5 pr-12">
                <div class="flex min-w-0 flex-1 flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        tile ? $t('Edit chart') : $t('Add a chart')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                        >{{
                            $t(
                                'Pick what to look at, or start from an example.',
                            )
                        }}</DialogDescription
                    >
                </div>
            </div>
            <div class="flex flex-col gap-4 p-5">
                <div class="flex flex-wrap items-center gap-2">
                    <PickMenu
                        :options="examples"
                        :label="$t('Start from')"
                        :placeholder="$t('Find an example')"
                        wide
                        @pick="start"
                    >
                        <template #trigger>
                            <DashButton size="sm" :label="$t('Examples')" />
                        </template>
                    </PickMenu>
                    <span class="flex-1" />
                    <FilterPills
                        :model-value="mode"
                        :options="[
                            { value: 'build', label: $t('Pick') },
                            { value: 'write', label: $t('Write') },
                        ]"
                        :label="$t('How to ask')"
                        @update:model-value="setMode"
                    />
                </div>
                <div>
                    <QueryBuilder
                        v-if="mode === 'build'"
                        :model-value="query"
                        :sources="sources"
                        @update:model-value="build"
                    />
                    <QueryEditor
                        v-else
                        v-model="written"
                        :sources="sources"
                        :error="error?.message ?? null"
                        :at="written === text ? (error?.at ?? null) : null"
                        @run="run"
                    />
                    <DashButton
                        v-if="mode === 'write'"
                        size="sm"
                        class="mt-2"
                        :label="$t('Run')"
                        @click="run"
                    />
                    <p
                        v-else-if="error"
                        class="mt-2 text-[12.5px]/5 text-status-down"
                        role="alert"
                    >
                        {{ error.message }}
                    </p>
                </div>
                <div
                    class="rounded-[10px] border border-(--ds-border) bg-surface-tray-panel"
                >
                    <div class="flex items-center gap-2 p-2 pl-3.5">
                        <span
                            class="min-w-0 flex-1 truncate text-[13px]/5 font-medium text-fg-primary"
                            >{{ title || usual }}</span
                        >
                        <ChartPicker
                            :model-value="drawn"
                            :kinds="kinds"
                            @update:model-value="chart = $event"
                        />
                    </div>
                    <div
                        class="h-60 overflow-y-auto pb-2 transition-opacity"
                        :class="loading && said ? 'opacity-55' : ''"
                    >
                        <ChartBody
                            v-if="said"
                            :answer="said.answer"
                            :chart="drawn"
                            :source="source"
                            :zoomable="false"
                        />
                        <ChartSkeleton v-else-if="loading" :chart="chart" />
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3 max-sm:grid-cols-1">
                    <label class="flex flex-col gap-1.5">
                        <span
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('Title') }}</span
                        >
                        <Input
                            v-model="title"
                            maxlength="100"
                            autocomplete="off"
                            :placeholder="usual"
                        />
                    </label>
                    <div class="flex flex-col gap-1.5">
                        <label
                            for="tile-range"
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('Time') }}</label
                        >
                        <SelectMenu
                            id="tile-range"
                            v-model="range"
                            :options="rangeOptions"
                            class="ds-raised-button h-8 w-full text-[13px]"
                        />
                    </div>
                    <label class="col-span-full flex flex-col gap-1.5">
                        <span
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('What it’s for (optional)') }}</span
                        >
                        <Input
                            v-model="about"
                            maxlength="240"
                            autocomplete="off"
                            :placeholder="
                                $t('Over 2 seconds, people start to leave')
                            "
                        />
                    </label>
                </div>
            </div>
            <div
                class="sticky bottom-0 flex justify-end gap-2 border-t border-(--ds-divider) bg-[var(--ds-modal-bg,#fff)] px-5 py-3.5 dark:bg-[var(--ds-modal-bg,#181818)]"
            >
                <AppButton size="sm" @click="open = false">{{
                    $t('Cancel')
                }}</AppButton>
                <AppButton
                    size="sm"
                    variant="primary"
                    :disabled="!settled"
                    @click="finish"
                    >{{ tile ? $t('Done') : $t('Add chart') }}</AppButton
                >
            </div>
        </DialogContent>
    </Dialog>
</template>
