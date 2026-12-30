<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import type { MachineTailnet } from '@/components/integrations/tailscale';
import { toast } from '@/lib/toast';

const { device, settingsUrl = null } = defineProps<{
    device: NonNullable<MachineTailnet['device']>;
    settingsUrl?: string | null;
}>();

async function copy(text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        toast.success(trans('Copied.'));
    } catch {
        toast.error(trans('Couldn’t copy. Select it and copy it yourself.'));
    }
}
</script>

<template>
    <DashTray
        icon="globe-fill"
        :title="$t('On the tailnet')"
        panel-class="justify-center px-[18px] py-3"
    >
        <template v-if="settingsUrl" #actions>
            <DashButton
                size="sm"
                :label="$t('Settings')"
                :href="`${settingsUrl}#tailscale`"
            />
        </template>
        <div class="flex items-center gap-2.5">
            <BrandLogo name="tailscale" />
            <span class="flex min-w-0 flex-1 flex-col text-[13px]">
                <button
                    type="button"
                    class="cursor-copy truncate text-left font-ui-mono leading-[18px] font-medium tracking-[-0.01em] text-fg-primary"
                    :title="$t('Copy the address')"
                    @click="copy(device.address ?? device.name)"
                >
                    {{ device.address ?? '–' }}
                </button>
                <button
                    type="button"
                    class="cursor-copy truncate text-left leading-5 text-fg-tertiary"
                    :title="$t('Copy the tailnet name')"
                    @click="copy(device.name)"
                >
                    {{ device.name }}
                </button>
            </span>
            <span
                class="size-1.5 shrink-0 rounded-full"
                :class="device.online ? 'bg-status-live' : 'bg-status-stopped'"
                :title="device.online ? $t('Connected') : $t('Not connected')"
            />
        </div>
    </DashTray>
</template>
