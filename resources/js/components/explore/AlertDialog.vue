<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import ChartBody from '@/components/explore/ChartBody.vue';
import ChartSkeleton from '@/components/explore/ChartSkeleton.vue';
import { secondsOf } from '@/components/explore/alerts';
import type { Limit, Query, SourceInfo } from '@/components/explore/explore';
import {
    everyName,
    figureName,
    figureOf,
    ready,
    show,
    stepName,
    unitName,
} from '@/components/explore/explore';
import QueryBuilder from '@/components/explore/QueryBuilder.vue';
import { useAnswer } from '@/components/explore/useAnswer';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SelectMenu } from '@/components/ui/select';
import AppButton from '@/components/workspace/AppButton.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import { workspacePath } from '@/lib/workspaceRoute';

export type AlertDraft = {
    id?: number;
    name: string;
    query: Query;
    looksBack: string;
    side: 'above' | 'below';
    limit: number | null;
    every: number;
};

const { sources, draft } = defineProps<{
    sources: SourceInfo[];
    draft: AlertDraft;
}>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({
    name: '',
    query: draft.query,
    looks_back: '15m',
    limit_side: 'above' as 'above' | 'below',
    limit_value: '' as string | number,
    every: 60,
});
/** Bytes and big numbers are typed in whatever people think in. */
const size = ref(1);

const source = computed(() =>
    sources.find((one) => one.key === form.query.source),
);
const figure = computed(() => figureOf(source.value, form.query.show[0]));
const sizes = computed(() => {
    const unit = figure.value.unit;

    return unit === 'bytes' || unit === 'bytes_per_second'
        ? [
              { value: 1024 ** 2, label: 'MB' },
              { value: 1024 ** 3, label: 'GB' },
              { value: 1024 ** 4, label: 'TB' },
          ]
        : unit === 'ms'
          ? [
                { value: 1, label: 'ms' },
                { value: 1000, label: trans('seconds') },
                { value: 60000, label: trans('minutes') },
            ]
          : [];
});

watch(
    open,
    (is) => {
        if (!is) return;
        // An alert watches the first figure, and splits it if the chart did.
        form.defaults({
            name: draft.name,
            query: { ...draft.query, show: draft.query.show.slice(0, 1) },
            looks_back: draft.looksBack,
            limit_side: draft.side,
            limit_value: draft.limit ?? '',
            every: draft.every,
        });
        form.reset();
        form.clearErrors();
        size.value =
            [...sizes.value]
                .reverse()
                .find((one) => draft.limit !== null && draft.limit >= one.value)
                ?.value ??
            sizes.value[0]?.value ??
            1;
        if (draft.limit !== null) form.limit_value = draft.limit / size.value;
    },
    { immediate: true },
);
watch(
    () => figure.value.unit,
    () => (size.value = sizes.value[0]?.value ?? 1),
);

const limit = computed<Limit | null>(() => {
    const value = Number(form.limit_value);

    return form.limit_value === '' || !Number.isFinite(value)
        ? null
        : { value: value * size.value, side: form.limit_side };
});

const { said, error, loading } = useAnswer(
    () => (open.value ? { query: ready(form.query), range: '24h' } : null),
    250,
);

/** How often it would have gone off, so the limit isn't a guess. */
const past = computed(() => {
    const answer = said.value?.answer;
    const at = limit.value;
    if (!answer || !at) return null;
    const over = (value: number | null | undefined): boolean =>
        value !== null &&
        value !== undefined &&
        (at.side === 'above' ? value > at.value : value < at.value);
    const lines = answer.by.length
        ? answer.groups.map((group) => group.points[0] ?? [])
        : [answer.points?.[0] ?? []];
    const count = answer.at.filter((_, i) =>
        lines.some((line) => over(line[i])),
    ).length;

    return count === 0
        ? trans('Nothing in the last 24 hours was past this.')
        : trans(
              'In the last 24 hours, :count of :all points on this chart were past this.',
              { count: String(count), all: String(answer.at.length) },
          );
});

const everyOptions = computed(() =>
    [60, 300, 900, 3600].map((value) => ({
        value,
        label: everyName(value),
    })),
);
const backOptions = computed(() =>
    ['5m', '15m', '30m', '1h', '3h', '6h', '12h', '24h'].map((value) => ({
        value,
        label:
            value === '1h'
                ? trans('the last hour')
                : trans('the last :time', {
                      time:
                          value === '24h'
                              ? trans('24 hours')
                              : stepName(secondsOf(value)),
                  }),
    })),
);

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };
    form.transform((data) => ({
        ...data,
        query: ready(data.query),
        limit_value: limit.value?.value ?? null,
    }));
    if (draft.id) {
        form.put(workspacePath(`/monitors/alerts/${draft.id}`), options);
    } else form.post(workspacePath('/monitors/alerts'), options);
}

