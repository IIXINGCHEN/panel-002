<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import type { ChartKind, Query } from '@/components/explore/explore';
import { ready, save } from '@/components/explore/explore';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SelectMenu } from '@/components/ui/select';
import AppButton from '@/components/workspace/AppButton.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';

const { query, chart, dashboards, suggested } = defineProps<{
    query: Query;
    chart: ChartKind;
    dashboards: { id: number; name: string }[];
    /** A title made from the query. */
    suggested: string;
}>();
const open = defineModel<boolean>('open', { required: true });

const NEW = 0;
const title = ref('');
const chosen = ref(NEW);
const name = ref('');
const saving = ref(false);
const error = ref<string | undefined>();

watch(
    open,
    (is) => {
        if (!is) return;
        title.value = suggested;
        chosen.value = dashboards.some((one) => one.id === chosen.value)
            ? chosen.value
            : (dashboards[0]?.id ?? NEW);
        name.value = '';
        error.value = undefined;
    },
    { immediate: true },
);

const options = computed(() => [
    ...dashboards.map((one) => ({ value: one.id, label: one.name })),
    { value: NEW, label: trans('A new dashboard') },
]);

async function submit(): Promise<void> {
    const tile = {
        kind: 'chart',
        title: title.value.trim(),
        chart,
        query: ready(query),
        w: chart === 'number' ? 3 : 6,
        h: chart === 'number' ? 2 : 4,
    };
    saving.value = true;
    error.value = undefined;
    if (chosen.value === NEW) {
        router.post(
            workspacePath('/monitors/dashboards'),
            { name: name.value, tiles: [tile] },
            {
                onError: (errors) => (error.value = Object.values(errors)[0]),
                onFinish: () => (saving.value = false),
            },
        );

        return;
    }
    try {
        const added = await save<{ url: string; name: string }>(
            'POST',
            workspacePath(`/monitors/dashboards/${chosen.value}/charts`),
            { tile },
        );
        open.value = false;
        toast.success(trans('Added to :name.', { name: added.name }), {
            action: {
                label: trans('Open'),
                onClick: () => router.visit(added.url),
            },
        });
    } catch (e) {
        error.value = e instanceof Error ? e.message : undefined;
    } finally {
        saving.value = false;
    }
}

const labelClass = 'text-[13px]/5 font-medium text-(--ds-text-muted)';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <form class="flex flex-col" @submit.prevent="submit">
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('Add to a dashboard')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                        >{{
                            $t('Everyone in this workspace can see it there.')
                        }}</DialogDescription
                    >
                </div>
                <div class="flex flex-col gap-4 p-5">
                    <div class="flex flex-col gap-1.5">
                        <label for="tile-title" :class="labelClass">{{
                            $t('Title')
                        }}</label>
                        <Input
                            id="tile-title"
                            v-model="title"
                            maxlength="100"
                            autocomplete="off"
                            required
                        />
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="tile-dashboard" :class="labelClass">{{
                            $t('Dashboard')
                        }}</label>
                        <SelectMenu
                            id="tile-dashboard"
                            v-model="chosen"
                            :options="options"
                            class="ds-raised-button h-8 w-full text-[13px]"
                        />
                    </div>
                    <div v-if="chosen === 0" class="flex flex-col gap-1.5">
                        <label for="dashboard-name" :class="labelClass">{{
                            $t('Its name')
                        }}</label>
                        <Input
                            id="dashboard-name"
                            v-model="name"
                            maxlength="80"
                            autocomplete="off"
                            :placeholder="$t('Checkout')"
                            required
                        />
                    </div>
                    <InputError :message="error" />
                </div>
                <div
                    class="flex justify-end gap-2 border-t border-(--ds-divider) px-5 py-3.5"
                >
                    <AppButton size="sm" @click="open = false">{{
                        $t('Cancel')
                    }}</AppButton>
                    <SubmitButton
                        :label="$t('Add chart')"
                        :processing="saving"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
