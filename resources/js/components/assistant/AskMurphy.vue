<script setup lang="ts">
import AssistantRobot from '@/components/assistant/AssistantRobot.vue';
import type { AskedChart } from '@/composables/useAssistant';
import { useAssistant } from '@/composables/useAssistant';

/** Asks Murphy something in one click, about a chart when there is one. */
const {
    label,
    prompt,
    chart = null,
    size = 'md',
} = defineProps<{
    label: string;
    /** What he's asked. Without it the chat opens with the chart ready, for them to say what. */
    prompt?: string;
    chart?: AskedChart | null;
    size?: 'md' | 'sm';
}>();

const emit = defineEmits<{ asked: [] }>();

const { askAbout, attach, streaming } = useAssistant();

function ask(): void {
    emit('asked');
    if (prompt) void askAbout(prompt, chart);
    else if (chart) attach(chart);
}
</script>

<template>
    <button
        type="button"
        class="dash-button dash-button--secondary"
        :class="{ 'dash-button--sm': size === 'sm' }"
        :disabled="streaming && !!prompt"
        :title="
            streaming && prompt
                ? $t('Murphy is busy with your last message')
                : undefined
        "
        @click="ask"
    >
        <AssistantRobot small still class="-my-1 -ml-1 size-5 shrink-0" />
        {{ label }}
    </button>
</template>
