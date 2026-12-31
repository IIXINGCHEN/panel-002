<script setup lang="ts">
import { ChevronRight } from '@lucide/vue';
import { computed, ref } from 'vue';
import type { TraceSpan } from '@/components/telemetry/telemetry';
import { appColour, took } from '@/components/telemetry/telemetry';

const { spans, services, total } = defineProps<{
    spans: TraceSpan[];
    services: string[];
    /** How long the whole trace took, in ms. */
    total: number;
}>();

const folded = ref<Record<string, boolean>>({});
/** The first step that failed is open to start with: it's what most people came for. */
const open = ref<string | null>(
    (
        [...spans].reverse().find((span) => span.exceptions.length) ??
        [...spans].reverse().find((span) => span.error)
    )?.id ?? null,
);

type Row = { id: string; span: TraceSpan; group: TraceSpan[] | null };

const unrolled = ref<Record<string, boolean>>({});

/** The same step over and over is one row, however many times it ran, until it's opened. */
function alike(a: TraceSpan, b: TraceSpan): boolean {
    return (
        a.depth === b.depth &&
        a.service === b.service &&
        a.name === b.name &&
        b.children === 0 &&
        !b.error
    );
}

const shown = computed<Row[]>(() => {
    const out: Row[] = [];
    let hidden: number | null = null;
    for (let i = 0; i < spans.length; i++) {
        const span = spans[i];
        if (hidden !== null && span.depth > hidden) continue;
        hidden = folded.value[span.id] ? span.depth : null;
        let end = i;
        while (end < spans.length && alike(span, spans[end])) end++;
        const group = spans.slice(i, end);
        if (group.length >= 5) {
            out.push({ id: `${span.id}-all`, span, group });
            if (unrolled.value[span.id]) {
                out.push(
                    ...group.map((one) => ({
                        id: one.id,
                        span: { ...one, depth: one.depth + 1 },
                        group: null,
                    })),
                );
            }
            i = end - 1;
            continue;
        }
        out.push({ id: span.id, span, group: null });
    }

    return out;
});

const marks = computed(() =>
    [0, 0.25, 0.5, 0.75].map((at) => ({
        left: `${at * 100}%`,
        label: at === 0 ? '0' : took(total * at),
    })),
);

function place(span: TraceSpan): { left: string; width: string } {
    const whole = Math.max(total, 0.001);
    const left = Math.min(99.4, (span.from / whole) * 100);

    return {
        left: `${left}%`,
        width: `max(3px, ${Math.min(100 - left, (span.ms / whole) * 100)}%)`,
    };
}

/** The time goes after its bar, before it when that would run off the end, and on it when it fills the row. */
function label(row: Row): { style: Record<string, string>; on: boolean } {
    const whole = Math.max(total, 0.001);
    const last = row.group?.at(-1) ?? row.span;
    const start = (row.span.from / whole) * 100;
    const end = ((last.from + last.ms) / whole) * 100;
    if (end <= 86) return { style: { left: `calc(${end}% + 6px)` }, on: false };

    return start > 14
        ? { style: { right: `calc(${100 - start}% + 6px)` }, on: false }
        : { style: { left: `calc(${start}% + 6px)` }, on: true };
}

function duration(row: Row): number {
    return row.group
        ? row.group.reduce((sum, span) => sum + span.ms, 0)
        : row.span.ms;
}

function pick(row: Row): void {
    if (row.group) {
        unrolled.value[row.span.id] = !unrolled.value[row.span.id];

        return;
    }
    open.value = open.value === row.id ? null : row.id;
}

function expanded(row: Row): boolean {
    return row.group
        ? unrolled.value[row.span.id] === true
        : !folded.value[row.id];
}

