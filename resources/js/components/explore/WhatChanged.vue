<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AskMurphy from '@/components/assistant/AskMurphy.vue';
import DashButton from '@/components/dash/DashButton.vue';
import { exploreHref, show } from '@/components/explore/explore';
import type { Reasons, Related } from '@/components/explore/why';
import { before, behind, moment, verdict } from '@/components/explore/why';
import type { AskedChart } from '@/composables/useAssistant';
import { useAssistant } from '@/composables/useAssistant';
import { workspacePath } from '@/lib/workspaceRoute';

/** Whether a figure moved, what's behind it and what else happened then. Every part opens what it came from. */
const {
    why,
    chart,
    ai = false,
} = defineProps<{
    why: Reasons;
    /** The chart it's about, for a question about it. */
    chart: AskedChart;
    ai?: boolean;
}>();

/** Leaving for the chat or another page: a window this is in can close. */
const emit = defineEmits<{ left: [] }>();

const { attach } = useAssistant();

const said = computed(() => verdict(why));
const part = computed(() => behind(why));
const when = computed(() => ({ from: why.from, to: why.to }));

/** What's about the same app or machine, or failing that whatever was nearest. */
const events = computed(() => {
    const same = why.events.filter((one) => one.same);

    return (same.length ? same : why.events).slice(0, 4);
});
const moved = computed(() => why.related.filter((one) => one.moved));
const same = computed(() =>
    why.related.filter((one) => !one.moved && one.now !== null),
);

const lookedAt = (one: Related): string =>
    exploreHref(one.text, when.value, 'line');

const questions = computed(() =>
    why.verdict === 'empty'
        ? [
              {
                  label: trans('Why is it empty?'),
                  prompt: trans('Why does this chart have nothing in it?'),
              },
          ]
        : why.verdict === 'steady'
          ? [
                {
                    label: trans('Is this good?'),
                    prompt: trans('Is what this chart shows good or bad?'),
                },
                {
                    label: trans('What should I watch for?'),
                    prompt: trans(
                        'What should I watch for on this chart, and what limit would be worth an alert?',
                    ),
                },
            ]
          : [
                {
                    label: trans('What do I do about it?'),
                    prompt: trans(
                        'Look into why this changed and tell me what to do about it.',
                    ),
                },
                {
                    label: trans('Is it a problem?'),
                    prompt: trans(
                        'Is this change a problem, or is it fine to leave?',
                    ),
                },
            ],
);

const rowClass =
    'grid grid-cols-[132px_minmax(0,1fr)] gap-x-4 gap-y-1 border-t-[0.5px] border-edge-row px-4 py-3 max-sm:grid-cols-1';
