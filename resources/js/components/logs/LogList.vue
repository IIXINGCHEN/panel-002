<script setup lang="ts">
import '@/components/logs/logs.css';
import { ArrowDown } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import type { LogLine, Named } from '@/components/logs/lines';
import {
    clockOf,
    fullTime,
    rowsOf,
    thousandths,
} from '@/components/logs/lines';
import LogDetails from '@/components/logs/LogDetails.vue';
import LogRow from '@/components/logs/LogRow.vue';
import { toast } from '@/lib/toast';

/** The lines, newest at the bottom, in a box that scrolls on its own. */
const {
    lines,
    services,
    machines,
    one = false,
    search = null,
    wrap = false,
    older = false,
    loadingOlder = false,
    jumped = false,
    unseen = 0,
    anchor = null,
    live = false,
    ai = false,
} = defineProps<{
    lines: LogLine[];
    services: Map<string, Named>;
    machines: Map<number, string>;
    one?: boolean;
    search?: string | null;
    wrap?: boolean;
    older?: boolean;
    loadingOlder?: boolean;
    /** More came in than could be shown, so some were passed over. */
    jumped?: boolean;
    unseen?: number;
    /** The line these are around, when they are. */
    anchor?: number | null;
    live?: boolean;
    ai?: boolean;
}>();
const picked = defineModel<Set<number> | null>('picked', { required: true });

const emit = defineEmits<{
    older: [];
    bottom: [];
    around: [line: LogLine];
    only: [line: LogLine];
}>();

const scroller = useTemplateRef<HTMLElement>('scroller');
const atBottom = ref(true);
const opened = ref(new Set<number>());
const current = ref<number | null>(null);

const rows = computed(() =>
    rowsOf(lines, picked.value === null && anchor === null),
);
const last = computed(() => {
    const row = rows.value.at(-1);

    return row?.type === 'line' ? row.key : null;
});
/** Where Tab goes: the row they were on, while it's there. */
const stop = computed(() =>
    current.value !== null &&
    rows.value.some((row) => row.key === current.value)
        ? current.value
        : last.value,
);

/** The opened ones with the lines that go on from them, whichever of those was clicked. */
const blocks = computed(() => {
    const found = new Map<number, { line: LogLine; message: string }>();
    if (opened.value.size === 0) return found;
    let block: { line: LogLine; message: string } | null = null;
    for (const row of rows.value) {
        if (row.type === 'day') continue;
        if (block && row.goesOn) block.message += `\n${row.line.message}`;
        else block = { line: row.line, message: row.line.message };
        if (opened.value.has(row.key)) found.set(row.key, block);
    }

    return found;
});

/** Whether it follows new lines down: not with a line open, which would scroll away from whoever's reading it. */
const stuck = computed(() => atBottom.value && opened.value.size === 0);

const nameOf = (line: LogLine): string =>
    services.get(line.service)?.label ?? line.service;
const colorOf = (line: LogLine): string =>
    services.get(line.service)?.color ?? 'var(--dash-fg-faint)';

function measure(): void {
    const el = scroller.value;
    if (!el) return;
    atBottom.value = el.scrollHeight - el.scrollTop - el.clientHeight < 40;
    if (atBottom.value) emit('bottom');
}

function drop(el: HTMLElement): void {
    el.scrollTop = el.scrollHeight;
    // Rows off the screen are drawn at their own height once they're near it.
    requestAnimationFrame(() => (el.scrollTop = el.scrollHeight));
}

function toBottom(): void {
    const el = scroller.value;
    if (!el) return;
    opened.value = new Set();
    drop(el);
    atBottom.value = true;
    emit('bottom');
}

function press(line: LogLine): void {
    current.value = line.id;
    if (picked.value !== null) {
        const next = new Set(picked.value);
        if (!next.delete(line.id)) next.add(line.id);
        picked.value = next;

        return;
    }
    const next = new Set(opened.value);
    const closed = next.delete(line.id);
    if (!closed) next.add(line.id);
    opened.value = next;
    void nextTick(() => {
        if (closed) measure();
        else {
            scroller.value
                ?.querySelector(`[data-line="${line.id}"]`)
                ?.scrollIntoView({ block: 'nearest' });
        }
    });
}

function step(event: KeyboardEvent, by: 1 | -1): void {
    const all = [
        ...(scroller.value?.querySelectorAll<HTMLElement>('[data-log-row]') ??
            []),
    ];
    const next = all[all.indexOf(event.target as HTMLElement) + by];
    if (!next) return;
    event.preventDefault();
    next.focus();
    const row = rows.value.filter((one) => one.type === 'line')[
        all.indexOf(next)
    ];
    if (row) current.value = row.key as number;
}

async function copy(line: LogLine, message = line.message): Promise<void> {
    try {
        await navigator.clipboard.writeText(
            `${fullTime(line.at)} ${line.level.toUpperCase()} ${nameOf(line)}: ${message}`,
        );
        toast.success(trans('Copied the line'));
    } catch {
        toast.error(trans('Couldn’t copy it'));
    }
}

