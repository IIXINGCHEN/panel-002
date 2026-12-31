<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import type { TelemetryMachine } from '@/components/telemetry/telemetry';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import AppButton from '@/components/workspace/AppButton.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import ToggleSwitch from '@/components/workspace/ToggleSwitch.vue';
import { workspacePath } from '@/lib/workspaceRoute';

const { machines } = defineProps<{ machines: TelemetryMachine[] }>();

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ done: [] }>();

const tracer = ref(true);
const busy = ref(false);

watch(open, (is) => {
    if (is) tracer.value = machines[0]?.collector?.tracer ?? true;
});

function turnOn(): void {
    router.post(
        workspacePath('/monitors/telemetry/machines'),
        { machines: machines.map((one) => one.id), tracer: tracer.value },
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
            onSuccess: () => {
                open.value = false;
                emit('done');
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-lg"
        >
            <div class="flex flex-col gap-1 px-5 pt-5">
                <DialogTitle class="text-base/6 font-semibold">{{
                    machines.length === 1
                        ? $t('App traces on :name', { name: machines[0].name })
                        : $t('App traces on :count machines', {
                              count: String(machines.length),
                          })
                }}</DialogTitle>
                <DialogDescription
                    class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >{{
                        $t(
                            'Runs an OpenTelemetry collector on the machine, in about 60 MB of memory. Apps that use OpenTelemetry send to it from their next deploy, with nothing to set up.',
                        )
                    }}</DialogDescription
                >
            </div>
            <div class="p-5">
                <div
                    class="flex items-start justify-between gap-4 rounded-[10px] border border-(--ds-border) px-4 py-3"
                >
                    <span class="flex flex-col gap-0.5">
                        <span class="text-[13px]/5 font-medium">{{
                            $t('Trace apps without OpenTelemetry too')
                        }}</span>
                        <span
                            class="text-xs/4 text-pretty text-(--ds-text-muted)"
                            >{{
                                $t(
                                    'Sees requests and queries from outside each app, whether it’s in Docker or running on the machine itself, with no code changes and no redeploy. It takes about 300 MB of memory and runs with full access to the machine.',
                                )
                            }}</span
                        >
                    </span>
                    <ToggleSwitch
                        v-model="tracer"
                        :label="$t('Trace apps without OpenTelemetry too')"
                    />
                </div>
            </div>
            <div
                class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
            >
                <AppButton size="sm" variant="quiet" @click="open = false">{{
                    $t('Cancel')
                }}</AppButton>
                <form @submit.prevent="turnOn">
                    <SubmitButton
                        :label="
                            machines.every((one) => one.collector)
                                ? $t('Save')
                                : $t('Turn on')
                        "
                        :busy-label="$t('Starting…')"
                        :processing="busy"
                    />
                </form>
            </div>
        </DialogContent>
    </Dialog>
</template>