const labelClass = 'text-[13px]/5 text-fg-tertiary';
const linkClass =
    'rounded-[4px] text-fg-primary underline decoration-(--dash-edge-control) underline-offset-[3px] hover:decoration-current focus-visible:outline-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <div class="flex flex-col text-[13px]/5 text-fg-secondary">
        <div class="flex flex-col gap-0.5 px-4 py-3.5">
            <p
                class="text-[15px]/6 font-medium tracking-[-0.01em] text-pretty text-fg-primary"
            >
                {{ said.title }}
            </p>
            <p class="text-pretty">{{ said.detail }}</p>
        </div>

        <div
            v-if="why.verdict === 'moved' && (why.causes.length || part)"
            :class="rowClass"
        >
            <span :class="labelClass">{{ $t('Where') }}</span>
            <div class="flex min-w-0 flex-col gap-1.5">
                <ul
                    v-if="why.causes.length"
                    class="flex flex-col gap-0.5 font-medium text-fg-primary"
                >
                    <li
                        v-for="cause in why.causes"
                        :key="cause.field"
                        class="flex min-w-0 items-baseline gap-2"
                    >
                        <span class="min-w-0 break-words">{{
                            cause.name ?? cause.said
                        }}</span>
                        <span
                            class="shrink-0 text-[12px]/4 font-normal text-fg-muted"
                            >{{ $t(cause.label) }}</span
                        >
                    </li>
                </ul>
                <p v-if="part" class="text-pretty">{{ part }}</p>
                <DashButton
                    v-if="why.causes.length && why.narrowed !== why.text"
                    size="sm"
                    class="mt-0.5 self-start"
                    :label="$t('Look at only this')"
                    :href="exploreHref(why.narrowed, when, 'line')"
                    @click="emit('left')"
                />
            </div>
        </div>

        <div v-if="events.length" :class="rowClass">
            <span :class="labelClass">{{ $t('Just before') }}</span>
            <ul class="flex min-w-0 flex-col gap-1">
                <li
                    v-for="event in events"
                    :key="event.at + event.text"
                    class="flex flex-wrap items-baseline gap-x-2"
                >
                    <span class="min-w-0 break-words text-fg-primary">{{
                        event.text
                    }}</span>
                    <span class="text-[12px]/5 text-fg-muted tabular-nums"
                        >{{ moment(event.at) }},
                        {{ before(why, event.at) }}</span
                    >
                </li>
            </ul>
        </div>

        <div v-if="moved.length || same.length" :class="rowClass">
            <span :class="labelClass">{{ $t('At the same time') }}</span>
            <div class="flex min-w-0 flex-col gap-1">
                <p
                    v-for="one in moved"
                    :key="one.kind"
                    class="flex flex-wrap items-baseline gap-x-2"
                >
                    <Link
                        :href="lookedAt(one)"
                        :class="linkClass"
                        @click="emit('left')"
                        >{{ one.title }}</Link
                    >
                    <span class="font-medium text-fg-primary tabular-nums">{{
                        show(one.now, one.unit)
                    }}</span>
                    <span
                        v-if="one.usual !== null"
                        class="text-fg-muted tabular-nums"
                        >{{
                            $t('usually :value', {
                                value: show(one.usual, one.unit),
                            })
                        }}</span
                    >
                </p>
                <p v-if="same.length" class="text-pretty text-fg-muted">
                    {{
                        $t('As usual: :list.', {
                            list: same.map((one) => one.title).join(', '),
                        })
                    }}
                </p>
            </div>
        </div>

        <div v-if="why.messages.length" :class="rowClass">
            <span :class="labelClass">{{ $t('In the logs') }}</span>
            <ul class="flex min-w-0 flex-col gap-1.5">
                <li
                    v-for="line in why.messages"
                    :key="line.app + line.text"
                    class="flex min-w-0 flex-col"
                >
                    <span
                        class="line-clamp-2 font-ui-mono text-[12px]/[18px] break-words text-fg-primary"
                        :title="line.text"
                        >{{ line.text }}</span
                    >
                    <span class="text-[12px]/4 text-fg-muted"
                        >{{ line.app }},
                        {{
                            line.count === 1
                                ? $t('once')
                                : $t(':count times', {
                                      count: String(line.count),
                                  })
                        }}<template v-if="line.new">{{
                            ', ' + $t('not there at an ordinary time')
                        }}</template></span
                    >
                </li>
            </ul>
        </div>

        <div v-if="why.traces.length" :class="rowClass">
            <span :class="labelClass">{{ $t('Traces from then') }}</span>
            <ul class="flex min-w-0 flex-col gap-1">
                <li
                    v-for="trace in why.traces"
                    :key="trace.id"
                    class="flex flex-wrap items-baseline gap-x-2"
                >
                    <Link
                        :href="workspacePath(`/monitors/traces/${trace.id}`)"
                        class="min-w-0 break-words"
                        :class="linkClass"
                        @click="emit('left')"
                        >{{ trace.name }}</Link
                    >
                    <span class="tabular-nums">{{ show(trace.ms, 'ms') }}</span>
                    <span
                        v-if="trace.error"
                        class="min-w-0 truncate text-status-down"
                        :title="trace.failure ?? undefined"
                        >{{ trace.failure ?? $t('Failed') }}</span
                    >
                    <span class="text-[12px]/5 text-fg-muted tabular-nums">{{
                        moment(Math.floor(trace.at / 1000))
                    }}</span>
                </li>
            </ul>
        </div>

        <div
            v-if="ai"
            class="flex flex-wrap items-center gap-2 border-t-[0.5px] border-edge-row px-4 py-3"
        >
            <AskMurphy
                v-for="one in questions"
                :key="one.label"
                size="sm"
                :label="one.label"
                :prompt="one.prompt"
                :chart="chart"
                @asked="emit('left')"
            />
            <DashButton
                size="sm"
                :label="$t('Ask something else')"
                @click="(attach(chart), emit('left'))"
            />
        </div>
    </div>
</template>
