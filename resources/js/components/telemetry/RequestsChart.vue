<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useTemplateRef } from 'vue';
import { clock, day } from '@/components/explore/explore';
import { dayAndTime } from '@/components/monitors/monitors';
import { took } from '@/components/telemetry/telemetry';

type Bar = {
    at: number;
    requests: number;
    errors: number;
    p95: number | null;
};

const { bars, live } = defineProps<{
    bars: Bar[];
    /** Whether it goes up to now. */
    live: boolean;
}>();
const emit = defineEmits<{ zoom: [from: number, to: number] }>();

const plot = useTemplateRef<HTMLElement>('plot');
const hovered = ref<number | null>(null);
/** Where a drag started, to zoom in on what it covers. */
const pulled = ref<number | null>(null);
const step = computed(() => (bars.length > 1 ? bars[1].at - bars[0].at : 300));

const covered = computed(() => {
    if (pulled.value === null || hovered.value === null) return null;
    const first = Math.min(pulled.value, hovered.value);
    const last = Math.max(pulled.value, hovered.value);

    return first === last ? null : { first, last };
});

function barUnder(event: PointerEvent): number {
    const box = plot.value?.getBoundingClientRect();
    if (!box) return 0;
    const share = (event.clientX - box.left) / box.width;

    return Math.max(
        0,
        Math.min(bars.length - 1, Math.floor(share * bars.length)),
    );
}

function press(event: PointerEvent): void {
    if (event.button !== 0 || event.pointerType === 'touch') return;
    pulled.value = barUnder(event);
    plot.value?.setPointerCapture(event.pointerId);
}

function move(event: PointerEvent): void {
    hovered.value = barUnder(event);
}

function release(): void {
    const drag = covered.value;
    pulled.value = null;
    if (drag) {
        emit('zoom', bars[drag.first].at, bars[drag.last].at + step.value);
    }
}

const top = computed(() => Math.max(1, ...bars.map((bar) => bar.requests)));
const empty = computed(() => bars.every((bar) => bar.requests === 0));

function tall(value: number): string {
    return value === 0
        ? '0px'
        : `max(2px, ${((value / top.value) * 100).toFixed(2)}%)`;
}

/** Under 1% it's a red line along the bottom of every bar, which says less than the figures do. */
function failed(bar: Bar): string | null {
    const share = bar.requests ? (bar.errors / bar.requests) * 100 : 0;

    return share < 1 ? null : `max(2px, ${share.toFixed(2)}%)`;
}

const tooltip = computed(() => {
    const i = hovered.value;
    if (i === null || !bars[i]) return null;
    const bar = bars[i];
    const right = i > bars.length * 0.72;

    return {
        requests:
            bar.requests === 1
                ? trans('1 request')
                : trans(':count requests', {
                      count: bar.requests.toLocaleString(),
                  }),
        errors:
            bar.errors === 0
                ? null
                : trans(':count failed', {
                      count: bar.errors.toLocaleString(),
                  }),
        p95:
            bar.p95 === null
                ? null
                : trans('95% within :time', { time: took(bar.p95) }),
        when: dayAndTime(new Date(bar.at * 1000).toISOString()),
        style: right
            ? {
                  right: `calc(${((bars.length - i) / bars.length) * 100}% + 8px)`,
              }
            : { left: `calc(${((i + 1) / bars.length) * 100}% + 8px)` },
    };
});

const axis = computed(() => {
    if (bars.length === 0) return ['', '', ''];
    const first = bars[0].at;
    const end = bars[bars.length - 1].at + step.value;
    const long = end - first > 2 * 86400;
    const said = (at: number): string =>
        long
            ? day(at)
            : day(at) === day(end)
              ? clock(at)
              : `${day(at)}, ${clock(at)}`;

    return [
        said(first),
        said(bars[Math.floor(bars.length / 2)].at),
        live ? trans('Now') : said(end),
    ];
});

const summary = computed(() =>
    trans(':requests requests, :errors failed', {
        requests: bars.reduce((sum, bar) => sum + bar.requests, 0).toString(),
        errors: bars.reduce((sum, bar) => sum + bar.errors, 0).toString(),
    }),
);
</script>

<template>
    <div class="flex flex-col gap-2 px-4 pt-5 pb-3">
        <div
            ref="plot"
            class="relative h-[132px] cursor-crosshair touch-pan-y select-none"
            role="img"
            :aria-label="summary"
            @pointerdown="press"
            @pointermove="move"
            @pointerup="release"
            @pointercancel="pulled = null"
            @pointerleave="pulled === null && (hovered = null)"
        >
            <div v-if="!empty" class="absolute inset-0 flex items-end gap-0.5">
                <span
                    v-for="(bar, i) in bars"
                    :key="bar.at"
                    class="relative h-full min-w-0 flex-1"
                >
                    <span
                        class="absolute inset-x-0 bottom-0 flex flex-col justify-end overflow-hidden rounded-[1.5px] transition-colors duration-100"
                        :class="
                            hovered === i ||
                            (covered && i >= covered.first && i <= covered.last)
                                ? 'bg-[#8c8c8c] dark:bg-[#6b6b6b]'
                                : 'bg-(color:--light-d6) dark:bg-(color:--dark-3d)'
                        "
                        :style="{ height: tall(bar.requests) }"
                    >
                        <span
                            v-if="failed(bar)"
                            class="block shrink-0 bg-status-down"
                            :style="{ height: failed(bar) ?? undefined }"
                        />
                    </span>
                </span>
            </div>
            <p
                v-else
                class="absolute inset-0 flex items-center justify-center text-[13px]/5 text-fg-muted"
            >
                {{ $t('No requests in this range yet.') }}
            </p>
            <div
                v-if="tooltip"
                class="pointer-events-none absolute top-0 z-10 flex flex-col rounded-[7px] border-[0.5px] border-(color:--light-dc) bg-white px-2 py-1.5 text-[12px]/4 tracking-[-0.005em] whitespace-nowrap shadow-[0_4px_8px_-4px_rgb(0_0_0/0.25),0_1px_2px_rgb(0_0_0/0.15)] dark:border-(color:--dark-3d) dark:bg-(color:--dark-29) dark:shadow-[0_4px_8px_-4px_rgb(0_0_0/0.4),0_1px_2px_rgb(0_0_0/0.5)]"
                :style="tooltip.style"
                aria-hidden="true"
            >
                <span class="font-medium text-fg-primary">{{
                    tooltip.requests
                }}</span>
                <span v-if="tooltip.errors" class="text-status-down">{{
                    tooltip.errors
                }}</span>
                <span v-if="tooltip.p95" class="text-fg-tertiary">{{
                    tooltip.p95
                }}</span>
                <span class="text-fg-muted">{{ tooltip.when }}</span>
            </div>
        </div>
        <div
            class="flex gap-2 text-[11px]/[14px] text-fg-faint"
            aria-hidden="true"
        >
            <span class="min-w-0 flex-1">{{ axis[0] }}</span>
            <span class="min-w-0 flex-1 text-center">{{ axis[1] }}</span>
            <span class="min-w-0 flex-1 text-right">{{ axis[2] }}</span>
        </div>
    </div>
</template>
