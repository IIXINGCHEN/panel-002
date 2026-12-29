<script setup lang="ts">
import { ChevronDown, ChevronLeft, ChevronRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { localInput } from '@/lib/localInput';

/**
 * A day and a time, in place of the browser's own picker. Reads and writes what a `datetime-local`
 * input does ("2026-12-30T02:00", in the person's own time zone).
 */
const { min, max, label, disabled } = defineProps<{
    id?: string;
    min?: string;
    max?: string;
    label: string;
    disabled?: boolean;
}>();

const value = defineModel<string>({ required: true });

const open = ref(false);
const grid = useTemplateRef<HTMLElement>('grid');

const pad = (n: number) => String(n).padStart(2, '0');
const dayKey = (d: Date) => localInput(d).slice(0, 10);
const at = (day: string) => new Date(`${day}T12:00`);
const plus = (day: string, days: number) => {
    const date = at(day);
    date.setDate(date.getDate() + days);

    return dayKey(date);
};

const chosenDay = computed(() => value.value.slice(0, 10));
const time = computed(() => value.value.slice(11, 16) || '04:00');
const minDay = computed(() => min?.slice(0, 10) ?? '');
const maxDay = computed(() => max?.slice(0, 10) ?? '');
const allowed = (day: string) =>
    (!minDay.value || day >= minDay.value) &&
    (!maxDay.value || day <= maxDay.value);

function said(input: string): string {
    const date = new Date(input);
    if (!Number.isFinite(date.getTime())) return trans('Pick a time');
    const clock = date.toLocaleTimeString(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    });
    const today = dayKey(new Date());
    const day = input.slice(0, 10);
    if (day === today) return trans('Today, :time', { time: clock });
    if (day === plus(today, 1)) {
        return trans('Tomorrow, :time', { time: clock });
    }

    return `${date.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })}, ${clock}`;
}

/** The quiet hours people mostly want: the next night, and the coming weekend's. */
const quick = computed(() => {
    // Read again each time it opens, as a page can stay open past midnight.
    void open.value;
    const now = new Date();
    const today = dayKey(now);
    const night = now.getHours() < 4 ? today : plus(today, 1);
    const sunday = plus(today, 7 - now.getDay());

    return [`${night}T04:00`, `${plus(today, 1)}T22:00`, `${sunday}T04:00`]
        .filter(
            (option, i, all) =>
                all.indexOf(option) === i &&
                (!min || option >= min) &&
                (!max || option <= max),
        )
        .map((option) => ({ value: option, label: said(option) }));
});

// The month on show, by its first day.
const month = ref('');
const focused = ref('');

watch(open, (is) => {
    if (!is) return;
    focused.value = chosenDay.value || dayKey(new Date());
    month.value = `${focused.value.slice(0, 7)}-01`;
});

const weekStart = computed(() => {
    const locale = new Intl.Locale(navigator.language) as Intl.Locale & {
        getWeekInfo?: () => { firstDay: number };
        weekInfo?: { firstDay: number };
    };

    return (locale.getWeekInfo?.() ?? locale.weekInfo)?.firstDay ?? 1;
});

const days = computed(() => {
    if (!month.value) return [];
    const first = at(month.value);
    const before = (first.getDay() - (weekStart.value % 7) + 7) % 7;
    const last = new Date(first.getFullYear(), first.getMonth() + 1, 0);
    const cells = Math.ceil((before + last.getDate()) / 7) * 7;

    return Array.from({ length: cells }, (_, i) => {
        const key = plus(month.value, i - before);

        return {
            key,
            day: Number(key.slice(8)),
            inside: key.slice(0, 7) === month.value.slice(0, 7),
        };
    });
});
const weekdays = computed(() =>
    days.value.slice(0, 7).map(({ key }) => ({
        key,
        short: at(key).toLocaleDateString(undefined, { weekday: 'short' }),
    })),
);
const monthName = computed(() =>
    month.value
        ? at(month.value).toLocaleDateString(undefined, {
              month: 'long',
              year: 'numeric',
          })
        : '',
);

function turn(by: number): void {
    const first = at(month.value);
    month.value = dayKey(
        new Date(first.getFullYear(), first.getMonth() + by, 1, 12),
    );
    focused.value = month.value;
}
const canTurn = (by: number) => {
    if (!month.value) return false;
    const first = at(month.value);
    const next = new Date(first.getFullYear(), first.getMonth() + by, 1, 12);
    const end = new Date(first.getFullYear(), first.getMonth() + by + 1, 0, 12);

    return (
        (!minDay.value || dayKey(end) >= minDay.value) &&
        (!maxDay.value || dayKey(next) <= maxDay.value)
    );
};

/** Never earlier than the earliest time allowed, which matters today. */
function set(day: string, clock: string): void {
    const next = `${day}T${clock}`;
    value.value = min && next < min ? min : max && next > max ? max : next;
}
function pickDay(day: string): void {
    if (!allowed(day)) return;
    focused.value = day;
    month.value = `${day.slice(0, 7)}-01`;
    set(day, time.value);
}
function pickQuick(option: string): void {
    value.value = option;
    open.value = false;
}
function typeTime(event: Event): void {
    const clock = (event.target as HTMLInputElement).value;
    if (clock) set(chosenDay.value || dayKey(new Date()), clock);
}
function showClock(event: Event): void {
    (event.target as HTMLInputElement).value = time.value;
}

async function onKeydown(event: KeyboardEvent): Promise<void> {
    const by = {
        ArrowLeft: -1,
        ArrowRight: 1,
        ArrowUp: -7,
        ArrowDown: 7,
    }[event.key];
    if (!by) return;
    event.preventDefault();
    const day = plus(focused.value, by);
    if (!allowed(day)) return;
    focused.value = day;
    month.value = `${day.slice(0, 7)}-01`;
    await nextTick();
    grid.value?.querySelector<HTMLElement>(`[data-day="${day}"]`)?.focus();
}

