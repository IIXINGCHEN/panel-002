<script setup lang="ts">
import { Copy } from '@lucide/vue';
import { computed } from 'vue';
import type { Row } from '@/components/logs/lines';
import {
    clockOf,
    fullTime,
    structured,
    thousandths,
} from '@/components/logs/lines';
import LogLevel from '@/components/logs/LogLevel.vue';
import LogText from '@/components/logs/LogText.vue';

const {
    row,
    service,
    machine = null,
    color,
    one = false,
    search = null,
    wrap = false,
    open = false,
    picking = false,
    picked = false,
    anchor = false,
    current = false,
} = defineProps<{
    row: Extract<Row, { type: 'line' }>;
    service: string;
    machine?: string | null;
    color: string;
    /** All the lines are from one service, so it isn't said on each. */
    one?: boolean;
    search?: string | null;
    wrap?: boolean;
    open?: boolean;
    picking?: boolean;
    picked?: boolean;
    /** The line the others are around. */
    anchor?: boolean;
    /** The one row Tab goes to; the arrow keys go to the rest. */
    current?: boolean;
}>();

const emit = defineEmits<{ press: []; copy: [] }>();

/** More than fits on any screen is only drawn when it's wrapped or opened. */
const FITS = 600;

const read = computed(() => structured(row.line));
const text = computed(() => {
    const whole = read.value?.message ?? row.line.message;

    return wrap ? whole : whole.slice(0, FITS);
});

function press(): void {
    // Letting go after selecting text to copy isn't a click on the row.
    if (window.getSelection()?.toString()) return;
    emit('press');
}
</script>

<template>
    <div
        class="group/row relative"
        :class="{ 'log-still': !wrap && !open }"
        :data-line="row.key"
        :data-anchor="anchor ? '' : undefined"
    >
        <div
            data-log-row
            class="log-row"
            :class="{
                'log-row--one': one,
                'log-row--error': row.line.level === 'error',
                'log-row--warn': row.line.level === 'warn',
                'log-row--open': open,
                'log-row--picked': picked,
                'log-row--anchor': anchor,
            }"
            :role="picking ? 'checkbox' : 'button'"
            :aria-checked="picking ? picked : undefined"
            :aria-expanded="picking ? undefined : open"
            :tabindex="current ? 0 : -1"
            @click="press"
            @keydown.enter.prevent="emit('press')"
            @keydown.space.prevent="emit('press')"
        >
            <time
                class="text-fg-muted tabular-nums"
                :class="{ 'text-transparent!': row.goesOn }"
                :datetime="new Date(row.line.at).toISOString()"
                :title="fullTime(row.line.at)"
                >{{ clockOf(row.line.at)
                }}<span
                    class="text-fg-faint max-md:hidden"
                    :class="{ 'text-transparent!': row.goesOn }"
                    >{{ thousandths(row.line.at) }}</span
                ></time
            >
            <span class="flex min-w-0 max-md:hidden">
                <LogLevel v-if="!row.goesOn" :level="row.line.level" />
            </span>
            <span
                v-if="!one"
                class="flex min-w-0 items-center gap-[7px] font-ui text-[12.5px]/5 text-fg-secondary max-md:hidden"
                :title="machine ? `${service}, ${machine}` : service"
            >
                <template v-if="!row.goesOn">
                    <span
                        class="size-[7px] shrink-0 rounded-[2px]"
                        :style="{ backgroundColor: color }"
                        aria-hidden="true"
                    />
                    <span class="truncate">{{ service }}</span>
                </template>
            </span>
            <span class="flex min-w-0 gap-2">
                <span
                    class="min-w-0 flex-1"
                    :class="[
                        wrap
                            ? 'break-words whitespace-pre-wrap'
                            : 'truncate whitespace-pre',
                        row.line.level === 'debug' || row.goesOn
                            ? 'text-fg-tertiary'
                            : 'text-fg-primary',
                    ]"
                    ><span
                        v-if="!one && !row.goesOn"
                        class="font-ui text-[12px] font-medium md:hidden"
                        :style="{ color }"
                        >{{ service }}{{ '  ' }}</span
                    ><span v-if="read?.logger" class="text-fg-muted"
                        >{{ read.logger }}{{ ' ' }}</span
                    ><LogText :text="text" :search="search" /><span
                        v-if="read?.fields"
                        class="text-fg-muted"
                        >{{ '  '
                        }}{{
                            read.fields.slice(0, wrap ? undefined : FITS)
                        }}</span
                    ></span
                >
                <span
                    v-if="row.repeats > 1"
                    class="h-5 shrink-0 rounded-[5px] bg-surface-badge px-1.5 font-ui text-[11.5px]/5 font-medium text-fg-secondary tabular-nums"
                    :title="
                        $t(':count times, until :time', {
                            count: String(row.repeats),
                            time: fullTime(row.lastAt),
                        })
                    "
                    >×{{ row.repeats.toLocaleString() }}</span
                >
            </span>
        </div>
        <button
            v-if="!picking"
            type="button"
            tabindex="-1"
            class="absolute top-0 right-2 hidden size-6 cursor-pointer items-center justify-center rounded-[6px] border-[0.5px] border-edge-control bg-surface-control text-fg-muted hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring) group-hover/row:md:flex"
            :title="$t('Copy the line')"
            :aria-label="$t('Copy the line')"
            @click="emit('copy')"
        >
            <Copy class="size-3" :stroke-width="1.75" />
        </button>
        <slot />
    </div>
</template>
