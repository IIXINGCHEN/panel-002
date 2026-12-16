<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import type { ImportSummary } from '@/components/imports/types';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { onWorkspace } from '@/lib/workspaceRoute';
import importRoutes from '@/routes/workspace/imports';

const props = defineProps<{
    workspaceSlug: string;
    summary: ImportSummary;
}>();

const open = defineModel<boolean>('open', { required: true });

const apiKey = ref('');
const file = ref<File | null>(null);
const passphrase = ref('');
const errors = ref<Record<string, string>>({});
const busy = ref(false);

const api = computed(() => props.summary.source === 'api');
const coolify = computed(() => props.summary.platform === 'coolify');
const ready = computed(() =>
    api.value
        ? apiKey.value.trim() !== ''
        : file.value !== null && passphrase.value.length > 0,
);

// Nothing typed for one read is kept for the next.
watch(open, (isOpen) => {
    if (isOpen) return;
    apiKey.value = '';
    passphrase.value = '';
    file.value = null;
    errors.value = {};
});

function pick(event: Event): void {
    file.value = (event.target as HTMLInputElement).files?.[0] ?? null;
}

function submit(): void {
    if (!ready.value || busy.value) return;
    const data: Record<string, string | File | null> = api.value
        ? { api_key: apiKey.value.trim() }
        : { file: file.value, passphrase: passphrase.value };
    router.post(
        onWorkspace(
            importRoutes.read({
                workspace: props.workspaceSlug,
                import: props.summary.id,
            }),
        ).url,
        data,
        {
            forceFormData: !api.value,
            preserveScroll: true,
            onStart: () => {
                busy.value = true;
                errors.value = {};
            },
            onError: (bag) => (errors.value = bag),
            onSuccess: () => (open.value = false),
            onFinish: () => (busy.value = false),
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-lg"
        >
            <form class="flex flex-col gap-4 p-5" @submit.prevent="submit">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('Read it again?')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            api
                                ? $t(
                                      'ServerOS reads :address again, so what you changed in :platform shows here. It doesn’t keep the key, so it needs one again.',
                                      {
                                          address: summary.label,
                                          platform: coolify
                                              ? 'Coolify'
                                              : 'Dokploy',
                                      },
                                  )
                                : $t(
                                      'ServerOS reads a new export of the project, so what you changed in Dokploy shows here.',
                                  )
                        }}
                    </DialogDescription>
                </div>

                <label v-if="api" class="flex flex-col gap-1.5">
                    <span class="text-[13px]/5 font-medium">{{
                        coolify ? $t('API token') : $t('API key')
                    }}</span>
                    <Input
                        id="import-read-key"
                        v-model="apiKey"
                        type="password"
                        maxlength="500"
                        autocomplete="off"
                    />
                    <span
                        v-if="coolify"
                        class="text-[12px]/4 text-(--ds-text-muted)"
                        >{{
                            $t(
                                'In Coolify, turn on the API under Settings, Advanced, then make a token under Keys & Tokens, API tokens, with read and read:sensitive. ServerOS only reads with it.',
                            )
                        }}</span
                    >
                    <span v-else class="text-[12px]/4 text-(--ds-text-muted)">{{
                        $t(
                            'In Dokploy, go to Settings, Profile, API keys and make one as an owner or admin. ServerOS only reads with it.',
                        )
                    }}</span>
                    <span
                        v-if="errors.api_key"
                        class="text-[12px]/4 text-(--ds-red)"
                        >{{ errors.api_key }}</span
                    >
                </label>

                <template v-else>
                    <label class="flex flex-col gap-1.5">
                        <span class="text-[13px]/5 font-medium">{{
                            $t('Export file')
                        }}</span>
                        <input
                            id="dokploy-read-file"
                            type="file"
                            accept=".dokploy,application/json"
                            class="text-[13px]/5 file:mr-3 file:rounded-md file:border-0 file:bg-(--ds-hover) file:px-3 file:py-1.5 file:text-[13px] file:font-medium"
                            @change="pick"
                        />
                        <span
                            v-if="errors.file"
                            class="text-[12px]/4 text-(--ds-red)"
                            >{{ errors.file }}</span
                        >
                    </label>
                    <label class="flex flex-col gap-1.5">
                        <span class="text-[13px]/5 font-medium">{{
                            $t('Passphrase')
                        }}</span>
                        <Input
                            id="dokploy-read-passphrase"
                            v-model="passphrase"
                            type="password"
                            maxlength="500"
                            autocomplete="off"
                        />
                        <span
                            v-if="errors.passphrase"
                            class="text-[12px]/4 text-(--ds-red)"
                            >{{ errors.passphrase }}</span
                        >
                    </label>
                </template>

                <span
                    v-if="errors.import"
                    class="text-[12px]/4 text-(--ds-red)"
                    >{{ errors.import }}</span
                >

                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        :disabled="busy"
                        @click="open = false"
                    />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="busy ? $t('Starting…') : $t('Read again')"
                        :disabled="busy || !ready"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
