<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import DashButton from '@/components/dash/DashButton.vue';
import MachineRobot from '@/components/machines/MachineRobot.vue';
import type { Machine } from '@/components/machines/machines';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { toast } from '@/lib/toast';

const { machine } = defineProps<{ machine: Machine }>();

const { isNew } = useDashboardDesign();

const command = 'sudo systemctl restart serverosd';

async function copy(): Promise<void> {
    try {
        await navigator.clipboard.writeText(command);
        toast.success(trans('Command copied'));
    } catch {
        toast.error(trans('Couldn’t copy the command'));
    }
}
</script>

<template>
    <div
        class="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-[10px] border border-[#f0695a]/40 bg-[#fdecea] px-4 py-3 text-[13px]/5 dark:bg-[#2c1418]"
        role="status"
        data-test="offline-banner"
    >
        <MachineRobot
            v-if="isNew"
            :seed="machine.id ?? 0"
            :name="machine.name"
            :icon-url="machine.iconUrl"
            asleep
        />
        <div class="min-w-0 flex-1 basis-64">
            <p class="font-medium text-[#b42318] dark:text-[#ff9c90]">
                {{ $t(':name is offline', { name: machine.name }) }}
            </p>
            <p class="text-fg-secondary">
                <template v-if="machine.lastSeen">
                    {{ $t('Last seen :when', { when: machine.lastSeen }) }}.
                </template>
                {{ $t('This page shows what it last reported.') }}
                {{ $t('If the server is up, restart the daemon on it.') }}
            </p>
        </div>
        <DashButton
            icon="copy"
            :label="$t('Copy restart command')"
            :title="command"
            @click="copy"
        />
    </div>
</template>