const labelClass = 'text-[13px]/5 font-medium text-(--ds-text-muted)';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal max-h-[92dvh] gap-0 overflow-y-auto p-0 font-ui text-foreground sm:max-w-2xl"
        >
            <form class="flex flex-col" @submit.prevent="submit">
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        draft.id ? $t('Edit alert') : $t('New alert')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                        >{{
                            $t(
                                'It goes to the same places as your other alerts: email, chat and webhooks.',
                            )
                        }}</DialogDescription
                    >
                    <GuideButton
                        class="mt-1.5 self-start"
                        to="/guides/chart-alerts#when-it-goes-off"
                        :label="$t('When does it go off?')"
                    />
                </div>
                <div class="flex flex-col gap-4 p-5">
                    <div class="flex flex-col gap-1.5">
                        <label for="alert-name" :class="labelClass">{{
                            $t('Name')
                        }}</label>
                        <Input
                            id="alert-name"
                            v-model="form.name"
                            :placeholder="$t('Checkout is slow')"
                            maxlength="80"
                            autocomplete="off"
                            required
                        />
                        <InputError :message="form.errors.name" />
                    </div>

                    <div class="flex flex-col gap-2">
                        <span :class="labelClass">{{ $t('Watch') }}</span>
                        <div
                            class="rounded-[10px] border border-(--ds-border) p-3"
                        >
                            <QueryBuilder
                                v-model="form.query"
                                :sources="sources"
                                one
                            />
                        </div>
                        <InputError
                            :message="form.errors.query ?? error?.message"
                        />
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <span :class="labelClass">{{
                            $t('Tell us when it’s')
                        }}</span>
                        <div class="flex flex-wrap items-center gap-2">
                            <SelectMenu
                                v-model="form.limit_side"
                                :options="[
                                    { value: 'above', label: $t('above') },
                                    { value: 'below', label: $t('below') },
                                ]"
                                :aria-label="$t('Which side of the limit')"
                                class="ds-raised-button h-8 w-28 text-[13px]"
                            />
                            <Input
                                v-model="form.limit_value"
                                type="number"
                                step="any"
                                class="w-32"
                                :aria-label="$t('Alert limit')"
                                required
                            />
                            <SelectMenu
                                v-if="sizes.length"
                                v-model="size"
                                :options="sizes"
                                :aria-label="$t('Unit')"
                                class="ds-raised-button h-8 w-28 text-[13px]"
                            />
                            <span
                                v-else-if="unitName(figure.unit)"
                                class="text-[13px]/5 text-(--ds-text-muted)"
                                >{{ unitName(figure.unit) }}</span
                            >
                            <span
                                class="text-[13px]/5 text-(--ds-text-muted)"
                                >{{ $t('over') }}</span
                            >
                            <SelectMenu
                                v-model="form.looks_back"
                                :options="backOptions"
                                :aria-label="$t('Over how long')"
                                class="ds-raised-button h-8 w-44 text-[13px]"
                            />
                        </div>
                        <InputError
                            :message="
                                form.errors.limit_value ??
                                form.errors.looks_back
                            "
                        />
                    </div>

                    <div
                        class="flex flex-col gap-1 rounded-[10px] border border-(--ds-border) pt-2 pb-2"
                    >
                        <p class="px-3 text-[12.5px]/5 text-(--ds-text-muted)">
                            {{ figureName(figure)
                            }}<template v-if="said">{{
                                ': ' +
                                show(said.answer.totals[0], figure.unit) +
                                ' ' +
                                $t('in the last 24 hours')
                            }}</template>
                        </p>
                        <div
                            class="h-44 transition-opacity"
                            :class="loading && said ? 'opacity-60' : ''"
                        >
                            <ChartBody
                                v-if="said"
                                :answer="said.answer"
                                chart="line"
                                :source="source"
                                :limit="limit"
                                :zoomable="false"
                            />
                            <ChartSkeleton v-else-if="loading" />
                        </div>
                        <p
                            v-if="past"
                            class="px-3 text-[12.5px]/5 text-(--ds-text-muted)"
                        >
                            {{ past }}
                        </p>
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <span :class="labelClass">{{ $t('Check it') }}</span>
                        <SelectMenu
                            v-model="form.every"
                            :options="everyOptions"
                            :aria-label="$t('Check it')"
                            class="ds-raised-button h-8 w-44 text-[13px]"
                        />
                        <span class="text-xs/4 text-(--ds-text-muted)">{{
                            $t(
                                'It takes two checks in a row to go off, so one odd minute doesn’t wake anyone.',
                            )
                        }}</span>
                        <InputError :message="form.errors.every" />
                    </div>
                </div>
                <div
                    class="flex justify-end gap-2 border-t border-(--ds-divider) px-5 py-3.5"
                >
                    <AppButton size="sm" @click="open = false">{{
                        $t('Cancel')
                    }}</AppButton>
                    <SubmitButton
                        :label="draft.id ? $t('Save') : $t('Add alert')"
                        :processing="form.processing"
                        :disabled="form.limit_value === ''"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