const focusRing =
    'focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <div class="@container overflow-x-auto">
        <div class="min-w-[640px]">
            <div
                class="grid grid-cols-[minmax(220px,38%)_minmax(0,1fr)] border-b-[0.5px] border-edge text-[11px]/8 text-fg-faint"
                aria-hidden="true"
            >
                <span class="pl-4">{{ $t('Step') }}</span>
                <span class="relative mr-4">
                    <span
                        v-for="mark in marks"
                        :key="mark.left"
                        class="absolute pl-1 whitespace-nowrap tabular-nums"
                        :style="{ left: mark.left }"
                        >{{ mark.label }}</span
                    >
                </span>
            </div>
            <div
                v-for="row in shown"
                :key="row.id"
                class="border-b-[0.5px] border-edge last:border-b-0"
            >
                <div
                    class="grid grid-cols-[minmax(220px,38%)_minmax(0,1fr)] hover:bg-surface-hover"
                    :class="{ 'bg-surface-hover': open === row.id }"
                >
                    <div
                        class="flex h-9 min-w-0 items-center gap-1 pr-3"
                        :style="{
                            paddingLeft: `${10 + row.span.depth * 14}px`,
                        }"
                    >
                        <button
                            v-if="row.group || row.span.children > 0"
                            type="button"
                            class="flex size-5 shrink-0 cursor-pointer items-center justify-center rounded-[5px] text-fg-muted hover:text-fg-primary"
                            :class="focusRing"
                            :aria-expanded="expanded(row)"
                            :aria-label="
                                expanded(row)
                                    ? $t('Hide the steps inside')
                                    : $t('Show the steps inside')
                            "
                            @click="
                                row.group
                                    ? pick(row)
                                    : (folded[row.id] = !folded[row.id])
                            "
                        >
                            <ChevronRight
                                class="size-3.5 transition-transform duration-150 motion-reduce:transition-none"
                                :class="{ 'rotate-90': expanded(row) }"
                            />
                        </button>
                        <span v-else class="w-5 shrink-0" />
                        <button
                            type="button"
                            class="flex h-full min-w-0 flex-1 cursor-pointer items-center gap-2 text-left text-[13px]/5"
                            :class="focusRing"
                            :aria-expanded="
                                row.group ? expanded(row) : open === row.id
                            "
                            @click="pick(row)"
                        >
                            <span
                                class="size-2 shrink-0 rounded-[2px]"
                                :style="{
                                    background: appColour(
                                        services,
                                        row.span.service,
                                    ),
                                }"
                                aria-hidden="true"
                            />
                            <span
                                class="min-w-0 truncate"
                                :class="
                                    row.span.error
                                        ? 'text-status-down'
                                        : 'text-fg-primary'
                                "
                                >{{ row.span.name }}</span
                            >
                            <span
                                v-if="row.group"
                                class="shrink-0 text-[12px]/4 font-medium text-status-pending tabular-nums"
                                >×{{ row.group.length }}</span
                            >
                            <span
                                v-if="services.length > 1"
                                class="shrink-0 text-[12px]/4 text-fg-muted"
                                >{{ row.span.service }}</span
                            >
                            <span
                                v-if="folded[row.id]"
                                class="shrink-0 text-[12px]/4 text-fg-muted"
                                >+{{ row.span.children }}</span
                            >
                        </button>
                    </div>
                    <button
                        type="button"
                        tabindex="-1"
                        aria-hidden="true"
                        class="relative mr-4 h-9 cursor-pointer"
                        @click="pick(row)"
                    >
                        <span
                            v-for="mark in marks"
                            :key="mark.left"
                            class="absolute inset-y-0 w-px bg-black/5 dark:bg-white/5"
                            :style="{ left: mark.left }"
                        />
                        <span
                            v-for="bar in row.group ?? [row.span]"
                            :key="bar.id"
                            class="absolute top-1/2 -translate-y-1/2 rounded-[3px]"
                            :class="label(row).on ? 'h-5' : 'h-3'"
                            :style="{
                                ...place(bar),
                                background: bar.error
                                    ? 'var(--dash-down)'
                                    : appColour(services, bar.service),
                            }"
                        />
                        <span
                            class="absolute top-1/2 -translate-y-1/2 text-[11.5px]/4 whitespace-nowrap tabular-nums"
                            :class="
                                label(row).on
                                    ? 'font-medium text-black/85'
                                    : 'text-fg-tertiary'
                            "
                            :style="label(row).style"
                            >{{ took(duration(row)) }}</span
                        >
                    </button>
                </div>
                <div
                    v-if="open === row.id && !row.group"
                    class="sticky left-0 flex w-[100cqw] flex-col gap-3 border-t-[0.5px] border-edge bg-surface-tray px-4 py-3.5 text-[13px]/5"
                >
                    <div
                        v-for="(thrown, i) in row.span.exceptions"
                        :key="i"
                        class="flex flex-col gap-2"
                    >
                        <p class="text-pretty break-words text-status-down">
                            <span class="font-medium">{{ thrown.type }}</span
                            ><template v-if="thrown.message"
                                >: {{ thrown.message }}</template
                            >
                        </p>
                        <pre
                            v-if="thrown.stack"
                            class="max-h-72 overflow-auto rounded-[8px] border-[0.5px] border-edge-tray-panel bg-surface-tray-panel px-3 py-2.5 font-ui-mono text-[12px]/[18px] whitespace-pre text-fg-secondary"
                            >{{ thrown.stack }}</pre>
                    </div>
                    <p
                        v-if="row.span.message && !row.span.exceptions.length"
                        class="break-words"
                        :class="
                            row.span.error
                                ? 'text-status-down'
                                : 'text-fg-secondary'
                        "
                    >
                        {{ row.span.message }}
                    </p>
                    <dl
                        class="grid grid-cols-[minmax(120px,auto)_minmax(0,1fr)] gap-x-6 gap-y-1"
                    >
                        <template
                            v-for="[key, value] in [
                                [$t('App'), row.span.service],
                                [$t('Machine'), row.span.machine],
                                [
                                    $t('Started'),
                                    row.span.from === 0
                                        ? $t('First')
                                        : $t(':time in', {
                                              time: took(row.span.from),
                                          }),
                                ],
                                [$t('Took'), took(row.span.ms)],
                            ]"
                            :key="key"
                        >
                            <dt class="text-fg-muted">{{ key }}</dt>
                            <dd class="min-w-0 truncate text-fg-secondary">
                                {{ value }}
                            </dd>
                        </template>
                        <template
                            v-for="(value, key) in row.span.attributes"
                            :key="key"
                        >
                            <dt
                                class="font-ui-mono text-[12px]/5 text-fg-muted"
                            >
                                {{ key }}
                            </dt>
                            <dd
                                class="min-w-0 font-ui-mono text-[12px]/5 break-words whitespace-pre-wrap text-fg-secondary"
                            >
                                {{ value }}
                            </dd>
                        </template>
                    </dl>
                </div>
            </div>
        </div>
    </div>
</template>
