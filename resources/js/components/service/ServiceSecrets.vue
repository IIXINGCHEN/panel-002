<script setup lang="ts">
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import type { ServiceApp } from '@/components/service/serviceTypes';

defineProps<{
    secrets: NonNullable<ServiceApp['secrets']>;
    canManage: boolean;
    canRedeploy: boolean;
    redeploying: boolean;
}>();

defineEmits<{ redeploy: [] }>();

const row =
    'flex min-w-0 items-center gap-3 border-t-[0.5px] border-edge-tray-panel px-3.5 py-2.5 first:border-t-0';
</script>

<template>
    <DashTray
        icon="key-fill"
        :title="$t('Secrets')"
        :meta="secrets.account"
        panel-class="py-0.5"
    >
        <ul>
            <li v-if="secrets.newer.length" :class="row">
                <span class="min-w-0 flex-1 text-[13px]/5 text-fg-secondary">{{
                    $t(
                        'A secret this app uses changed in OpenBao (:secrets). Deploy it again to pick it up.',
                        { secrets: secrets.newer.join(', ') },
                    )
                }}</span>
                <DashButton
                    v-if="canManage"
                    size="sm"
                    variant="primary"
                    :label="$t('Deploy again')"
                    :loading="redeploying"
                    :disabled="
                        !canRedeploy || redeploying || secrets.gone.length > 0
                    "
                    @click="$emit('redeploy')"
                />
            </li>
            <li v-if="secrets.gone.length" :class="row">
                <span class="min-w-0 flex-1 text-[13px]/5 text-fg-secondary">{{
                    $t(
                        'A secret this app uses can’t be read in OpenBao (:secrets). Deploying it again fails until there’s a version to read.',
                        { secrets: secrets.gone.join(', ') },
                    )
                }}</span>
            </li>
        </ul>
    </DashTray>
</template>
