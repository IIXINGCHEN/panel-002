<script setup lang="ts">
import { X } from '@lucide/vue';
import DialogClose from './DialogClose.vue';

// The way out at the top right of a window whose header holds it, instead of DialogContent's own
// close button: the key to press with a keyboard, a button to tap on a phone.
</script>

<template>
    <span class="flex shrink-0 items-center">
        <kbd
            class="flex h-5 items-center rounded-[5px] border-[0.5px] border-edge-strong px-1.5 font-ui text-[11px]/[14px] text-fg-muted max-md:hidden"
            aria-hidden="true"
            >Esc</kbd
        >
        <DialogClose
            class="relative flex size-5 cursor-pointer items-center justify-center rounded-md text-fg-tertiary outline-none before:absolute before:-inset-3 focus-visible:outline-2 focus-visible:outline-(--ds-ring) md:hidden"
            :aria-label="$t('Close')"
        >
            <X class="size-4" />
        </DialogClose>
    </span>
</template>
