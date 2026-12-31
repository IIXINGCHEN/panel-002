<script setup lang="ts">
import { workspacePath } from '@/lib/workspaceRoute';
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Check, Plus, X } from '@lucide/vue';
import { SolarCopy as Copy, SolarKeyRound as KeyRound } from '@/lib/solarIcons';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import { Input } from '@/components/ui/input';
import AppButton from '@/components/workspace/AppButton.vue';
import PickerMenu from '@/components/workspace/PickerMenu.vue';
import type { PickerOption } from '@/components/workspace/PickerMenu.vue';
import SsoConnectionDialog from './SsoConnectionDialog.vue';
import ToggleSwitch from '@/components/workspace/ToggleSwitch.vue';
import { appButtonClasses } from '@/lib/appButton';
import { timeAgo } from '@/lib/timeAgo';
import { toast } from '@/lib/toast';
import type { Sso, SsoConnection, SsoMapping } from './sso';

const props = defineProps<{ sso: Sso; workspaceName: string }>();

const connections = computed(() => props.sso.connections);
const dialogOpen = ref(false);
const editing = ref<string | null>(null);
const editingConnection = computed(
    () => connections.value.find((c) => c.uid === editing.value) ?? null,
);

function add(): void {
    editing.value = null;
    dialogOpen.value = true;
}

function edit(connection: SsoConnection): void {
    editing.value = connection.uid;
    dialogOpen.value = true;
}

const pill = {
    on: 'bg-(--ds-green-bg) text-(--ds-green)',
    off: 'bg-(--ds-hover) text-(--ds-text-muted)',
    waiting: 'bg-(--ds-amber-bg) text-(--ds-amber)',
};

function status(c: SsoConnection): { label: string; tone: keyof typeof pill } {
    if (!c.configured)
        return { label: trans('Not set up yet'), tone: 'waiting' };
    if (!c.testedAt) return { label: trans('Not tested'), tone: 'waiting' };
    return c.enabled
        ? { label: trans('On'), tone: 'on' }
        : { label: trans('Off'), tone: 'off' };
}

const enabled = ref<Record<string, boolean>>({});
const enabledError = ref<Record<string, string>>({});
function syncEnabled(): void {
    enabled.value = Object.fromEntries(
        connections.value.map((c) => [c.uid, c.enabled]),
    );
}
syncEnabled();

function saveEnabled(connection: SsoConnection, value: boolean): void {
    enabledError.value = {};
    router.put(
        workspacePath(`/settings/sso/${connection.uid}/enabled`),
        { enabled: value },
        {
            preserveScroll: true,
            onError: (errors) => {
                enabledError.value = {
                    [connection.uid]: errors.enabled ?? '',
                };
                enabled.value[connection.uid] = connection.enabled;
            },
        },
    );
}

const unserved = computed(() =>
    props.sso.domains.filter((d) => d.connection === null).map((d) => d.domain),
);

const roleOptions = computed<PickerOption<string>[]>(() => [
    { value: 'admin', label: trans('Admin') },
    ...(props.sso.hasStaffRoles
        ? [
              { value: 'member', label: trans('Member') },
              { value: 'viewer', label: trans('Viewer') },
          ]
        : []),
    ...(props.sso.hasCustomRoles
        ? props.sso.customRoles.map((role) => ({
              value: `custom:${role.id}`,
              label: role.name,
              hint: trans('Your role'),
          }))
        : []),
]);

const mappingForm = useForm({ group: '', role: 'member' });
function addMapping(): void {
    mappingForm.post(workspacePath('/settings/sso/role-mappings'), {
        preserveScroll: true,
        onSuccess: () => mappingForm.reset('group'),
    });
}

function changeMapping(mapping: SsoMapping, role: string): void {
    router.put(
        workspacePath(`/settings/sso/role-mappings/${mapping.id}`),
        { role },
        {
            preserveScroll: true,
            onError: (errors) => {
                if (errors.role) toast.error(errors.role);
            },
        },
    );
}

