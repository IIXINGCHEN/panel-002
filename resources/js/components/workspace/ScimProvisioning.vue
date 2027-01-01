<script setup lang="ts">
import TableFrame from '@/components/dash/TableFrame.vue';
import { workspacePath } from '@/lib/workspaceRoute';
import { Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Check } from '@lucide/vue';
import { SolarCopy as Copy } from '@/lib/solarIcons';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import { Input } from '@/components/ui/input';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import AppButton from '@/components/workspace/AppButton.vue';
import DangerButton from '@/components/workspace/DangerButton.vue';
import PickerMenu from '@/components/workspace/PickerMenu.vue';
import type { PickerOption } from '@/components/workspace/PickerMenu.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import { timeAgo } from '@/lib/timeAgo';
import { toast } from '@/lib/toast';

export type ScimToken = {
    id: number;
    name: string;
    prefix: string;
    createdBy: string | null;
    createdAt: string | null;
    lastUsedAt: string | null;
};

export type ScimEvent = {
    id: number;
    text: string;
    tone: string;
    at: string;
};

export type ScimSettings = {
    available: boolean;
    baseUrl: string;
    tokens: ScimToken[];
    defaultRole: string;
    verifiedDomains: string[];
    users: number;
    groups: number;
    events: ScimEvent[];
};

const props = defineProps<{
    workspaceName: string;
    scim: ScimSettings;
    roleOptions: PickerOption<string>[];
}>();

const copied = ref<string | null>(null);
async function copy(text: string, what: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = what;
        setTimeout(() => (copied.value = null), 1500);
    } catch {
        toast.error(trans('Couldn’t copy; select it and copy by hand.'));
    }
}

const role = ref(props.scim.defaultRole);
watch(
    () => props.scim.defaultRole,
    (value) => (role.value = value),
);
const roleError = ref<string | null>(null);
function saveRole(value: string): void {
    roleError.value = null;
    router.put(
        workspacePath('/settings/scim/role'),
        { role: value },
        {
            preserveScroll: true,
            onError: (errors) => {
                roleError.value = errors.role ?? null;
                role.value = props.scim.defaultRole;
            },
        },
    );
}

const tokenOpen = ref(false);
const tokenName = ref('');
const creating = ref(false);
const tokenError = ref<string | null>(null);
const created = ref<string | null>(null);

function newToken(): void {
    tokenName.value = '';
    tokenError.value = null;
    created.value = null;
    tokenOpen.value = true;
}

function csrf(): string {
    return (
        document
            .querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.getAttribute('content') ?? ''
    );
}

async function createToken(): Promise<void> {
    if (!tokenName.value.trim() || creating.value) return;
    creating.value = true;
    tokenError.value = null;
    try {
        const response = await fetch(workspacePath('/settings/scim/tokens'), {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf(),
            },
            body: JSON.stringify({ name: tokenName.value.trim() }),
        });
        const body = (await response.json().catch(() => ({}))) as {
            secret?: string;
            message?: string;
            errors?: Record<string, string[]>;
        };
        if (!response.ok || !body.secret) {
            tokenError.value =
                body.errors?.name?.[0] ??
                body.message ??
                trans('Couldn’t make the token.');
            return;
        }
        created.value = body.secret;
        router.reload({ only: ['scim'] });
    } finally {
        creating.value = false;
    }
}

const revoking = ref<ScimToken | null>(null);
const revokeBusy = ref(false);
function revoke(): void {
    if (!revoking.value) return;
    router.delete(workspacePath(`/settings/scim/tokens/${revoking.value.id}`), {
        preserveScroll: true,
        onStart: () => (revokeBusy.value = true),
        onFinish: () => {
            revokeBusy.value = false;
            revoking.value = null;
        },
    });
}

type Guide = 'okta' | 'entra';
const guide = ref<Guide>('okta');
const guides = computed<{ value: Guide; label: string }[]>(() => [
    { value: 'okta', label: 'Okta' },
    { value: 'entra', label: trans('Microsoft Entra ID') },
]);

const tones: Record<string, string> = {
    good: 'bg-(--ds-green)',
    warn: 'bg-(--ds-amber)',
    bad: 'bg-(--ds-red)',
};

