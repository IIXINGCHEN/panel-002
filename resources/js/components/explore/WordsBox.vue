<script setup lang="ts">
import { ArrowRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import AssistantRobot from '@/components/assistant/AssistantRobot.vue';
import DashButton from '@/components/dash/DashButton.vue';
import type { ChartKind } from '@/components/explore/explore';
import { save } from '@/components/explore/explore';
import { workspacePath } from '@/lib/workspaceRoute';

/** What someone wants to see, in their own words. It comes back as a query they can read and change. */
const { text, range } = defineProps<{
    /** What's on the page now, for "only the failed ones". */
    text: string | null;
    range: string | null;
}>();

export type Worded = {
    text: string;
    chart: ChartKind;
    range: string;
    note: string | null;
};

const emit = defineEmits<{ done: [answer: Worded] }>();

const words = ref('');
const busy = ref(false);
const note = ref<string | null>(null);
const wrong = ref<string | null>(null);

async function ask(): Promise<void> {
    const wanted = words.value.trim();
    if (wanted === '' || busy.value) return;
    busy.value = true;
    wrong.value = null;
    note.value = null;
    try {
        const answer = await save<Worded>(
            'POST',
            workspacePath('/monitors/explore/words'),
            { words: wanted, text, range },
        );
        note.value = answer.note;
        emit('done', answer);
    } catch (e) {
        wrong.value =
            e instanceof Error && e.message
                ? e.message
                : trans('That didn’t work. Try again.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <form class="flex flex-col gap-1.5" @submit.prevent="ask">
        <div
            class="flex h-10 items-center gap-2 rounded-[10px] border-[0.5px] border-edge-field bg-surface-well pr-1 pl-2 focus-within:border-edge-checkbox-hover"
        >
            <AssistantRobot small still class="size-6 shrink-0" />
            <input
                v-model="words"
                maxlength="500"
                autocomplete="off"
                :aria-label="$t('Say what you want to see')"
                :placeholder="
                    $t('Say what you want to see: slowest pages yesterday')
                "
                class="h-full min-w-0 flex-1 bg-transparent text-[13px]/5 text-ellipsis text-fg-primary outline-none placeholder:text-fg-muted max-sm:text-[16px]"
            />
            <DashButton
                type="submit"
                size="sm"
                :icon="ArrowRight"
                :aria-label="$t('Show it')"
                :title="$t('Show it')"
                :loading="busy"
                :disabled="words.trim() === ''"
            />
        </div>
        <p v-if="wrong" class="text-[12.5px]/5 text-status-down" role="alert">
            {{ wrong }}
        </p>
        <p
            v-else-if="note"
            class="text-[12.5px]/5 text-pretty text-fg-tertiary"
            role="status"
        >
            {{ note }}
        </p>
    </form>
</template>
