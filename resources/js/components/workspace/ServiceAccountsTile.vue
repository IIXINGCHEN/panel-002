<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Bot, Check, Copy } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import type { FilterPill } from '@/components/dash/FilterPills.vue';
import FieldSelect from '@/components/machines/settings/FieldSelect.vue';
import type { FieldOption } from '@/components/machines/settings/FieldSelect.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import AppButton from '@/components/workspace/AppButton.vue';
import Tile from '@/components/workspace/Tile.vue';
import { timeAgo } from '@/lib/timeAgo';
import { onWorkspace } from '@/lib/workspaceRoute';
import serviceRoutes from '@/routes/workspace/service-accounts';
import keyRoutes from '@/routes/workspace/service-accounts/keys';

export type ServiceAccount = {
    id: number;
    name: string;
    role: string;
    keys: number;
    lastUsed: string | null;
    createdAt: string | null;
    canManage: boolean;
};

const props = defineProps<{
    workspaceSlug: string;
    accounts: ServiceAccount[];
    roles: { value: string; label: string }[];
    canManage: boolean;
}>();

const roleOptions = computed<FieldOption<string>[]>(() =>
    props.roles
        .filter((r) => ['admin', 'member', 'viewer'].includes(r.value))
        .map((r) => ({ value: r.value, label: r.label })),
);
const roleLabel = (value: string): string =>
    props.roles.find((r) => r.value === value)?.label ?? value;

// Adding one.
const adding = ref(false);
const form = useForm({ name: '', role: 'member' });
function add(): void {
    form.post(onWorkspace(serviceRoutes.store(props.workspaceSlug)).url, {
        preserveScroll: true,
        onSuccess: () => {
            adding.value = false;
            form.reset();
        },
    });
}

// A key for one, shown once.
const keyFor = ref<ServiceAccount | null>(null);
const keyForm = reactive({ name: 'CI', access: 'read' as 'read' | 'write' });
const keyError = ref<string | null>(null);
const keyBusy = ref(false);
const secret = ref<string | null>(null);
const copied = ref(false);
const accessOptions = computed<FilterPill<'read' | 'write'>[]>(() => [
    { value: 'read', label: trans('Read only') },
    { value: 'write', label: trans('Read and change') },
]);

function newKey(account: ServiceAccount): void {
    keyFor.value = account;
    keyForm.name = 'CI';
    keyForm.access = 'read';
    keyError.value = null;
    secret.value = null;
    copied.value = false;
}

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

async function makeKey(): Promise<void> {
    const account = keyFor.value;
    if (!account) return;
    keyBusy.value = true;
    keyError.value = null;
    try {
        const response = await fetch(
            onWorkspace(
                keyRoutes.store({
                    workspace: props.workspaceSlug,
                    account: account.id,
                }),
            ).url,
            {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify(keyForm),
            },
        );
        const data = await response.json();
        if (!response.ok) {
            const errors = (data.errors ?? {}) as Record<string, string[]>;
            keyError.value =
                Object.values(errors)[0]?.[0] ??
                trans('Couldn’t make the key. Try again.');

            return;
        }
        secret.value = data.secret;
    } catch {
        keyError.value = trans('Couldn’t make the key. Try again.');
    } finally {
        keyBusy.value = false;
    }
}

async function copySecret(): Promise<void> {
    if (!secret.value) return;
    await navigator.clipboard.writeText(secret.value);
    copied.value = true;
}

function closeKey(open: boolean): void {
    if (open) return;
    const made = secret.value !== null;
    keyFor.value = null;
    secret.value = null;
    if (made) router.reload({ only: ['serviceAccounts'] });
}

// Removing one.
const removing = ref<ServiceAccount | null>(null);
const removeBusy = ref(false);
function remove(): void {
    const account = removing.value;
    if (!account) return;
    removeBusy.value = true;
    router.delete(
        onWorkspace(
            serviceRoutes.destroy({
                workspace: props.workspaceSlug,
                account: account.id,
            }),
        ).url,
        {
            preserveScroll: true,
            onSuccess: () => (removing.value = null),
            onFinish: () => (removeBusy.value = false),
        },
    );
}

function line(account: ServiceAccount): string {
    return [
        roleLabel(account.role),
        account.keys === 1
            ? trans('1 key')
            : trans(':count keys', { count: String(account.keys) }),
        account.lastUsed
            ? trans('last used :when', { when: timeAgo(account.lastUsed) })
            : trans('never used'),
    ].join(' · ');
}
</script>

