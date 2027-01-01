<script setup lang="ts">
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import ReleaseNotesList from '@/components/workspace/ReleaseNotesList.vue';
import type { ReleaseNote } from '@/lib/releaseNotes';

defineProps<{ title: string; description: string; notes: ReleaseNote[] }>();
const open = defineModel<boolean>('open', { required: true });
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal flex max-h-[85vh] flex-col gap-0 overflow-hidden p-0 font-ui text-foreground sm:max-w-lg"
        >
            <div
                class="flex shrink-0 flex-col gap-1 border-b border-(--ds-border) py-4 pr-12 pl-5"
            >
                <DialogTitle class="text-base/6 font-semibold">{{
                    title
                }}</DialogTitle>
                <DialogDescription
                    class="text-[13px]/5 text-(--ds-text-muted)"
                    >{{ description }}</DialogDescription
                >
            </div>
            <div class="min-h-0 overflow-y-auto px-5 py-4">
                <ReleaseNotesList :notes="notes" />
            </div>
            <div
                v-if="$slots.default"
                class="flex shrink-0 justify-end gap-2 border-t border-(--ds-border) px-5 py-3"
            >
                <slot />
            </div>
        </DialogContent>
    </Dialog>
</template>
