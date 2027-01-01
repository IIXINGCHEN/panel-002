<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { ref, useId } from 'vue';
import AssistantRobot from '@/components/assistant/AssistantRobot.vue';
import DashButton from '@/components/dash/DashButton.vue';
import { useAssistant } from '@/composables/useAssistant';

/** A dashboard from a sentence: Murphy lays it out, and shows it before anything is made. */
const { titled = false } = defineProps<{
    /** What it's in says “Tell Murphy what you want to see” already. */
    titled?: boolean;
}>();
const emit = defineEmits<{ asked: [] }>();

const { askAbout, streaming } = useAssistant();
const id = useId();
const words = ref('');

const ideas = [
    trans('How my apps are doing'),
    trans('Disk and memory on every machine'),
    trans('What’s failing, and where'),
];

function ask(what = words.value): void {
    const wanted = what.trim();
    if (wanted === '' || streaming.value) return;
    words.value = '';
    emit('asked');
    void askAbout(trans('Make me a dashboard: :what', { what: wanted }));
}
</script>

<template>
    <form class="flex flex-col gap-2" @submit.prevent="ask()">
        <label
            v-if="!titled"
            :for="id"
            class="flex items-center gap-1.5 text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
        >
            <AssistantRobot small still class="-my-1 -ml-0.5 size-6 shrink-0" />
            {{ $t('Tell Murphy what you want to see') }}
        </label>
        <div class="flex gap-2">
            <input
                :id="id"
                v-model="words"
                :aria-label="
                    titled ? $t('Tell Murphy what you want to see') : undefined
                "
                maxlength="500"
                autocomplete="off"
                :placeholder="$t('Checkout: how fast, what fails, and why')"
                class="h-9 min-w-0 flex-1 rounded-[8px] border-[0.5px] border-edge-field bg-surface-well px-3 text-[13px]/5 text-fg-primary outline-none placeholder:text-fg-muted focus-visible:border-edge-checkbox-hover max-sm:text-[16px]"
            />
            <DashButton
                type="submit"
                class="h-9!"
                :label="$t('Build it')"
                :disabled="streaming || words.trim() === ''"
            />
        </div>
        <div class="flex flex-wrap gap-1.5">
            <button
                v-for="idea in ideas"
                :key="idea"
                type="button"
                class="cursor-pointer rounded-full border-[0.5px] border-edge-control px-2.5 py-0.5 text-[12px]/5 text-fg-tertiary transition-colors hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring) disabled:cursor-default disabled:opacity-60"
                :disabled="streaming"
                @click="ask(idea)"
            >
                {{ idea }}
            </button>
        </div>
    </form>
</template>
