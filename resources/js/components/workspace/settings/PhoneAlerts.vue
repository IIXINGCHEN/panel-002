<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { onMounted, ref } from 'vue';
import Tile from '@/components/workspace/Tile.vue';
import ToggleSwitch from '@/components/workspace/ToggleSwitch.vue';
import { SolarBellRing as BellRing } from '@/lib/solarIcons';
import { toast } from '@/lib/toast';
import { inNativeApp } from '@/native/bridge';
import { turnOffPhoneAlerts, turnOnPhoneAlerts } from '@/native/push';

// Settings › Profile, in the ServerOS app only: whether this phone gets alerts, and which ones it
// gets from this workspace.

type Choice = 'all' | 'problems' | 'none';

const props = defineProps<{
    on: boolean;
    choice: Choice;
    user: number;
    /** Alerts go to owners and admins. */
    getsAlerts: boolean;
}>();

const emit = defineEmits<{ choose: [choice: Choice] }>();

const native = ref(false);
const on = ref(props.on);
const busy = ref(false);
const problem = ref<string | null>(null);

onMounted(() => {
    native.value = inNativeApp();
});

async function set(next: boolean): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    problem.value = null;
    on.value = next;
    if (next) {
        const result = await turnOnPhoneAlerts(props.user);
        on.value = result === 'on';
        problem.value = {
            on: null,
            denied: trans(
                'Notifications are off for ServerOS on this phone. Turn them on in the phone’s Settings, under Notifications, then try again.',
            ),
            unavailable: trans('This version of the app can’t get alerts.'),
            'old-app': trans('Update the ServerOS app to get alerts here.'),
            failed: trans('Couldn’t turn alerts on. Try again.'),
        }[result];
    } else if (!(await turnOffPhoneAlerts())) {
        on.value = true;
        toast.error(trans('Couldn’t save that. Try again.'));
    }
    busy.value = false;
}
</script>

<template>
    <Tile
        v-if="native"
        id="phone-notifications"
        :title="$t('Alerts on this phone')"
        :icon="BellRing"
    >
        <div class="flex flex-col gap-6">
            <div class="flex items-center justify-between gap-4">
                <span class="flex flex-col">
                    <span class="text-[13px]/5 font-medium">{{
                        $t('Send alerts to this phone')
                    }}</span>
                    <span class="text-xs/4 text-(--ds-text-muted)">{{
                        $t(
                            'When something breaks and when it’s fixed. A locked phone only shows what kind of alert it is.',
                        )
                    }}</span>
                    <span
                        v-if="problem"
                        class="mt-1 text-xs/4 text-(--ds-red)"
                        role="alert"
                        >{{ problem }}</span
                    >
                </span>
                <ToggleSwitch
                    :model-value="on"
                    :label="$t('Send alerts to this phone')"
                    :disabled="busy"
                    @update:model-value="set"
                />
            </div>
            <div v-if="on" class="flex flex-col gap-2">
                <span class="text-[13px]/5 font-medium">{{
                    $t('From this workspace')
                }}</span>
                <div
                    class="ds-segments self-start"
                    role="group"
                    :aria-label="$t('From this workspace')"
                >
                    <button
                        v-for="[value, label] in [
                            ['all', $t('Everything')],
                            ['problems', $t('Only problems')],
                            ['none', $t('None')],
                        ] as [Choice, string][]"
                        :key="value"
                        type="button"
                        class="cursor-pointer"
                        :aria-pressed="choice === value"
                        :disabled="!getsAlerts"
                        @click="emit('choose', value)"
                    >
                        {{ label }}
                    </button>
                </div>
                <span
                    v-if="!getsAlerts"
                    class="text-xs/4 text-(--ds-text-muted)"
                    >{{
                        $t(
                            'Alerts go to owners and admins; ask one to change your role if you need them.',
                        )
                    }}</span
                >
            </div>
        </div>
    </Tile>
</template>
