<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { onWorkspace } from '@/lib/workspaceRoute';
import { supportReport } from '@/routes/workspace';

const open = defineModel<boolean>('open', { default: false });

const page = usePage<{ workspace: { slug: string } }>();
const text = ref<string | null>(null);
const failed = ref(false);

const url = () => onWorkspace(supportReport(page.props.workspace.slug)).url;

async function load(): Promise<void> {
    text.value = null;
    failed.value = false;

    try {
        const response = await fetch(url(), {
            headers: { Accept: 'text/plain' },
        });

        if (!response.ok) throw new Error(String(response.status));
        text.value = await response.text();
    } catch {
        failed.value = true;
    }
}

watch(
    open,
    (value) => {
        if (value) void load();
    },
    { immediate: true },
);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal flex max-h-[85dvh] flex-col gap-0 p-0 font-ui text-fg-primary sm:max-w-3xl"
        >
            <div class="flex flex-col gap-1 p-5 pr-12 pb-4">
                <DialogTitle
                    class="text-[15px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                    >{{ $t('Support report') }}</DialogTitle
                >
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                    {{
                        $t(
                            'This is the whole file. Passwords, keys and IP addresses are taken out; check that nothing else private is in it.',
                        )
                    }}
                </DialogDescription>
            </div>

            <div
                class="min-h-48 flex-1 overflow-auto border-y-[0.5px] border-edge-tabs bg-(--dash-bg-page) px-5 py-4"
                tabindex="0"
                role="region"
                :aria-label="$t('Support report')"
                :aria-busy="text === null && !failed"
            >
                <pre
                    v-if="text !== null"
                    class="font-mono text-[12px]/[19px] break-words whitespace-pre-wrap text-fg-secondary"
                    >{{ text }}</pre>
                <p
                    v-else-if="failed"
                    class="text-[13px]/5 text-fg-tertiary"
                    role="alert"
                >
                    {{ $t('Couldn’t make the report. Try again in a minute.') }}
                </p>
                <LoaderCircle
                    v-else
                    class="size-4 animate-spin text-fg-tertiary"
                    :stroke-width="1.5"
                />
            </div>

            <div class="flex flex-wrap justify-end gap-2 p-4">
                <slot name="actions">
                    <DashButton
                        :href="url()"
                        download
                        :label="$t('Download')"
                    />
                </slot>
            </div>
        </DialogContent>
    </Dialog>
</template>
