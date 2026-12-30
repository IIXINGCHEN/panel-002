<script setup lang="ts">
import BoxSection from '@/components/dash/BoxSection.vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { onWorkspace } from '@/lib/workspaceRoute';
import openBaoPathRoutes from '@/routes/workspace/integrations/openbao-paths';
import type { Workspace } from '@/types';

const { paths, stale, mount, kv, integrationId } = defineProps<{
    paths: string[];
    // Saved before the mount was changed: they allow nothing.
    stale: string[];
    mount: string;
    kv: number;
    integrationId: number;
}>();
const page = usePage<{ workspace: Workspace }>();
const url = computed(
    () =>
        onWorkspace(
            openBaoPathRoutes.update({
                workspace: page.props.workspace.slug,
                integration: integrationId,
            }),
        ).url,
);

const editing = ref(false);
const text = ref('');
const form = useForm<{ paths: string[] }>({ paths: [] });
const lines = computed(() =>
    text.value.split('\n').filter((line) => line.trim() !== ''),
);
// Emptying a list that had paths opens every path again: say so before it's saved.
const clearing = computed(() => paths.length > 0 && lines.value.length === 0);

watch(editing, (open) => {
    if (!open) return;
    form.clearErrors();
    text.value = paths.join('\n');
});

function save(): void {
    form.transform(() => ({
        paths: lines.value,
    })).put(url.value, {
        preserveScroll: true,
        onSuccess: () => (editing.value = false),
    });
}

const error = computed(
    () =>
        form.errors.paths ??
        Object.entries(form.errors).find(([key]) =>
            key.startsWith('paths.'),
        )?.[1],
);
</script>

<template>
    <BoxSection
        icon="key-fill"
        :title="$t('Allowed paths')"
        panel-class="gap-2.5 px-[13px] py-3"
        classic-class="flex flex-col gap-2 border-t-[0.5px] border-edge-tabs pt-[18px]"
        classic-head="flex items-center gap-2"
        classic-title="text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
    >
        <template #actions>
            <DashButton size="sm" :label="$t('Edit')" @click="editing = true" />
        </template>
        <p v-if="paths.length === 0" class="text-[12px]/4 text-fg-muted">
            {{
                $t(
                    'Any path its sign-in can read. Anyone who can deploy can point a setting at any of those secrets.',
                )
            }}
        </p>
        <ul v-else class="flex flex-col gap-1">
            <li
                v-for="path in paths"
                :key="path"
                class="flex min-w-0 items-baseline gap-2 text-[12px]/4"
            >
                <span
                    class="truncate font-ui-mono"
                    :class="
                        stale.includes(path)
                            ? 'text-fg-muted line-through'
                            : 'text-fg-secondary'
                    "
                    >{{ path }}</span
                >
                <span
                    v-if="stale.includes(path)"
                    class="shrink-0 text-status-pending"
                    >{{ $t('Not in :mount, allows nothing', { mount }) }}</span
                >
            </li>
        </ul>
    </BoxSection>

    <Dialog v-model:open="editing">
        <DialogContent
            class="workspace-panel ds-modal gap-0 !rounded-[12px] p-0 font-ui text-fg-primary sm:max-w-[420px]"
        >
            <form class="flex flex-col" @submit.prevent="save">
                <div class="flex flex-col gap-0.5 px-5 pt-[18px] pb-4">
                    <DialogTitle
                        class="text-[16px]/6 font-medium tracking-[-0.01em]"
                        >{{ $t('Allowed paths') }}</DialogTitle
                    >
                    <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                        {{
                            $t(
                                'App settings can only point at secrets under these paths, one per line. Leave it empty to allow any path the sign-in can read.',
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex flex-col gap-1.5 px-5 pb-[18px]">
                    <textarea
                        v-model="text"
                        rows="4"
                        spellcheck="false"
                        autofocus
                        :aria-label="$t('Allowed paths')"
                        :aria-invalid="!!error"
                        :placeholder="`${mount}/apps`"
                        class="min-h-[88px] w-full rounded-[7px] border-[0.5px] border-edge-field bg-surface-field px-2.5 py-1.5 font-ui-mono text-[12px]/[18px] text-fg-primary shadow-field outline-none placeholder:text-fg-faint focus:border-[rgba(51,97,255,0.7)]"
                    />
                    <p v-if="kv === 2" class="text-[12px]/4 text-fg-muted">
                        {{
                            $t(
                                'On this mount :mount/data is the secret named data, not the whole mount. Write :mount for the whole mount.',
                                { mount },
                            )
                        }}
                    </p>
                    <p
                        v-if="stale.length"
                        class="text-[12px]/4 text-status-pending"
                    >
                        {{
                            $t(
                                'Paths not in :mount are from before its mount changed and allow nothing. You can save with them or take them out.',
                                { mount },
                            )
                        }}
                    </p>
                    <p
                        v-if="clearing"
                        class="text-[12px]/4 text-status-pending"
                    >
                        {{
                            $t(
                                'With no paths, settings can point at any secret the sign-in can read.',
                            )
                        }}
                    </p>
                    <span
                        v-if="error"
                        class="text-[12px]/4 text-status-down"
                        role="alert"
                        >{{ error }}</span
                    >
                </div>
                <div
                    class="flex justify-end gap-2 border-t-[0.5px] border-edge bg-surface-card-footer py-3 pr-4 pl-5"
                >
                    <DashButton
                        :label="$t('Cancel')"
                        @click="editing = false"
                    />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="$t('Save')"
                        :loading="form.processing"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
