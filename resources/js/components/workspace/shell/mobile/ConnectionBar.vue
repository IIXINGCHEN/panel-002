<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { CircleCheck, WifiOff } from '@lucide/vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';

// A slim line at the top of the page when the panel can't be reached: the phone is offline, or a
// request failed on the way. The page stays as it was, with the time it was last up to date. When
// the connection comes back the page reloads itself and the line says so for a moment.

const offline = ref(false);
const back = ref(false);
const seenAt = ref(new Date());

let backTimer: ReturnType<typeof setTimeout> | undefined;
const stops: (() => void)[] = [];

function wentOffline(): void {
    offline.value = true;
    back.value = false;
    clearTimeout(backTimer);
}

function cameBack(reload: boolean): void {
    if (!offline.value) {
        return;
    }

    offline.value = false;
    back.value = true;
    clearTimeout(backTimer);
    backTimer = setTimeout(() => (back.value = false), 2400);

    if (reload) {
        router.reload();
    }
}

function onOnline(): void {
    cameBack(true);
}

function seen(): string {
    return seenAt.value.toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });
}

onMounted(() => {
    offline.value = navigator.onLine === false;
    window.addEventListener('offline', wentOffline);
    window.addEventListener('online', onOnline);
    stops.push(
        router.on('success', () => {
            seenAt.value = new Date();
            cameBack(false);
        }),
        router.on('networkError', wentOffline),
    );
});

onBeforeUnmount(() => {
    clearTimeout(backTimer);
    window.removeEventListener('offline', wentOffline);
    window.removeEventListener('online', onOnline);
    stops.forEach((stop) => stop());
});
</script>

<template>
    <div role="status" aria-live="polite" class="shrink-0 empty:hidden">
        <p
            v-if="offline"
            class="flex items-center gap-2 border-b-[0.5px] border-edge bg-surface-card px-4 py-2 text-[13px]/5 text-fg-secondary"
            data-test="connection-offline"
        >
            <WifiOff
                class="size-4 shrink-0 text-(--ds-amber)"
                :stroke-width="1.8"
                aria-hidden="true"
            />
            <span class="min-w-0">{{
                $t('You’re offline. Showing what you saw at :time.', {
                    time: seen(),
                })
            }}</span>
        </p>
        <p
            v-else-if="back"
            class="flex items-center gap-2 border-b-[0.5px] border-edge bg-surface-card px-4 py-2 text-[13px]/5 text-fg-secondary"
        >
            <CircleCheck
                class="size-4 shrink-0 text-(--ds-green)"
                :stroke-width="1.8"
                aria-hidden="true"
            />
            <span>{{ $t('Back online') }}</span>
        </p>
    </div>
</template>