const today = () => {
    const now = new Date();

    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
};
const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
const step =
    'flex size-7 cursor-pointer items-center justify-center rounded-[7px] text-(--ds-text-muted) hover:bg-(--ds-hover) hover:text-(--ds-text) disabled:pointer-events-none disabled:opacity-30 focus-visible:outline-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <PopoverRoot v-model:open="open">
        <PopoverTrigger as-child>
            <button
                :id="id"
                type="button"
                :aria-label="`${label}: ${said(value)}`"
                :disabled="disabled"
                class="group flex h-8 cursor-pointer items-center gap-2 rounded-[8px] border border-(--ds-border) bg-(--ds-field) px-3 text-left text-[13px]/5 text-(--ds-text) tabular-nums transition-colors hover:border-(--ds-border-hover) focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring) disabled:opacity-50"
            >
                {{ said(value) }}
                <ChevronDown
                    class="ml-auto size-3.5 shrink-0 text-(--ds-text-faint) transition-transform group-data-[state=open]:rotate-180"
                    :stroke-width="1.75"
                    aria-hidden="true"
                />
            </button>
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                align="start"
                :side-offset="6"
                :collision-padding="12"
                :aria-label="label"
                class="workspace-panel ds-modal z-50 max-h-(--reka-popover-content-available-height) w-[284px] overflow-y-auto rounded-[12px]! p-0 font-ui text-(--ds-text) outline-none"
            >
                <div class="flex flex-col p-1.5">
                    <button
                        v-for="option in quick"
                        :key="option.value"
                        type="button"
                        class="flex h-8 cursor-pointer items-center rounded-[7px] px-2.5 text-[13px]/5 tabular-nums hover:bg-(--ds-hover) hover:text-(--ds-text) focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                        :class="
                            option.value === value
                                ? 'bg-(--ds-hover) text-(--ds-text)'
                                : 'text-(--ds-text-secondary)'
                        "
                        @click="pickQuick(option.value)"
                    >
                        {{ option.label }}
                    </button>
                </div>

                <div class="border-t border-(--ds-divider) p-3">
                    <div class="mb-1 flex items-center justify-between pl-1.5">
                        <span
                            class="text-[13px]/5 font-medium"
                            aria-live="polite"
                            >{{ monthName }}</span
                        >
                        <span class="flex">
                            <button
                                type="button"
                                :class="step"
                                :disabled="!canTurn(-1)"
                                :aria-label="$t('Previous month')"
                                @click="turn(-1)"
                            >
                                <ChevronLeft class="size-4" />
                            </button>
                            <button
                                type="button"
                                :class="step"
                                :disabled="!canTurn(1)"
                                :aria-label="$t('Next month')"
                                @click="turn(1)"
                            >
                                <ChevronRight class="size-4" />
                            </button>
                        </span>
                    </div>
                    <div
                        class="grid grid-cols-7 text-center text-[11.5px]/7 text-(--ds-text-faint)"
                        aria-hidden="true"
                    >
                        <span v-for="day in weekdays" :key="day.key">{{
                            day.short
                        }}</span>
                    </div>
                    <div
                        ref="grid"
                        class="grid grid-cols-7 justify-items-center gap-y-0.5"
                        role="group"
                        :aria-label="monthName"
                        @keydown="onKeydown"
                    >
                        <button
                            v-for="day in days"
                            :key="day.key"
                            type="button"
                            :data-day="day.key"
                            :disabled="!allowed(day.key)"
                            :tabindex="day.key === focused ? 0 : -1"
                            :aria-pressed="day.key === chosenDay"
                            :aria-current="
                                day.key === today() ? 'date' : undefined
                            "
                            :aria-label="
                                at(day.key).toLocaleDateString(undefined, {
                                    dateStyle: 'full',
                                })
                            "
                            class="flex size-8 cursor-pointer items-center justify-center rounded-[8px] text-[13px]/5 tabular-nums focus-visible:outline-2 focus-visible:outline-(--ds-ring) disabled:cursor-default disabled:text-(--ds-text-faint) disabled:opacity-50"
                            :class="
                                day.key === chosenDay
                                    ? 'bg-(--ds-primary-bg) font-medium text-(--ds-primary-text)'
                                    : [
                                          day.inside
                                              ? 'text-(--ds-text)'
                                              : 'text-(--ds-text-faint)',
                                          'enabled:hover:bg-(--ds-hover)',
                                          day.key === today() &&
                                              'font-semibold underline underline-offset-4',
                                      ]
                            "
                            @click="pickDay(day.key)"
                        >
                            {{ day.day }}
                        </button>
                    </div>
                </div>

                <label
                    class="flex items-center gap-3 border-t border-(--ds-divider) px-4 py-3 text-[13px]/5"
                >
                    {{ $t('Time') }}
                    <span
                        class="ml-auto truncate text-[12px]/4 text-(--ds-text-faint)"
                        >{{ zone.replaceAll('_', ' ') }}</span
                    >
                    <input
                        type="time"
                        :value="time"
                        class="when-clock h-8 rounded-[8px] border border-(--ds-border) bg-(--ds-field) px-2.5 text-[13px] tabular-nums outline-none focus-visible:border-(--ds-border-hover)"
                        @change="typeTime"
                        @blur="showClock"
                    />
                </label>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>

<style scoped>
/* Typed, so the browser's own list of hours never opens. */
.when-clock::-webkit-calendar-picker-indicator {
    display: none;
}
</style>
