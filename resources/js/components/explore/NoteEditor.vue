<script setup lang="ts">
import { ref, watch } from 'vue';
import type { Tile } from '@/components/explore/explore';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import AppButton from '@/components/workspace/AppButton.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';

/** Words on a dashboard: what it's for, who to ask, a link to the runbook. */
const { tile } = defineProps<{ tile: Tile | null }>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ done: [tile: Omit<Tile, 'id'>] }>();

const title = ref('');
const text = ref('');

watch(
    open,
    (is) => {
        if (!is) return;
        title.value = tile?.title ?? '';
        text.value = tile?.text ?? '';
    },
    { immediate: true },
);

function finish(): void {
    emit('done', {
        kind: 'note',
        title: title.value.trim(),
        text: text.value.trim(),
        w: tile?.w ?? 6,
        h: tile?.h ?? 2,
    });
    open.value = false;
}

const labelClass = 'text-[13px]/5 font-medium text-(--ds-text-muted)';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <form class="flex flex-col" @submit.prevent="finish">
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        tile ? $t('Edit note') : $t('Add a note')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                        >{{
                            $t(
                                'What this dashboard is for, who to ask, or a link to what to do. Links can be clicked.',
                            )
                        }}</DialogDescription
                    >
                </div>
                <div class="flex flex-col gap-4 p-5">
                    <div class="flex flex-col gap-1.5">
                        <label for="note-title" :class="labelClass"
                            >{{ $t('Title') }}
                            <span class="font-normal">{{
                                $t('(optional)')
                            }}</span></label
                        >
                        <Input
                            id="note-title"
                            v-model="title"
                            maxlength="100"
                            autocomplete="off"
                        />
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="note-text" :class="labelClass">{{
                            $t('Note')
                        }}</label>
                        <textarea
                            id="note-text"
                            v-model="text"
                            rows="6"
                            maxlength="2000"
                            required
                            class="w-full resize-y rounded-[8px] border-[0.5px] border-edge-field bg-surface-well px-3 py-2 text-[13px]/5 text-fg-primary outline-none placeholder:text-fg-muted focus-visible:border-edge-checkbox-hover"
                        />
                    </div>
                </div>
                <div
                    class="flex justify-end gap-2 border-t border-(--ds-divider) px-5 py-3.5"
                >
                    <AppButton size="sm" @click="open = false">{{
                        $t('Cancel')
                    }}</AppButton>
                    <SubmitButton :label="tile ? $t('Done') : $t('Add note')" />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
