<script setup lang="ts">
import { computed, watch } from 'vue';
import ChartBody from '@/components/explore/ChartBody.vue';
import ChartSkeleton from '@/components/explore/ChartSkeleton.vue';
import type { Query, SourceInfo, When } from '@/components/explore/explore';
import type { Meaning } from '@/components/explore/meanings';
import { meanings } from '@/components/explore/meanings';
import { useAnswer } from '@/components/explore/useAnswer';
import WhatChanged from '@/components/explore/WhatChanged.vue';
import { marks, useWhy } from '@/components/explore/why';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';

/** One chart explained: what its figures mean, whether it moved, and why. */
const {
    title,
    about = null,
    query,
    text,
    when,
    source,
    ai = false,
} = defineProps<{
    title: string;
    /** What whoever made it says it's for. */
    about?: string | null;
    /** With what the page is filtered by in it, and the same as text. */
    query: Query;
    text: string;
    when: When;
    source: SourceInfo | undefined;
    ai?: boolean;
}>();
const open = defineModel<boolean>('open', { required: true });

const { why, error, looking, explain, clear } = useWhy();

watch(
    open,
    (is) => {
        if (is) void explain({ text, ...when });
        else clear();
    },
    { immediate: true },
);

/** The line it looked at, over the time it looked at. */
const { said } = useAnswer(() =>
    open.value && why.value && why.value.verdict !== 'empty'
        ? {
              text: why.value.text,
              from: why.value.from,
              to: why.value.to,
          }
        : null,
);
const words = computed<Meaning[]>(() => meanings(query, source));
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal max-h-[92dvh] gap-0 overflow-y-auto p-0 font-ui text-foreground sm:max-w-2xl"
        >
            <div class="flex flex-col gap-1 px-4 pt-5 pr-12 pb-4">
                <DialogTitle class="text-base/6 font-semibold text-pretty">{{
                    title
                }}</DialogTitle>
                <DialogDescription
                    class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >{{
                        about || $t('What it shows, and whether it’s changed.')
                    }}</DialogDescription
                >
            </div>
            <dl
                v-if="words.length"
                class="grid grid-cols-[132px_minmax(0,1fr)] gap-x-4 gap-y-1.5 px-4 pb-4 text-[13px]/5 max-sm:grid-cols-1 max-sm:gap-y-0.5"
            >
                <template v-for="word in words" :key="word.name">
                    <dt class="text-fg-tertiary">{{ word.name }}</dt>
                    <dd class="text-pretty text-fg-secondary max-sm:pb-1.5">
                        {{ word.text }}
                    </dd>
                </template>
            </dl>
            <div
                v-if="said && why && why.verdict !== 'empty'"
                class="h-44 border-t-[0.5px] border-edge-row pt-3 pb-1.5"
            >
                <ChartBody
                    :answer="said.answer"
                    chart="line"
                    :source="source"
                    :zoomable="false"
                    :legend="false"
                    :band="why.verdict === 'moved' ? why.stretch : null"
                    :marks="marks(why)"
                />
            </div>
            <div
                v-else-if="looking || (why && why.verdict !== 'empty')"
                class="h-44 border-t-[0.5px] border-edge-row pt-3 pb-1.5"
            >
                <ChartSkeleton />
            </div>
            <p
                v-if="looking"
                class="border-t-[0.5px] border-edge-row px-4 py-3.5 text-[13px]/5 text-fg-muted"
                role="status"
            >
                {{ $t('Looking at what changed…') }}
            </p>
            <p
                v-else-if="error"
                class="border-t-[0.5px] border-edge-row px-4 py-3.5 text-[13px]/5 text-status-down"
                role="alert"
            >
                {{ error }}
            </p>
            <WhatChanged
                v-else-if="why"
                :why="why"
                :chart="{ title, query: text, ...when }"
                :ai="ai"
                class="border-t-[0.5px] border-edge-row"
                @left="open = false"
            />
        </DialogContent>
    </Dialog>
</template>
