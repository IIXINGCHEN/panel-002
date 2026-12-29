<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import AppButton from '@/components/workspace/AppButton.vue';

const { url } = defineProps<{
    icons: string[];
    picked: string | null;
    /** Where the picked icon is saved. */
    url: string;
    description: string;
    /** A workspace's logo is a square, a person's picture is round. */
    square?: boolean;
}>();

const open = ref(false);
const saving = ref(false);

const labels: Record<string, string> = {
    antennae: 'Robot with antennae',
    beacon: 'Robot with a beacon',
    headphones: 'Robot with headphones',
    shades: 'Robot with shades',
    beanie: 'Robot with a beanie',
    horns: 'Robot with horns',
    propeller: 'Robot with a propeller',
    helmet: 'Robot with a helmet',
    earmuffs: 'Robot with earmuffs',
    cap: 'Robot with a cap',
    terminal: 'Terminal',
    browser: 'Browser window',
    chip: 'Chip',
    server: 'Server',
    floppy: 'Floppy disk',
};

function pick(icon: string): void {
    router.post(
        url,
        { icon },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (saving.value = true),
            onSuccess: () => (open.value = false),
            onFinish: () => (saving.value = false),
        },
    );
}
</script>

<template>
    <slot name="trigger" :show="() => (open = true)">
        <AppButton size="xs" @click="open = true">
            {{ $t('Pick an icon') }}
        </AppButton>
    </slot>

    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal font-ui text-foreground sm:max-w-md"
        >
            <DialogHeader>
                <DialogTitle>{{ $t('Pick an icon') }}</DialogTitle>
                <DialogDescription>
                    {{ description }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid grid-cols-5 gap-3">
                <button
                    v-for="icon in icons"
                    :key="icon"
                    type="button"
                    :disabled="saving"
                    :aria-label="$t(labels[icon] ?? icon)"
                    :aria-pressed="picked === icon"
                    :class="square ? 'rounded-[12px]' : 'rounded-full'"
                    class="cursor-pointer outline-2 outline-offset-2 outline-transparent focus-visible:outline-(--ds-ring) disabled:cursor-default aria-pressed:outline-(--ds-text)"
                    @click="pick(icon)"
                >
                    <img
                        :src="`/images/avatars/${icon}.png`"
                        alt=""
                        class="aspect-square w-full rounded-[inherit]"
                        draggable="false"
                    />
                </button>
            </div>
        </DialogContent>
    </Dialog>
</template>