function removeMapping(mapping: SsoMapping): void {
    router.delete(workspacePath(`/settings/sso/role-mappings/${mapping.id}`), {
        preserveScroll: true,
    });
}

const requireSso = ref(props.sso.requireSso);
const requireError = ref<string | null>(null);
function saveRequire(value: boolean): void {
    requireError.value = null;
    router.put(
        workspacePath('/settings/require-sso'),
        { require: value },
        {
            preserveScroll: true,
            onError: (errors) => {
                requireError.value = errors.require ?? null;
                requireSso.value = props.sso.requireSso;
            },
        },
    );
}
const canRequire = computed(() =>
    connections.value.some((c) => c.enabled && c.testedAt),
);

watch(
    () => props.sso,
    (value) => {
        syncEnabled();
        requireSso.value = value.requireSso;
    },
);

const copied = ref<string | null>(null);
async function copy(text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = text;
        setTimeout(() => (copied.value = null), 1500);
    } catch {
        toast.error(trans('Couldn’t copy; select it and copy by hand.'));
    }
}

const testDismissed = ref(false);
const test = computed(() => (testDismissed.value ? null : props.sso.test));
const testConnection = computed(
    () => connections.value.find((c) => c.uid === test.value?.connection)?.name,
);

const row = 'ds-tile-row flex flex-col gap-2 px-5 py-3.5';
const muted = 'text-[13px]/5 text-(--ds-text-muted)';
</script>