// Picking gives every line a row of its own, so there are more of them.
watch(
    () => picked.value === null,
    async () => {
        if (!stuck.value) return;
        await nextTick();
        toBottom();
    },
);

watch(
    () => anchor,
    async (id) => {
        opened.value = new Set();
        if (id === null) return;
        await nextTick();
        scroller.value
            ?.querySelector('[data-anchor]')
            ?.scrollIntoView({ block: 'center' });
    },
);

// The box is taller or shorter, say with the chart hidden: the newest line stays where it was.
let resized: ResizeObserver | undefined;
onMounted(() => {
    if (!scroller.value) return;
    resized = new ResizeObserver(() => {
        if (scroller.value && stuck.value) drop(scroller.value);
    });
    resized.observe(scroller.value);
});
onBeforeUnmount(() => resized?.disconnect());

defineExpose({ scroller, stuck, toBottom });
</script>

<template>
    <div class="relative flex min-h-0 min-w-0 flex-1 flex-col">
        <div
            class="log-row hidden! cursor-default! border-b-[0.5px]! border-b-edge-row! py-1.5! font-ui text-[12px]/4 text-fg-muted hover:bg-transparent! md:grid!"
            :class="{ 'log-row--one': one }"
            aria-hidden="true"
        >
            <span>{{ $t('Time') }}</span>
            <span>{{ $t('Level') }}</span>
            <span v-if="!one">{{ $t('Service') }}</span>
            <span>{{ $t('Message') }}</span>
        </div>
        <div
            ref="scroller"
            class="min-h-0 flex-1 overflow-y-auto overscroll-contain pb-2 font-ui-mono text-[12px]/5 max-lg:h-[65dvh] max-lg:flex-none"
            role="log"
            :aria-label="$t('Log lines')"
            :aria-live="live ? 'polite' : 'off'"
            @scroll.passive="measure"
            @keydown.down="step($event, 1)"
            @keydown.up="step($event, -1)"
        >
            <div v-if="older && lines.length" class="flex justify-center py-2">
                <DashButton
                    size="sm"
                    :label="
                        loadingOlder ? $t('Loading…') : $t('Load older lines')
                    "
                    :disabled="loadingOlder"
                    @click="emit('older')"
                />
            </div>
            <p
                v-if="jumped"
                class="px-4 py-1.5 font-ui text-[12px]/4 text-fg-muted"
            >
                {{
                    $t(
                        'Lines came in faster than the page shows them, so it jumped to the newest. Pause to read, or narrow the filters.',
                    )
                }}
            </p>
            <slot v-if="lines.length === 0" name="empty" />
            <template v-for="row in rows" :key="row.key">
                <h3
                    v-if="row.type === 'day'"
                    class="sticky top-0 z-10 bg-surface-tray-panel px-3.5 py-1.5 font-ui text-[12px]/4 font-medium text-fg-secondary"
                >
                    {{ row.label }}
                </h3>
                <LogRow
                    v-else
                    :row="row"
                    :service="nameOf(row.line)"
                    :machine="machines.get(row.line.machineId)"
                    :color="colorOf(row.line)"
                    :one="one"
                    :search="search"
                    :wrap="wrap"
                    :open="opened.has(row.key)"
                    :picking="picked !== null"
                    :picked="picked?.has(row.key) ?? false"
                    :anchor="anchor === row.key"
                    :current="stop === row.key"
                    @press="press(row.line)"
                    @copy="copy(row.line)"
                >
                    <LogDetails
                        v-if="picked === null && blocks.get(row.key)"
                        :line="blocks.get(row.key)!.line"
                        :message="blocks.get(row.key)!.message"
                        :service="nameOf(row.line)"
                        :machine="machines.get(row.line.machineId)"
                        :search="search"
                        :ai="ai"
                        :around="anchor === null"
                        :only="!one"
                        @around="emit('around', blocks.get(row.key)!.line)"
                        @only="emit('only', row.line)"
                        @copy="
                            copy(
                                blocks.get(row.key)!.line,
                                blocks.get(row.key)!.message,
                            )
                        "
                    />
                </LogRow>
            </template>
        </div>
        <button
            v-if="unseen > 0 && !stuck"
            type="button"
            class="dash-button dash-button--primary absolute bottom-3.5 left-1/2 -translate-x-1/2"
            @click="toBottom"
        >
            <ArrowDown class="size-3.5" aria-hidden="true" />
            {{
                unseen === 1
                    ? $t('1 new line')
                    : $t(':count new lines', { count: unseen.toLocaleString() })
            }}
        </button>
        <span v-if="anchor !== null" class="sr-only">{{
            $t('Lines around :time', {
                time: clockOf(
                    lines.find((line) => line.id === anchor)?.at ?? 0,
                ).concat(
                    thousandths(
                        lines.find((line) => line.id === anchor)?.at ?? 0,
                    ),
                ),
            })
        }}</span>
    </div>
</template>