const focusRing =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)';
const labelClass = 'text-[13px]/5 font-medium text-(--ds-text-muted)';
const th = 'px-3 py-2.5 text-left text-[12px]/4 font-medium';
const code =
    'rounded bg-(--ds-hover) px-1 py-px font-ui-mono text-[12px] text-(--ds-text)';
</script>

<template>
    <section
        id="scim"
        class="flex flex-col gap-3"
        aria-labelledby="scim-heading"
    >
        <div class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2">
            <div class="flex min-w-0 grow basis-56 flex-col gap-0.5">
                <h2
                    id="scim-heading"
                    class="text-[15px]/6 font-semibold tracking-[-0.01em]"
                >
                    {{ $t('Provisioning (SCIM)') }}
                </h2>
                <p class="text-[13px]/5 text-(--ds-text-muted)">
                    {{
                        $t(
                            'Let your identity provider add, update and remove people in :name. Works with Okta, Microsoft Entra ID, OneLogin, JumpCloud and others that speak SCIM 2.0.',
                            { name: workspaceName },
                        )
                    }}
                </p>
            </div>
            <GuideButton to="/guides/scim" :label="$t('What’s SCIM?')" />
        </div>

        <div class="flex flex-col gap-3">
            <div class="ds-tile ds-tile-rows flex flex-col">
                <div class="ds-tile-row flex flex-col gap-2 px-5 py-3.5">
                    <span :class="labelClass">{{ $t('SCIM base URL') }}</span>
                    <div class="flex gap-2">
                        <input
                            class="h-9 min-w-0 grow rounded-md border border-(--ds-border) bg-(--ds-field) px-3 font-ui-mono text-[12px]/5"
                            :class="focusRing"
                            :value="scim.baseUrl"
                            readonly
                            :aria-label="$t('SCIM base URL')"
                            @focus="
                                ($event.target as HTMLInputElement).select()
                            "
                        />
                        <AppButton @click="copy(scim.baseUrl, 'url')">
                            <component
                                :is="copied === 'url' ? Check : Copy"
                                class="size-3.5"
                                :stroke-width="1.75"
                            />
                            {{ copied === 'url' ? $t('Copied') : $t('Copy') }}
                        </AppButton>
                    </div>
                    <p
                        v-if="scim.verifiedDomains.length"
                        class="text-[12.5px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'It adds people with an email on :domains. People already in the workspace can be on any domain.',
                                {
                                    domains: scim.verifiedDomains.join(', '),
                                },
                            )
                        }}
                    </p>
                    <p v-else class="text-[12.5px]/5 text-(--ds-amber)">
                        {{
                            $t(
                                'Verify your company’s email domain first. SCIM only adds people on a verified domain.',
                            ) + ' '
                        }}
                        <Link
                            :href="
                                workspacePath(
                                    '/settings/security#verified-domains',
                                )
                            "
                            class="underline underline-offset-2"
                            >{{ $t('Verify a domain') }}</Link
                        >
                    </p>
                </div>

                <div
                    class="ds-tile-row flex flex-wrap items-center justify-between gap-x-6 gap-y-3 px-5 py-3.5"
                >
                    <div class="flex min-w-0 flex-col gap-0.5">
                        <span class="text-[13.5px]/5 font-medium">{{
                            $t('Role for new people')
                        }}</span>
                        <span class="text-[13px]/5 text-(--ds-text-muted)">
                            {{
                                $t(
                                    'What people added by SCIM join as, unless their groups give them a role.',
                                )
                            }}
                        </span>
                    </div>
                    <div class="w-full sm:w-44">
                        <PickerMenu
                            id="scim-role"
                            v-model="role"
                            :options="roleOptions"
                            @update:model-value="saveRole"
                        />
                    </div>
                    <InputError
                        class="w-full"
                        :message="roleError ?? undefined"
                    />
                </div>
            </div>

            <div class="ds-tile flex flex-col">
                <div
                    class="flex flex-wrap items-center justify-between gap-3 px-5 py-3"
                >
                    <div class="flex min-w-0 flex-col">
                        <span class="text-[13.5px]/5 font-medium">{{
                            $t('Tokens')
                        }}</span>
                        <span class="text-[13px]/5 text-(--ds-text-muted)">
                            {{
                                $t(
                                    'Your identity provider sends one with every request. Revoking stops it at once.',
                                )
                            }}
                        </span>
                    </div>
                    <AppButton size="sm" @click="newToken">
                        {{ $t('New token') }}
                    </AppButton>
                </div>
                <TableFrame
                    v-if="scim.tokens.length"
                    class="border-t border-(--ds-divider)"
                >
                    <table class="w-full min-w-[560px] text-[13px]/5">
                        <thead>
                            <tr class="text-(--ds-text-muted)">
                                <th :class="[th, 'pl-5']">
                                    {{ $t('Name') }}
                                </th>
                                <th :class="th">{{ $t('Token') }}</th>
                                <th :class="th">{{ $t('Made') }}</th>
                                <th :class="th">{{ $t('Last used') }}</th>
                                <th :class="[th, 'pr-5']" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="token in scim.tokens"
                                :key="token.id"
                                class="border-t border-(--ds-divider)"
                            >
                                <td class="px-3 py-2.5 pl-5 font-medium">
                                    {{ token.name }}
                                </td>
                                <td
                                    class="px-3 py-2.5 font-ui-mono text-[12px] text-(--ds-text-muted)"
                                >
                                    {{ token.prefix }}…
                                </td>
                                <td class="px-3 py-2.5 text-(--ds-text-muted)">
                                    {{ timeAgo(token.createdAt) }}
                                    <template v-if="token.createdBy">
                                        {{
                                            ' ' +
                                            $t('by :name', {
                                                name: token.createdBy,
                                            })
                                        }}
                                    </template>
                                </td>
                                <td class="px-3 py-2.5 text-(--ds-text-muted)">
                                    {{
                                        token.lastUsedAt
                                            ? timeAgo(token.lastUsedAt)
                                            : $t('Never')
                                    }}
                                </td>
                                <td class="px-3 py-2.5 pr-5 text-right">
                                    <AppButton
                                        size="xs"
                                        @click="revoking = token"
                                    >
                                        {{ $t('Revoke') }}
                                    </AppButton>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </TableFrame>
                <p
                    v-else
                    class="border-t border-(--ds-divider) px-5 py-5 text-center text-[13px]/5 text-(--ds-text-muted)"
                >
                    {{ $t('No tokens yet.') }}
                </p>
            </div>

            <div class="ds-tile flex flex-col">
                <div
                    class="flex flex-wrap items-center justify-between gap-3 px-5 py-3"
                >
                    <span class="text-[13.5px]/5 font-medium">{{
                        $t('Set it up')
                    }}</span>
                    <div
                        class="ds-segments ds-segments--sm"
                        role="group"
                        :aria-label="$t('Identity provider')"
                    >
                        <button
                            v-for="option in guides"
                            :key="option.value"
                            type="button"
                            :aria-pressed="guide === option.value"
                            :class="focusRing"
                            @click="guide = option.value"
                        >
                            {{ option.label }}
                        </button>
                    </div>
                </div>

                <ol
                    v-if="guide === 'okta'"
                    class="flex list-decimal flex-col gap-2 border-t border-(--ds-divider) py-4 pr-5 pl-10 text-[13px]/5 text-(--ds-text-secondary)"
                >
                    <li>
                        {{
                            $t(
                                'In Okta, open the app you use for ServerOS, or make one under Applications. In its General tab, edit App Settings and turn on SCIM provisioning.',
                            )
                        }}
                    </li>
                    <li>
                        {{
                            $t('In the Provisioning tab, paste the base URL as')
                        }}
                        <span :class="code">SCIM connector base URL</span>.
                        {{ $t('Set') }}
                        <span :class="code"
                            >Unique identifier field for users</span
                        >
                        {{ $t('to') }}
                        <span :class="code">userName</span>.
                    </li>
                    <li>
                        {{ $t('Tick') }}
                        <span :class="code">Push New Users</span>,
                        <span :class="code">Push Profile Updates</span>
                        {{ $t('and') }}
                        <span :class="code">Push Groups</span>.
                        {{ $t('For Authentication Mode pick') }}
                        <span :class="code">HTTP Header</span>
                        {{
                            $t(
                                'and paste a token from here. Test the connection, then save.',
                            )
                        }}
                    </li>
                    <li>
                        {{ $t('Under To App, turn on') }}
                        <span :class="code">Create Users</span>,
                        <span :class="code">Update User Attributes</span>
                        {{ $t('and') }}
                        <span :class="code">Deactivate Users</span>.
                    </li>
                    <li>
                        {{
                            $t(
                                'Assign people or groups to the app. Okta’s userName should be their work email. To send groups, add them in Push Groups.',
                            )
                        }}
                    </li>
                </ol>

                <ol
                    v-else
                    class="flex list-decimal flex-col gap-2 border-t border-(--ds-divider) py-4 pr-5 pl-10 text-[13px]/5 text-(--ds-text-secondary)"
                >
                    <li>
                        {{ $t('In Entra ID, go to') }}
                        <span :class="code">Enterprise applications</span>
                        {{ $t('and open your ServerOS app, or make one with') }}
                        <span :class="code">Create your own application</span>
                        ({{ $t('a non-gallery app') }}).
                    </li>
                    <li>
                        {{ $t('Open') }}
                        <span :class="code">Provisioning</span>
                        {{ $t('and set the mode to') }}
                        <span :class="code">Automatic</span>.
                    </li>
                    <li>
                        {{ $t('Paste the base URL as') }}
                        <span :class="code">Tenant URL</span>
                        {{ $t('and a token from here as') }}
                        <span :class="code">Secret Token</span>.
                        {{ $t('Test the connection, then save.') }}
                    </li>
                    <li>
                        {{
                            $t(
                                'The default attribute mappings work. Make sure userName gets the person’s email, usually from userPrincipalName or mail.',
                            )
                        }}
                    </li>
                    <li>
                        {{
                            $t(
                                'Assign users and groups to the app, then start provisioning. Entra ID syncs on its own schedule, about every 40 minutes.',
                            )
                        }}
                    </li>
                </ol>

                <p
                    class="border-t border-(--ds-divider) px-5 py-3 text-[12.5px]/5 text-(--ds-text-muted)"
                >
                    {{
                        $t(
                            'Deactivating or unassigning someone removes them from :name and stops Google sign-in on your domain letting them back in. Their ServerOS account stays, since they may be in other workspaces. The owner is never removed.',
                            { name: workspaceName },
                        )
                    }}
                </p>
            </div>

            <div class="ds-tile flex flex-col">
                <div
                    class="flex flex-wrap items-center justify-between gap-3 px-5 py-3"
                >
                    <div class="flex min-w-0 flex-col">
                        <span class="text-[13.5px]/5 font-medium">{{
                            $t('Recent provisioning')
                        }}</span>
                        <span class="text-[13px]/5 text-(--ds-text-muted)">
                            {{
                                $t(
                                    ':users people and :groups groups managed by SCIM.',
                                    {
                                        users: String(scim.users),
                                        groups: String(scim.groups),
                                    },
                                )
                            }}
                        </span>
                    </div>
                    <AppButton
                        size="sm"
                        variant="quiet"
                        :href="workspacePath('/activity')"
                    >
                        {{ $t('All activity') }}
                    </AppButton>
                </div>
                <ul
                    v-if="scim.events.length"
                    class="ds-tile-rows flex flex-col border-t border-(--ds-divider)"
                >
                    <li
                        v-for="event in scim.events"
                        :key="event.id"
                        class="ds-tile-row flex items-start gap-3 px-5 py-2.5 text-[13px]/5"
                    >
                        <span
                            class="mt-1.75 size-1.5 shrink-0 rounded-full"
                            :class="tones[event.tone] ?? 'bg-(--ds-text-faint)'"
                            aria-hidden="true"
                        />
                        <span class="min-w-0 grow text-(--ds-text-secondary)">
                            {{ event.text }}
                        </span>
                        <span
                            class="shrink-0 text-[12.5px] text-(--ds-text-muted)"
                            >{{ timeAgo(event.at) }}</span
                        >
                    </li>
                </ul>
                <p
                    v-else
                    class="border-t border-(--ds-divider) px-5 py-5 text-center text-[13px]/5 text-(--ds-text-muted)"
                >
                    {{
                        $t(
                            'Nothing yet. What your identity provider does shows here.',
                        )
                    }}
                </p>
            </div>
        </div>
    </section>

    <Dialog v-model:open="tokenOpen">
        <DialogContent
            class="workspace-panel ds-modal gap-0 overflow-hidden p-0 font-ui text-foreground sm:max-w-md"
        >
            <form
                v-if="!created"
                class="flex min-w-0 flex-col"
                @submit.prevent="createToken"
            >
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">
                        {{ $t('New SCIM token') }}
                    </DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'For your identity provider. It can add, change and remove people in :name, so keep it as safe as a password.',
                                { name: workspaceName },
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex flex-col gap-1.5 p-5">
                    <label for="scim-token-name" :class="labelClass">
                        {{ $t('Name') }}
                    </label>
                    <Input
                        id="scim-token-name"
                        v-model="tokenName"
                        maxlength="80"
                        :placeholder="$t('Okta')"
                        autocomplete="off"
                        required
                    />
                    <InputError :message="tokenError ?? undefined" />
                </div>
                <div
                    class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
                >
                    <AppButton
                        size="sm"
                        variant="quiet"
                        @click="tokenOpen = false"
                    >
                        {{ $t('Cancel') }}
                    </AppButton>
                    <SubmitButton
                        :label="$t('Make token')"
                        :busy-label="$t('Making…')"
                        :processing="creating"
                        :disabled="tokenName.trim() === ''"
                    />
                </div>
            </form>

            <div v-else class="flex min-w-0 flex-col">
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">
                        {{ $t('Copy your token now') }}
                    </DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'You won’t see it again. Paste it into your identity provider with the base URL.',
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex flex-col gap-3 p-5">
                    <div class="flex flex-col gap-1.5">
                        <span :class="labelClass">{{ $t('Token') }}</span>
                        <div class="flex gap-2">
                            <input
                                class="h-9 min-w-0 grow rounded-md border border-(--ds-border) bg-(--ds-field) px-3 font-ui-mono text-[12px]/5"
                                :class="focusRing"
                                :value="created"
                                readonly
                                :aria-label="$t('New SCIM token')"
                                @focus="
                                    ($event.target as HTMLInputElement).select()
                                "
                            />
                            <AppButton @click="copy(created, 'token')">
                                <component
                                    :is="copied === 'token' ? Check : Copy"
                                    class="size-3.5"
                                    :stroke-width="1.75"
                                />
                                {{
                                    copied === 'token'
                                        ? $t('Copied')
                                        : $t('Copy')
                                }}
                            </AppButton>
                        </div>
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <span :class="labelClass">{{
                            $t('SCIM base URL')
                        }}</span>
                        <div class="flex gap-2">
                            <input
                                class="h-9 min-w-0 grow rounded-md border border-(--ds-border) bg-(--ds-field) px-3 font-ui-mono text-[12px]/5"
                                :class="focusRing"
                                :value="scim.baseUrl"
                                readonly
                                :aria-label="$t('SCIM base URL')"
                                @focus="
                                    ($event.target as HTMLInputElement).select()
                                "
                            />
                            <AppButton
                                @click="copy(scim.baseUrl, 'dialog-url')"
                            >
                                <component
                                    :is="copied === 'dialog-url' ? Check : Copy"
                                    class="size-3.5"
                                    :stroke-width="1.75"
                                />
                                {{
                                    copied === 'dialog-url'
                                        ? $t('Copied')
                                        : $t('Copy')
                                }}
                            </AppButton>
                        </div>
                    </div>
                </div>
                <div
                    class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
                >
                    <AppButton
                        size="sm"
                        variant="primary"
                        @click="tokenOpen = false"
                    >
                        {{ $t('Done') }}
                    </AppButton>
                </div>
            </div>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="revoking !== null"
        @update:open="(open) => !open && (revoking = null)"
    >
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-1 p-5">
                <DialogTitle class="text-base/6 font-semibold">
                    {{
                        $t('Revoke :name?', {
                            name: String(revoking?.name ?? ''),
                        })
                    }}
                </DialogTitle>
                <DialogDescription class="text-[13px]/5 text-(--ds-text-muted)">
                    {{
                        $t(
                            'Provisioning with it stops at once. Nobody is removed; your identity provider needs a new token to carry on.',
                        )
                    }}
                </DialogDescription>
            </div>
            <div
                class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
            >
                <AppButton size="sm" variant="quiet" @click="revoking = null">{{
                    $t('Cancel')
                }}</AppButton>
                <form @submit.prevent="revoke">
                    <DangerButton
                        :label="$t('Revoke')"
                        :busy-label="$t('Revoking…')"
                        :processing="revokeBusy"
                    />
                </form>
            </div>
        </DialogContent>
    </Dialog>
</template>