<template>
    <section
        id="single-sign-on"
        class="flex scroll-mt-6 flex-col gap-3"
        aria-labelledby="single-sign-on-heading"
    >
        <div class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2">
            <div class="flex min-w-0 grow basis-56 flex-col gap-0.5">
                <h2
                    id="single-sign-on-heading"
                    class="text-[15px]/6 font-semibold tracking-[-0.01em]"
                >
                    {{ $t('Single sign-on') }}
                </h2>
                <p :class="muted">
                    {{
                        $t(
                            'Let your team sign in to :name through your identity provider, like Okta or Microsoft Entra ID, over SAML or OpenID Connect.',
                            { name: workspaceName },
                        )
                    }}
                </p>
            </div>
            <GuideButton to="/guides/sso" :label="$t('How to set up SSO')" />
        </div>

        <div class="flex flex-col gap-3">
            <p
                v-if="!sso.verifiedDomains.length"
                class="rounded-lg bg-(--ds-amber-bg) px-3.5 py-2.5 text-[13px]/5 text-(--ds-amber)"
            >
                {{
                    $t(
                        'Verify your company’s email domain first. Only emails on verified domains can sign in with SSO.',
                    ) + ' '
                }}
                <a
                    href="#verified-domains"
                    class="underline underline-offset-2"
                    >{{ $t('Verify a domain') }}</a
                >
            </p>

            <div
                v-if="!connections.length"
                class="ds-tile flex flex-wrap items-center justify-between gap-3 px-5 py-4"
            >
                <div class="flex min-w-0 items-center gap-3">
                    <KeyRound
                        class="size-4 shrink-0 text-(--ds-text-muted)"
                        :stroke-width="1.75"
                    />
                    <span :class="muted">{{
                        $t('No SSO connection yet.')
                    }}</span>
                </div>
                <AppButton size="sm" variant="primary" @click="add">
                    {{ $t('Set up SSO') }}
                </AppButton>
            </div>

            <div v-else class="ds-tile ds-tile-rows flex flex-col">
                <div
                    v-for="connection in connections"
                    :key="connection.uid"
                    :class="row"
                >
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <span class="text-[13.5px]/5 font-medium">{{
                            connection.name
                        }}</span>
                        <span
                            class="rounded-full bg-(--ds-hover) px-2 py-px font-ui-mono text-[11px]/4 text-(--ds-text-muted)"
                        >
                            {{ connection.type === 'saml' ? 'SAML' : 'OIDC' }}
                        </span>
                        <span
                            class="rounded-full px-2 py-px text-[11.5px]/4 font-medium"
                            :class="pill[status(connection).tone]"
                        >
                            {{ status(connection).label }}
                        </span>
                        <div class="ml-auto flex items-center gap-1.5">
                            <a
                                v-if="connection.configured"
                                :href="connection.testUrl"
                                :class="appButtonClasses('quiet', 'xs')"
                            >
                                {{ $t('Test sign-in') }}
                            </a>
                            <AppButton size="xs" @click="edit(connection)">
                                {{ $t('Edit') }}
                            </AppButton>
                            <ToggleSwitch
                                v-model="enabled[connection.uid]"
                                class="ml-1.5"
                                :label="
                                    $t('Sign in with :name', {
                                        name: connection.name,
                                    })
                                "
                                :disabled="
                                    !enabled[connection.uid] &&
                                    !connection.configured
                                "
                                @update:model-value="
                                    (value: boolean) =>
                                        saveEnabled(connection, value)
                                "
                            />
                        </div>
                    </div>
                    <p class="text-[12.5px]/5 text-(--ds-text-faint)">
                        <template v-if="!connection.configured">
                            {{
                                $t(
                                    'Fill in its details with Edit, then run a test sign-in.',
                                )
                            }}
                        </template>
                        <template v-else>
                            {{
                                connection.domainNames.length
                                    ? connection.domainNames.join(', ')
                                    : $t('No domains yet')
                            }}
                            ·
                            {{
                                connection.members === 1
                                    ? $t('1 person')
                                    : $t(':count people', {
                                          count: String(connection.members),
                                      })
                            }}
                            ·
                            {{
                                $t('Last used :when', {
                                    when: timeAgo(connection.lastUsedAt),
                                })
                            }}
                        </template>
                    </p>
                    <InputError
                        :message="enabledError[connection.uid] || undefined"
                    />
                </div>

                <div
                    class="ds-tile-row flex flex-wrap items-center justify-between gap-3 px-5 py-3"
                >
                    <span
                        v-if="unserved.length"
                        class="text-[12.5px]/5 text-(--ds-amber)"
                    >
                        {{
                            $t(
                                'No connection signs in :domains yet. Add it to one with Edit.',
                                { domains: unserved.join(', ') },
                            )
                        }}
                    </span>
                    <span v-else class="text-[12.5px]/5 text-(--ds-text-faint)">
                        {{
                            $t(
                                'Each connection signs in the domains you give it.',
                            )
                        }}
                    </span>
                    <AppButton size="xs" @click="add">
                        <Plus class="size-3.5" :stroke-width="1.75" />
                        {{ $t('Add connection') }}
                    </AppButton>
                </div>
            </div>

            <div v-if="test" class="ds-tile ds-tile-rows flex flex-col">
                <div :class="row">
                    <div class="flex items-center justify-between gap-3">
                        <span
                            class="text-[13px]/5 font-medium"
                            :class="
                                test.ok
                                    ? 'text-(--ds-green)'
                                    : 'text-(--ds-red)'
                            "
                        >
                            <template v-if="testConnection">
                                {{
                                    test.ok
                                        ? $t('Test sign-in with :name worked', {
                                              name: testConnection,
                                          })
                                        : $t(
                                              'Test sign-in with :name didn’t work',
                                              { name: testConnection },
                                          )
                                }}
                            </template>
                            <template v-else>
                                {{
                                    test.ok
                                        ? $t('Test sign-in worked')
                                        : $t('Test sign-in didn’t work')
                                }}
                            </template>
                        </span>
                        <button
                            type="button"
                            class="cursor-pointer text-(--ds-text-faint) hover:text-(--ds-text)"
                            :title="$t('Dismiss')"
                            @click="testDismissed = true"
                        >
                            <X class="size-3.5" :stroke-width="1.75" />
                        </button>
                    </div>
                    <template v-if="!test.ok">
                        <p class="text-[13px]/5">{{ test.error }}</p>
                        <p
                            v-if="test.detail"
                            class="font-ui-mono text-[12px]/5 break-all text-(--ds-text-muted)"
                        >
                            {{ test.detail }}
                        </p>
                    </template>
                    <template v-else>
                        <p class="text-[12.5px]/5 text-(--ds-text-faint)">
                            {{
                                $t(
                                    'Here’s what your identity provider sent. Nothing was changed and nobody was added.',
                                )
                            }}
                        </p>
                        <dl
                            class="grid grid-cols-[8rem_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-[13px]/5"
                        >
                            <dt class="text-(--ds-text-muted)">
                                {{ $t('Email') }}
                            </dt>
                            <dd class="font-ui-mono text-[12.5px] break-all">
                                {{ test.email }}
                                <span
                                    v-if="!test.domainVerified"
                                    class="ml-1 font-ui text-(--ds-amber)"
                                    >{{
                                        $t(
                                            '(not on a domain this connection signs in)',
                                        )
                                    }}</span
                                >
                            </dd>
                            <dt class="text-(--ds-text-muted)">
                                {{ $t('Name') }}
                            </dt>
                            <dd>{{ test.name || $t('None sent') }}</dd>
                            <dt class="text-(--ds-text-muted)">
                                {{ $t('Subject') }}
                            </dt>
                            <dd class="font-ui-mono text-[12.5px] break-all">
                                {{ test.subject }}
                            </dd>
                            <dt class="text-(--ds-text-muted)">
                                {{ $t('Groups') }}
                            </dt>
                            <dd class="flex flex-wrap gap-1">
                                <span
                                    v-for="group in test.groups"
                                    :key="group"
                                    class="rounded-md bg-(--ds-hover) px-1.5 py-px font-ui-mono text-[12px]/5"
                                    >{{ group }}</span
                                >
                                <span
                                    v-if="!test.groups?.length"
                                    class="text-(--ds-text-faint)"
                                    >{{ $t('None sent') }}</span
                                >
                            </dd>
                            <template v-if="test.encrypted !== undefined">
                                <dt class="text-(--ds-text-muted)">
                                    {{ $t('Encrypted') }}
                                </dt>
                                <dd>
                                    {{ test.encrypted ? $t('Yes') : $t('No') }}
                                </dd>
                            </template>
                            <dt class="text-(--ds-text-muted)">
                                {{ $t('Would join as') }}
                            </dt>
                            <dd>{{ test.role }}</dd>
                        </dl>
                        <p
                            v-if="test.received?.length"
                            class="font-ui-mono text-[11.5px]/4 break-all text-(--ds-text-faint)"
                        >
                            {{
                                $t('Received: :names', {
                                    names: test.received.join(', '),
                                })
                            }}
                        </p>
                    </template>
                </div>
            </div>

            <div v-if="connections.length" class="ds-tile flex flex-col">
                <div :class="row">
                    <span class="text-[13.5px]/5 font-medium">{{
                        $t('Sign-in link')
                    }}</span>
                    <button
                        type="button"
                        class="flex cursor-pointer items-center gap-1.5 self-start text-left font-ui-mono text-[12.5px]/5 break-all text-(--ds-text-secondary) hover:text-(--ds-text)"
                        :title="$t('Copy')"
                        @click="copy(sso.startUrl)"
                    >
                        {{ sso.startUrl }}
                        <component
                            :is="copied === sso.startUrl ? Check : Copy"
                            class="size-3 shrink-0 text-(--ds-text-faint)"
                            :stroke-width="1.75"
                        />
                    </button>
                    <span class="text-[12.5px]/5 text-(--ds-text-faint)">{{
                        connections.length > 1
                            ? $t(
                                  'Share it with your team: it asks which connection to use. Continue with SSO on the sign-in page picks one from their email.',
                              )
                            : $t(
                                  'Share it with your team, or let them use Continue with SSO on the sign-in page.',
                              )
                    }}</span>
                </div>
            </div>

            <template v-if="connections.length">
                <div class="mt-2 flex flex-col gap-0.5">
                    <span class="text-[13.5px]/5 font-medium">{{
                        $t('Roles from groups')
                    }}</span>
                    <span :class="muted">{{
                        $t(
                            'For every connection, and SCIM. Someone in more than one group gets the most powerful role.',
                        )
                    }}</span>
                </div>
                <div class="ds-tile flex flex-col gap-3 px-5 py-3.5">
                    <ul
                        v-if="sso.mappings.length"
                        class="flex flex-col divide-y divide-(--ds-divider) rounded-lg border border-(--ds-border)"
                    >
                        <li
                            v-for="mapping in sso.mappings"
                            :key="mapping.id"
                            class="flex flex-wrap items-center gap-3 px-3.5 py-2"
                        >
                            <span
                                class="min-w-0 grow basis-40 truncate font-ui-mono text-[12.5px]/5"
                                :title="mapping.group"
                                >{{ mapping.group }}</span
                            >
                            <div class="w-full sm:w-44">
                                <PickerMenu
                                    :model-value="mapping.role"
                                    :options="roleOptions"
                                    @update:model-value="
                                        (role: string) =>
                                            changeMapping(mapping, role)
                                    "
                                />
                            </div>
                            <AppButton
                                size="xs"
                                variant="quiet"
                                @click="removeMapping(mapping)"
                            >
                                {{ $t('Remove') }}
                            </AppButton>
                        </li>
                    </ul>
                    <form
                        class="flex flex-wrap items-center gap-2"
                        @submit.prevent="addMapping"
                    >
                        <Input
                            v-model="mappingForm.group"
                            class="h-8 min-w-40 grow basis-48 font-ui-mono text-[12.5px]"
                            :placeholder="$t('Group name or ID')"
                            :aria-label="$t('Group name or ID')"
                            autocomplete="off"
                            spellcheck="false"
                        />
                        <div class="w-full sm:w-44">
                            <PickerMenu
                                id="sso-mapping-role"
                                v-model="mappingForm.role"
                                :options="roleOptions"
                            />
                        </div>
                        <AppButton
                            size="sm"
                            type="submit"
                            :disabled="
                                mappingForm.processing ||
                                !mappingForm.group.trim()
                            "
                        >
                            {{ $t('Add') }}
                        </AppButton>
                    </form>
                    <InputError
                        :message="
                            mappingForm.errors.group ?? mappingForm.errors.role
                        "
                    />
                </div>
            </template>

            <div
                v-if="connections.length"
                class="ds-tile flex flex-col gap-2 px-5 py-3.5"
            >
                <div class="flex items-start justify-between gap-6">
                    <div class="flex min-w-0 flex-col gap-0.5">
                        <span class="text-[13.5px]/5 font-medium">{{
                            $t('Require SSO')
                        }}</span>
                        <span :class="muted">{{
                            $t(
                                'Members get in only after signing in with SSO, and people on your domains can’t sign in with a password, Google or GitHub. The owner can always get in.',
                            )
                        }}</span>
                    </div>
                    <ToggleSwitch
                        v-model="requireSso"
                        :label="$t('Require SSO')"
                        :disabled="!requireSso && !canRequire"
                        @update:model-value="saveRequire"
                    />
                </div>
                <p
                    v-if="!requireSso && !canRequire"
                    class="text-[12.5px]/5 text-(--ds-text-faint)"
                >
                    {{
                        $t(
                            'Turn a connection on and run a test sign-in that works first.',
                        )
                    }}
                </p>
                <p
                    v-else-if="
                        !requireSso && !sso.isOwner && !sso.signedInWithSso
                    "
                    class="text-[12.5px]/5 text-(--ds-text-faint)"
                >
                    {{
                        $t(
                            'To turn it on, sign in with SSO first, so you can still get in.',
                        )
                    }}
                </p>
                <InputError :message="requireError ?? undefined" />
            </div>
        </div>

        <SsoConnectionDialog
            v-model:open="dialogOpen"
            :sso="sso"
            :connection="editingConnection"
            :role-options="roleOptions"
            @created="(uid: string) => (editing = uid)"
        />
    </section>
</template>
