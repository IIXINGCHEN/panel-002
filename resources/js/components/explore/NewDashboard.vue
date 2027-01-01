<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import AskForDashboard from '@/components/explore/AskForDashboard.vue';
import type { ChartKind } from '@/components/explore/explore';
import TemplateList from '@/components/explore/TemplateList.vue';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import { workspacePath } from '@/lib/workspaceRoute';

export type Template = {
    key: string;
    name: string;
    about: string;
    charts: [ChartKind, number, number][];
    /** The sources its charts look at. */
    sources: string[];
};

/** An empty one with a name, or one of the ready-made ones. */
const { templates, ai = false } = defineProps<{
    templates: Template[];
    ai?: boolean;
}>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({ name: '' });

watch(open, (is) => {
    if (!is) return;
    form.reset();
    form.clearErrors();
});

function submit(): void {
    form.post(workspacePath('/monitors/dashboards'));
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal max-h-[92dvh] gap-0 overflow-y-auto p-0 font-ui text-foreground sm:max-w-lg"
        >
            <form
                class="flex flex-col gap-4 px-5 pt-5 pb-5"
                @submit.prevent="submit"
            >
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('New dashboard')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                        >{{
                            ai
                                ? $t(
                                      'Name an empty one, have Murphy build it, or start from one below.',
                                  )
                                : $t(
                                      'Name an empty one, or start from one below.',
                                  )
                        }}</DialogDescription
                    >
                </div>
                <div class="flex flex-col gap-1.5">
                    <div class="flex gap-2">
                        <Input
                            v-model="form.name"
                            :aria-label="$t('Name')"
                            :placeholder="$t('Checkout')"
                            maxlength="80"
                            autocomplete="off"
                            required
                            class="h-9! flex-1"
                        />
                        <SubmitButton
                            class="h-9!"
                            :label="$t('Create')"
                            :processing="form.processing"
                        />
                    </div>
                    <InputError :message="form.errors.name" />
                </div>
            </form>
            <AskForDashboard
                v-if="ai"
                class="border-t border-(--ds-divider) px-5 py-4"
                @asked="open = false"
            />
            <TemplateList
                :templates="templates"
                class="border-t border-(--ds-divider)"
            />
        </DialogContent>
    </Dialog>
</template>
