<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AskMurphy from '@/components/assistant/AskMurphy.vue';
import DashButton from '@/components/dash/DashButton.vue';
import type { LogLine } from '@/components/logs/lines';
import { fullTime, levelName, structured } from '@/components/logs/lines';
import LogText from '@/components/logs/LogText.vue';
import { workspacePath } from '@/lib/workspaceRoute';

/** Everything about one line, under it, and what to do from there. */
const {
    line,
    message,
    service,
    machine = null,
    search = null,
    ai = false,
    around = true,
    only = true,
} = defineProps<{
    line: LogLine;
    /** What it says, with the lines that go on from it: all of a stack trace, not its first line. */
    message: string;
    service: string;
    machine?: string | null;
    search?: string | null;
    ai?: boolean;
    /** Whether to offer the lines around it, and just its service. */
    around?: boolean;
    only?: boolean;
}>();

const emit = defineEmits<{ around: []; only: []; copy: [] }>();

const read = computed(() =>
    message === line.message ? structured(line) : null,
);
const facts = computed(() => [
    { label: trans('Time'), value: fullTime(line.at) },
    { label: trans('Level'), value: levelName(line.level) },
    { label: trans('Service'), value: service, title: line.service },
    ...(machine === null ? [] : [{ label: trans('Machine'), value: machine }]),
    {
        label: trans('Written to'),
        value: line.stream === 'journal' ? trans('system log') : line.stream,
    },
]);
const question = computed(() =>
    trans(
        line.level === 'error' || line.level === 'warn'
            ? 'What does this log line from :service mean, why does it happen and how do I fix it?'
            : 'What does this log line from :service mean?',
        { service },
    ).concat(`\n\n${message.slice(0, 3000)}`),
);
</script>

<template>
    <div
        class="mx-3 mt-1 mb-2.5 flex flex-col overflow-hidden rounded-[9px] border-[0.5px] border-edge-control bg-surface-tray-panel shadow-card"
    >
        <dl
            class="flex flex-wrap gap-x-7 gap-y-2 border-b-[0.5px] border-edge-row px-3.5 pt-2.5 pb-3 font-ui"
        >
            <div v-for="fact in facts" :key="fact.label" class="min-w-0">
                <dt class="text-[11.5px]/4 text-fg-muted">{{ fact.label }}</dt>
                <dd
                    class="truncate text-[12.5px]/5 text-fg-primary"
                    :title="'title' in fact ? fact.title : undefined"
                >
                    {{ fact.value }}
                </dd>
            </div>
        </dl>
        <dl
            v-if="read"
            class="grid max-h-80 grid-cols-[minmax(0,auto)_minmax(0,1fr)] gap-x-5 gap-y-1 overflow-auto px-3.5 py-3 font-ui-mono text-[12px]/5"
        >
            <template v-for="[name, value] in read.data" :key="name">
                <dt class="truncate text-fg-muted">{{ name }}</dt>
                <dd class="break-words whitespace-pre-wrap text-fg-primary">
                    <LogText :text="value" :search="search" />
                </dd>
            </template>
        </dl>
        <pre
            v-else
            class="max-h-80 overflow-auto px-3.5 py-3 font-ui-mono text-[12px]/5 break-words whitespace-pre-wrap text-fg-primary"
        ><LogText :text="message" :search="search" /></pre>
        <div
            class="flex flex-wrap gap-2 border-t-[0.5px] border-edge-row bg-surface-tray px-3 py-2.5"
        >
            <AskMurphy
                v-if="ai"
                size="sm"
                :label="$t('What does this mean?')"
                :prompt="question"
            />
            <DashButton
                v-if="line.trace"
                size="sm"
                :label="$t('See the trace')"
                :href="workspacePath(`/monitors/traces/${line.trace}`)"
            />
            <DashButton
                v-if="around"
                size="sm"
                :label="$t('Lines around it')"
                @click="emit('around')"
            />
            <DashButton
                v-if="only"
                size="sm"
                :label="$t('Only this service')"
                @click="emit('only')"
            />
            <DashButton size="sm" :label="$t('Copy')" @click="emit('copy')" />
        </div>
    </div>
</template>