<template>
    <Tile
        id="service-accounts"
        :title="$t('Service accounts')"
        guide="/guides/api#make-a-key"
        :guide-label="$t('What are these for?')"
        :description="
            $t(
                'Members that aren’t people, for CI, scripts and other tools. They act only through their API keys, never sign in and need no email, and show by name in Activity.',
            )
        "
        :icon="Bot"
        :padded="false"
    >
        <template v-if="canManage" #actions>
            <AppButton size="sm" @click="adding = true">
                {{ $t('New service account') }}
            </AppButton>
        </template>

        <ul v-if="accounts.length" class="flex flex-col">
            <li
                v-for="account in accounts"
                :key="account.id"
                class="flex items-center gap-3 px-4 py-3 not-last:border-b-[0.5px] not-last:border-(--ds-divider)"
            >
                <span
                    class="flex size-8 shrink-0 items-center justify-center rounded-full bg-(--ds-hover) text-(--ds-text-muted)"
                    aria-hidden="true"
                >
                    <Bot class="size-4" :stroke-width="1.75" />
                </span>
                <div class="flex min-w-0 flex-1 flex-col">
                    <span class="truncate text-[13px]/5 font-medium">{{
                        account.name
                    }}</span>
                    <span
                        class="truncate text-[12.5px]/[18px] text-(--ds-text-muted)"
                        >{{ line(account) }}</span
                    >
                </div>
                <template v-if="canManage && account.canManage">
                    <AppButton size="sm" @click="newKey(account)">
                        {{ $t('New key') }}
                    </AppButton>
                    <AppButton
                        size="sm"
                        variant="quiet"
                        @click="removing = account"
                    >
                        {{ $t('Remove') }}
                    </AppButton>
                </template>
            </li>
        </ul>
        <p v-else class="px-4 py-6 text-[13px]/5 text-(--ds-text-muted)">
            {{
                $t(
                    'No service accounts yet. Make one for a CI pipeline or a script, so its changes aren’t made in a person’s name.',
                )
            }}
        </p>
    </Tile>

    <Dialog v-model:open="adding">
        <DialogContent
            class="ds-modal workspace-panel gap-0 p-0 font-ui text-fg-primary sm:max-w-[440px]"
        >
            <div class="flex flex-col gap-1.5 px-6 pt-6 pb-4">
                <DialogTitle
                    class="text-[16px]/6 font-medium tracking-[-0.01em]"
                    >{{ $t('New service account') }}</DialogTitle
                >
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">{{
                    $t(
                        'Give it a name people will recognize in Activity, and only the role it needs.',
                    )
                }}</DialogDescription>
            </div>
            <form
                class="flex flex-col gap-4 border-t-[0.5px] border-edge-row px-6 py-5"
                @submit.prevent="add"
            >
                <label class="flex flex-col gap-1.5">
                    <span
                        class="text-[12.5px]/4 font-medium text-fg-secondary"
                        >{{ $t('Name') }}</span
                    >
                    <input
                        v-model="form.name"
                        type="text"
                        maxlength="60"
                        required
                        class="dash-field w-full text-[13px] text-fg-primary outline-none placeholder:text-fg-faint"
                        :placeholder="
                            $t('Like GitHub Actions or Backup script')
                        "
                    />
                    <span
                        v-if="form.errors.name"
                        class="text-[12px]/4 text-status-down"
                        >{{ form.errors.name }}</span
                    >
                </label>
                <div class="flex flex-col gap-1.5">
                    <span
                        class="text-[12.5px]/4 font-medium text-fg-secondary"
                        >{{ $t('Role') }}</span
                    >
                    <FieldSelect
                        v-model="form.role"
                        :options="roleOptions"
                        :label="$t('Role')"
                        :width="392"
                        align="start"
                    />
                    <span
                        v-if="form.errors.role"
                        class="text-[12px]/4 text-status-down"
                        >{{ form.errors.role }}</span
                    >
                </div>
                <div class="flex justify-end gap-2 pt-1">
                    <DashButton
                        :label="$t('Cancel')"
                        :disabled="form.processing"
                        @click="adding = false"
                    />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="$t('Add service account')"
                        :loading="form.processing"
                        :disabled="form.processing"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog :open="keyFor !== null" @update:open="closeKey">
        <DialogContent
            class="ds-modal workspace-panel gap-0 p-0 font-ui text-fg-primary sm:max-w-[460px]"
        >
            <div class="flex flex-col gap-1.5 px-6 pt-6 pb-4">
                <DialogTitle
                    class="text-[16px]/6 font-medium tracking-[-0.01em]"
                    >{{
                        $t('A key for :name', { name: keyFor?.name ?? '' })
                    }}</DialogTitle
                >
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">{{
                    secret
                        ? $t(
                              'Copy it now and put it in your tool’s secrets. It isn’t shown again.',
                          )
                        : $t(
                              'Send it as a Bearer token to the API. It acts as this service account, with its role.',
                          )
                }}</DialogDescription>
            </div>

            <div
                v-if="secret"
                class="flex flex-col gap-4 border-t-[0.5px] border-edge-row px-6 py-5"
            >
                <div class="dash-field h-auto! w-full gap-2 py-2">
                    <code
                        class="min-w-0 flex-1 font-ui-mono text-[12.5px]/5 break-all text-fg-primary"
                        >{{ secret }}</code
                    >
                    <button
                        type="button"
                        class="flex size-7 shrink-0 cursor-pointer items-center justify-center rounded-md text-fg-muted hover:bg-surface-hover hover:text-fg-primary"
                        :aria-label="$t('Copy')"
                        @click="copySecret"
                    >
                        <component
                            :is="copied ? Check : Copy"
                            class="size-3.5"
                        />
                    </button>
                </div>
                <div class="flex justify-end">
                    <DashButton
                        variant="primary"
                        :label="$t('Done')"
                        @click="closeKey(false)"
                    />
                </div>
            </div>

            <form
                v-else
                class="flex flex-col gap-4 border-t-[0.5px] border-edge-row px-6 py-5"
                @submit.prevent="makeKey"
            >
                <label class="flex flex-col gap-1.5">
                    <span
                        class="text-[12.5px]/4 font-medium text-fg-secondary"
                        >{{ $t('Key name') }}</span
                    >
                    <input
                        v-model="keyForm.name"
                        type="text"
                        maxlength="80"
                        required
                        class="dash-field w-full text-[13px] text-fg-primary outline-none"
                    />
                </label>
                <div class="flex flex-col gap-1.5">
                    <span
                        class="text-[12.5px]/4 font-medium text-fg-secondary"
                        >{{ $t('What it can do') }}</span
                    >
                    <FilterPills
                        v-model="keyForm.access"
                        :options="accessOptions"
                        :label="$t('What it can do')"
                        class="self-start"
                    />
                    <span class="text-[12px]/4 text-fg-muted">{{
                        $t(
                            'Running commands on machines needs a person who signs in with two-factor, so service account keys can’t.',
                        )
                    }}</span>
                </div>
                <span v-if="keyError" class="text-[12px]/4 text-status-down">{{
                    keyError
                }}</span>
                <div class="flex justify-end gap-2 pt-1">
                    <DashButton
                        :label="$t('Cancel')"
                        :disabled="keyBusy"
                        @click="closeKey(false)"
                    />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="$t('Make key')"
                        :loading="keyBusy"
                        :disabled="keyBusy"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="removing !== null"
        @update:open="(open) => !open && (removing = null)"
    >
        <DialogContent
            class="ds-modal workspace-panel gap-0 p-0 font-ui text-fg-primary sm:max-w-[420px]"
        >
            <div class="flex flex-col gap-1.5 px-6 pt-6 pb-5">
                <DialogTitle
                    class="text-[16px]/6 font-medium tracking-[-0.01em]"
                    >{{
                        $t('Remove :name?', { name: removing?.name ?? '' })
                    }}</DialogTitle
                >
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">{{
                    $t(
                        'Its keys stop working straight away. What it did stays in Activity.',
                    )
                }}</DialogDescription>
            </div>
            <div
                class="flex justify-end gap-2 border-t-[0.5px] border-edge-row px-6 py-4"
            >
                <DashButton
                    :label="$t('Cancel')"
                    :disabled="removeBusy"
                    @click="removing = null"
                />
                <DashButton
                    variant="danger"
                    :label="$t('Remove')"
                    :loading="removeBusy"
                    :disabled="removeBusy"
                    @click="remove"
                />
            </div>
        </DialogContent>
    </Dialog>
</template>
