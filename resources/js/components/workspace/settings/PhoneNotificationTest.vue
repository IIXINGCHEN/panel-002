<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { onMounted, ref } from 'vue';
import AppButton from '@/components/workspace/AppButton.vue';
import Tile from '@/components/workspace/Tile.vue';
import { toast } from '@/lib/toast';
import { SolarBellRing as BellRing } from '@/lib/solarIcons';
import { inNativeApp, testNotification } from '@/native/bridge';
import type { PhoneNotification } from '@/native/bridge';

// Settings › Profile, in the ServerOS app only: send yourself a sample alert, worded and linked the
// way the real ones will be, and see how it arrives on the lock screen and where a tap takes you.

defineProps<{
    tests: { key: string; message: PhoneNotification }[];
}>();

const native = ref(false);
const sent = ref<string | null>(null);

onMounted(() => {
    native.value = inNativeApp();
});

function send(key: string, message: PhoneNotification): void {
    testNotification(message, 5);
    sent.value = key;
    toast.success(
        trans('On its way. Lock your phone to see it on the lock screen.'),
    );
}
</script>

<template>
    <Tile
        v-if="native"
        id="phone-notifications"
        :title="$t('Phone notifications')"
        :description="
            $t(
                'Send yourself a sample alert. It arrives in 5 seconds, so there’s time to lock your phone.',
            )
        "
        :icon="BellRing"
    >
        <ul class="flex flex-col divide-y-[0.5px] divide-(--ds-divider)">
            <li
                v-for="test in tests"
                :key="test.key"
                class="flex items-center gap-4 py-3 first:pt-0 last:pb-0"
            >
                <span class="flex min-w-0 flex-1 flex-col">
                    <span class="text-[13px]/5 font-medium">{{
                        test.message.title
                    }}</span>
                    <span class="text-xs/4 text-(--ds-text-muted)">{{
                        test.message.body
                    }}</span>
                </span>
                <AppButton
                    size="sm"
                    :variant="sent === test.key ? 'secondary' : 'primary'"
                    @click="send(test.key, test.message)"
                >
                    {{ sent === test.key ? $t('Send again') : $t('Send') }}
                </AppButton>
            </li>
        </ul>
    </Tile>
</template>
