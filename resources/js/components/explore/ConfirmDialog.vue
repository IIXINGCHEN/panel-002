<script setup lang="ts">
import DashButton from '@/components/dash/DashButton.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';

/** Are you sure, for what can't be undone. */
const {
    title,
    detail,
    action,
    busy = false,
    error = null,
} = defineProps<{
    title: string;
    detail: string;
    action: string;
    busy?: boolean;
    error?: string | null;
}>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ confirm: [] }>();
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-1 p-5">
                <DialogTitle class="text-base/6 font-semibold">{{
                    title
                }}</DialogTitle>
                <DialogDescription
                    class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >{{ detail }}</DialogDescription
                >
                <p
                    v-if="error"
                    class="pt-1 text-[13px]/5 text-(--ds-red)"
                    role="alert"
                >
                    {{ error }}
                </p>
            </div>
            <div
                class="flex items-center justify-end gap-2 border-t border-(--ds-divider) px-4 py-3"
            >
                <DashButton
                    size="sm"
                    :label="$t('Cancel')"
                    @click="open = false"
                />
                <DashButton
                    size="sm"
                    variant="danger"
                    :label="action"
                    :disabled="busy"
                    @click="emit('confirm')"
                />
            </div>
        </DialogContent>
    </Dialog>
</template>
