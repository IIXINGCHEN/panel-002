<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import type { ImportPlatform, ImportSetup } from '@/components/imports/types';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import SelectMenu from '@/components/ui/select/SelectMenu.vue';
import { onWorkspace } from '@/lib/workspaceRoute';
import importRoutes from '@/routes/workspace/imports';

const props = defineProps<{
    workspaceSlug: string;
    setup: ImportSetup | null;
    machine?: number | null;
    platform?: ImportPlatform | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const platforms: { value: ImportPlatform; label: string }[] = [
    { value: 'dokploy', label: 'Dokploy' },
    { value: 'coolify', label: 'Coolify' },
];

const platform = ref<ImportPlatform>(props.platform ?? 'dokploy');
const platformName = computed(
    () => platforms.find((p) => p.value === platform.value)!.label,
);
const source = ref<'api' | 'file'>('api');
const url = ref('');
const apiKey = ref('');
const file = ref<File | null>(null);
const passphrase = ref('');
const machineId = ref<number | null>(null);
// Once someone picks, even Choose later, the dialog stops picking for them.
const picked = ref(false);
const errors = ref<Record<string, string>>({});
const busy = ref(false);

const machineOptions = computed(() => [
    { value: 0, label: trans('Choose later') },
    ...(props.setup?.machines ?? []).map((m) => ({
        value: m.id,
        label: m.name,
        hint: m.platform
            ? trans('Runs :platform', {
                  platform:
                      platforms.find((p) => p.value === m.platform)?.label ??
                      m.platform,
              })
            : undefined,
    })),
]);

// Opened for a platform (from a machine that runs it), it starts on that one.
watch(
    () => [open.value, props.platform] as const,
    ([isOpen, wanted]) => {
        if (isOpen && wanted) platform.value = wanted;
    },
    { immediate: true },
);

watch(
    () => [open.value, props.setup, platform.value] as const,
    ([isOpen, setup, chosen]) => {
        if (!isOpen || !setup || picked.value) return;
        const running = setup.machines.filter((m) => m.platform === chosen);
        machineId.value =
            props.machine ?? (running.length === 1 ? running[0].id : null);
    },
    { immediate: true },
);

// Coolify is only read through its API.
watch(platform, (chosen) => {
    if (chosen === 'coolify') source.value = 'api';
    errors.value = {};
});

const ready = computed(() =>
    source.value === 'api'
        ? url.value.trim() !== '' && apiKey.value.trim() !== ''
        : file.value !== null && passphrase.value.length > 0,
);

// The file input is rebuilt when its tab comes back, empty: so is the file.
watch(source, () => (file.value = null));

function pick(event: Event): void {
    file.value = (event.target as HTMLInputElement).files?.[0] ?? null;
}

function importUrl(id: number): string {
    return onWorkspace(
        importRoutes.show({ workspace: props.workspaceSlug, import: id }),
    ).url;
}

function submit(): void {
    if (!ready.value || busy.value) return;
    const data: Record<string, string | number | File | null> = {
        platform: platform.value,
        source: source.value,
        machine: machineId.value || null,
    };
    if (source.value === 'api') {
        data.url = url.value.trim();
        data.api_key = apiKey.value.trim();
    } else {
        data.file = file.value;
        data.passphrase = passphrase.value;
    }
    router.post(
        onWorkspace(importRoutes.store(props.workspaceSlug)).url,
        data,
        {
            forceFormData: source.value === 'file',
            onStart: () => {
                busy.value = true;
                errors.value = {};
            },
            onError: (bag) => (errors.value = bag),
            onSuccess: () => {
                open.value = false;
                apiKey.value = '';
                passphrase.value = '';
            },
            onFinish: () => (busy.value = false),
        },
    );
}

const statusLabel: Record<string, string> = {
    reading: 'Reading',
    ready: 'Ready to review',
    failed: 'Couldn’t read it',
};
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-lg"
        >
            <form class="flex flex-col gap-4 p-5" @submit.prevent="submit">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('Import from another platform')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'ServerOS reads your :platform projects and shows what each one becomes here. Nothing moves and nothing on your machines changes yet.',
                                { platform: platformName },
                            )
                        }}
                    </DialogDescription>
                    <GuideButton
                        class="mt-1.5 self-start"
                        :to="
                            platformName === 'Coolify'
                                ? '/guides/moving-from-coolify#what-moves'
                                : '/guides/moving-from-dokploy#what-moves'
                        "
                        :label="$t('What moves over?')"
                    />
                </div>

                <div
                    v-if="setup?.imports.length"
                    class="flex flex-col gap-1.5"
                    data-test="recent-imports"
                >
                    <span
                        class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                        >{{ $t('Recent imports') }}</span
                    >
                    <ul class="flex flex-col gap-1">
                        <li v-for="item in setup.imports" :key="item.id">
                            <Link
                                :href="importUrl(item.id)"
                                class="flex items-center justify-between gap-3 rounded-md px-2 py-1.5 text-[13px]/5 hover:bg-(--ds-hover)"
                            >
                                <span class="truncate">{{ item.label }}</span>
                                <span class="shrink-0 text-(--ds-text-muted)">{{
                                    $t(statusLabel[item.status])
                                }}</span>
                            </Link>
                        </li>
                    </ul>
                </div>

                <div class="flex flex-col gap-1.5">
                    <span class="text-[13px]/5 font-medium">{{
                        $t('Import from')
                    }}</span>
                    <div
                        class="ds-segments"
                        :aria-label="$t('Import from')"
                        data-test="import-platform"
                    >
                        <button
                            v-for="option in platforms"
                            :key="option.value"
                            type="button"
                            :aria-pressed="platform === option.value"
                            @click="platform = option.value"
                        >
                            {{ option.label }}
                        </button>
                    </div>
                </div>

                <div
                    v-if="platform === 'dokploy'"
                    class="ds-segments"
                    :aria-label="$t('Read Dokploy from')"
                >
                    <button
                        v-for="option in [
                            { value: 'api', label: $t('Dokploy address') },
                            { value: 'file', label: $t('Export file') },
                        ] as const"
                        :key="option.value"
                        type="button"
                        :aria-pressed="source === option.value"
                        @click="source = option.value"
                    >
                        {{ option.label }}
                    </button>
                </div>

                <template v-if="source === 'api'">
                    <label class="flex flex-col gap-1.5">
                        <span class="text-[13px]/5 font-medium">{{
                            $t(':platform address', { platform: platformName })
                        }}</span>
                        <Input
                            id="import-url"
                            v-model="url"
                            maxlength="500"
                            autocomplete="off"
                            :placeholder="
                                platform === 'coolify'
                                    ? 'https://coolify.example.com'
                                    : 'https://dokploy.example.com'
                            "
                        />
                        <span
                            v-if="errors.url"
                            class="text-[12px]/4 text-(--ds-red)"
                            >{{ errors.url }}</span
                        >
                    </label>
                    <label class="flex flex-col gap-1.5">
                        <span class="text-[13px]/5 font-medium">{{
                            platform === 'coolify'
                                ? $t('API token')
                                : $t('API key')
                        }}</span>
                        <Input
                            id="import-key"
                            v-model="apiKey"
                            type="password"
                            maxlength="500"
                            autocomplete="off"
                        />
                        <span
                            v-if="platform === 'coolify'"
                            class="text-[12px]/4 text-(--ds-text-muted)"
                            >{{
                                $t(
                                    'In Coolify, turn on the API under Settings, Advanced, then make a token under Keys & Tokens, API tokens, with read and read:sensitive. ServerOS only reads with it.',
                                )
                            }}</span
                        >
                        <span
                            v-else
                            class="text-[12px]/4 text-(--ds-text-muted)"
                            >{{
                                $t(
                                    'In Dokploy, go to Settings, Profile, API keys and make one as an owner or admin. ServerOS only reads with it.',
                                )
                            }}</span
                        >
                        <span
                            v-if="errors.api_key"
                            class="text-[12px]/4 text-(--ds-red)"
                            >{{ errors.api_key }}</span
                        >
                    </label>
                </template>

                <template v-else>
                    <label class="flex flex-col gap-1.5">
                        <span class="text-[13px]/5 font-medium">{{
                            $t('Export file')
                        }}</span>
                        <input
                            id="dokploy-file"
                            type="file"
                            accept=".dokploy,application/json"
                            class="text-[13px]/5 file:mr-3 file:rounded-md file:border-0 file:bg-(--ds-hover) file:px-3 file:py-1.5 file:text-[13px] file:font-medium"
                            @change="pick"
                        />
                        <span class="text-[12px]/4 text-(--ds-text-muted)">{{
                            $t(
                                'In Dokploy, open the project and choose Export. It holds one project, without its data or backups.',
                            )
                        }}</span>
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
                            id="dokploy-passphrase"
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

                <div class="flex flex-col gap-1.5">
                    <span class="text-[13px]/5 font-medium">{{
                        $t('Move it to')
                    }}</span>
                    <SelectMenu
                        :model-value="machineId ?? 0"
                        class="ds-raised-button h-9 w-full text-[13px]"
                        :options="machineOptions"
                        :aria-label="$t('Move it to')"
                        @update:model-value="
                            (value: number) => {
                                machineId = value || null;
                                picked = true;
                            }
                        "
                    />
                    <span
                        v-if="errors.machine"
                        class="text-[12px]/4 text-(--ds-red)"
                        >{{ errors.machine }}</span
                    >
                </div>

                <span
                    v-if="errors.source || errors.platform"
                    class="text-[12px]/4 text-(--ds-red)"
                    >{{ errors.source || errors.platform }}</span
                >

                <div class="flex justify-end gap-2">
                    <DashButton :label="$t('Cancel')" @click="open = false" />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="
                            busy
                                ? $t('Starting…')
                                : $t('Read :platform', {
                                      platform: platformName,
                                  })
                        "
                        :disabled="busy || !ready"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
