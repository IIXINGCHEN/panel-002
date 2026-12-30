<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { StorageShortcut } from '@/components/integrations/storage';
import { workspacePath } from '@/lib/workspaceRoute';

/** Where backups can go, until the workspace has somewhere. */
const { storage, canManage } = defineProps<{
    storage: StorageShortcut[];
    canManage: boolean;
}>();

const emit = defineEmits<{ add: [kind: 's3' | 'machine'] }>();

const storageStarters = computed(() =>
    storage.map((shortcut) => ({
        key: shortcut.key,
        logo: shortcut.logo,
        title: trans(':provider, set up for you', { provider: shortcut.name }),
        description: shortcut.accounts.length
            ? trans(
                  'ServerOS makes a private bucket and a key for it in :account',
                  { account: shortcut.accounts[0].label },
              )
            : trans(
                  'Connect an account and ServerOS makes the bucket and its key',
              ),
        href: shortcut.accounts[0]?.href ?? shortcut.connect,
    })),
);

const starterKinds = computed(() => [
    {
        kind: 's3' as const,
        icon: 'database-fill' as const,
        title: trans('S3 bucket'),
        description: trans(
            'Cloudflare R2, Backblaze B2, AWS, Hetzner or any S3-compatible storage',
        ),
        logos: ['cloudflare', 'backblaze', 'hetzner', 'digitalocean', 'minio'],
    },
    {
        kind: 'machine' as const,
        icon: 'machines-fill' as const,
        title: trans('Another machine'),
        description: trans('A machine you’ve connected, over SFTP'),
        logos: [],
    },
]);

const options = computed(() => [
    ...starterKinds.value.map(({ kind, ...option }) => ({
        ...option,
        key: kind as string,
        logo: null,
        open: () => emit('add', kind),
    })),
    ...storageStarters.value.map(({ href, ...option }) => ({
        ...option,
        icon: null,
        logos: [] as string[],
        open: () => router.visit(workspacePath(href)),
    })),
]);
</script>

<template>
    <DashTray
        icon="database-fill"
        :title="$t('Where should backups go?')"
        panel-class="justify-center"
    >
        <button
            v-for="option in options"
            :key="option.key"
            type="button"
            class="group flex min-h-[46px] w-full flex-1 items-center gap-3 border-b-[0.5px] border-edge-row px-[18px] py-1.5 text-left transition-colors last:border-b-0 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring) enabled:cursor-pointer enabled:hover:bg-surface-hover disabled:opacity-60"
            :disabled="!canManage"
            @click="option.open"
        >
            <span class="flex w-4 shrink-0 justify-center">
                <BrandLogo v-if="option.logo" :name="option.logo" :size="16" />
                <FilledIcon
                    v-else-if="option.icon"
                    :name="option.icon"
                    class="text-fg-muted"
                />
            </span>
            <span class="flex min-w-0 grow flex-col">
                <span
                    class="truncate text-[13px]/[18px] font-medium tracking-[-0.01em] text-fg-primary"
                    >{{ option.title }}</span
                >
                <span class="truncate text-[12px]/4 text-fg-tertiary">{{
                    option.description
                }}</span>
            </span>
            <span
                v-if="option.logos.length"
                class="hidden shrink-0 items-center gap-2.5 sm:flex"
                aria-hidden="true"
            >
                <BrandLogo
                    v-for="logo in option.logos"
                    :key="logo"
                    :name="logo"
                    :size="14"
                />
            </span>
            <ArrowRight
                v-if="canManage"
                class="size-3.5 shrink-0 text-fg-faint transition-colors group-hover:text-fg-secondary"
                :stroke-width="2"
                aria-hidden="true"
            />
        </button>
        <p
            v-if="!canManage"
            class="px-[18px] py-2.5 text-[12px]/4 text-fg-tertiary"
        >
            {{ $t('Ask someone who manages machines to add one.') }}
        </p>
    </DashTray>
</template>
