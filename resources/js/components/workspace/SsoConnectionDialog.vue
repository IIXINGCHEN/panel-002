<script setup lang="ts">
import { workspacePath } from '@/lib/workspaceRoute';
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Check, ChevronRight } from '@lucide/vue';
import { SolarCopy as Copy, SolarDownload as Download } from '@/lib/solarIcons';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import GuideButton from '@/components/docs/GuideButton.vue';
import { Input } from '@/components/ui/input';
import AppButton from '@/components/workspace/AppButton.vue';
import MorphHeight from '@/components/workspace/MorphHeight.vue';
import PickerMenu from '@/components/workspace/PickerMenu.vue';
import type { PickerOption } from '@/components/workspace/PickerMenu.vue';
import SsoEncryptionPanel from './SsoEncryptionPanel.vue';
import SsoLinkedPeople from './SsoLinkedPeople.vue';
import TickBox from '@/components/workspace/TickBox.vue';
import ToggleSwitch from '@/components/workspace/ToggleSwitch.vue';
import { appButtonClasses } from '@/lib/appButton';
import { toast } from '@/lib/toast';
import { providerFromName } from './sso';
import type { Sso, SsoConnection, SsoProvider, SsoType } from './sso';
import { ssoGuide } from './ssoGuides';

const props = defineProps<{
    sso: Sso;
    connection: SsoConnection | null;
    roleOptions: PickerOption<string>[];
}>();
const emit = defineEmits<{ created: [uid: string] }>();
const open = defineModel<boolean>('open', { required: true });

const connection = computed(() => props.connection);
const step = computed<'choose' | 'configure'>(() =>
    connection.value ? 'configure' : 'choose',
);

function freeDomains(): number[] {
    return props.sso.domains
        .filter((d) => d.connection === null)
        .map((d) => d.id);
}
function domainOwner(id: number): string | null {
    const uid = props.sso.domains.find((d) => d.id === id)?.connection;
    if (!uid || uid === connection.value?.uid) return null;
    return props.sso.connections.find((c) => c.uid === uid)?.name ?? null;
}
function toggleDomain(list: number[], id: number, on: boolean): number[] {
    return on ? [...new Set([...list, id])] : list.filter((d) => d !== id);
}

const provider = ref<SsoProvider>('okta');
const type = ref<SsoType>('saml');
const name = ref('Okta');
const newDomains = ref<number[]>([]);
const creating = ref(false);
const chooseError = ref<string | null>(null);

const providers = computed<{ value: SsoProvider; label: string }[]>(() => [
    { value: 'okta', label: 'Okta' },
    { value: 'entra', label: 'Microsoft Entra ID' },
    { value: 'google', label: 'Google Workspace' },
    { value: 'keycloak', label: 'Keycloak' },
    { value: 'other', label: trans('Something else') },
]);
const typeOptions: { value: SsoType; label: string }[] = [
    { value: 'saml', label: 'SAML' },
    { value: 'oidc', label: 'OpenID Connect' },
];

function pickProvider(value: SsoProvider): void {
    provider.value = value;
    type.value = 'saml';
    name.value =
        value === 'other'
            ? ''
            : (providers.value.find((p) => p.value === value)?.label ?? '');
}

function create(): void {
    chooseError.value = null;
    creating.value = true;
    const before = new Set(props.sso.connections.map((c) => c.uid));
    router.post(
        workspacePath('/settings/sso'),
        { type: type.value, name: name.value, domains: newDomains.value },
        {
            preserveScroll: true,
            onSuccess: (page) => {
                const sso = (page.props as { sso?: Sso }).sso;
                const made = sso?.connections.find((c) => !before.has(c.uid));
                if (made) emit('created', made.uid);
            },
            onError: (errors) => {
                chooseError.value =
                    errors.type ??
                    errors.name ??
                    errors.domains ??
                    trans('That didn’t work.');
            },
            onFinish: () => (creating.value = false),
        },
    );
}

type Form = {
    name: string;
    domains: number[];
    issuer: string;
    client_id: string;
    client_secret: string;
    scopes: string;
    idp_metadata_url: string;
    idp_metadata_xml: string;
    idp_entity_id: string;
    idp_sso_url: string;
    idp_slo_url: string;
    idp_certificates: string;
    email_attribute: string;
    name_attribute: string;
    group_attribute: string;
    sign_requests: boolean;
    want_assertions_signed: boolean;
    require_encrypted_assertions: boolean;
    allow_idp_initiated: boolean;
    default_role: string;
    sync_roles: boolean;
};

function fromConnection(): Form {
    const c = connection.value;
    return {
        name: c?.name ?? '',
        domains: c?.domains ?? [],
        issuer: c?.issuer ?? '',
        client_id: c?.clientId ?? '',
        client_secret: '',
        scopes: c?.scopes ?? 'openid email profile',
        idp_metadata_url: c?.idpMetadataUrl ?? '',
        idp_metadata_xml: '',
        idp_entity_id: c?.idpEntityId ?? '',
        idp_sso_url: c?.idpSsoUrl ?? '',
        idp_slo_url: c?.idpSloUrl ?? '',
        idp_certificates: c?.idpCertificatesPem ?? '',
        email_attribute: c?.emailAttribute ?? '',
        name_attribute: c?.nameAttribute ?? '',
        group_attribute: c?.groupAttribute ?? 'groups',
        sign_requests: c?.signRequests ?? false,
        want_assertions_signed: c?.wantAssertionsSigned ?? true,
        require_encrypted_assertions: c?.requireEncryptedAssertions ?? true,
        allow_idp_initiated: c?.allowIdpInitiated ?? false,
        default_role: c?.defaultRole ?? 'member',
        sync_roles: c?.syncRoles ?? false,
    };
}

const form = ref<Form>(fromConnection());
const errors = ref<Record<string, string>>({});
const saving = ref(false);
const pasteXml = ref(false);
const advanced = ref(false);

watch(open, (value) => {
    if (!value) return;
    form.value = fromConnection();
    errors.value = {};
    pasteXml.value = false;
    advanced.value = false;
    if (connection.value) {
        provider.value = providerFromName(connection.value.name);
    } else {
        pickProvider('okta');
        newDomains.value = freeDomains();
    }
});
watch(
    () => connection.value?.uid,
    () => (form.value = fromConnection()),
);

function save(): void {
    const c = connection.value;
    if (!c) return;
    errors.value = {};
    saving.value = true;
    const f = form.value;
    const common = {
        name: f.name,
        domains: f.domains,
        group_attribute: f.group_attribute,
        default_role: f.default_role,
        sync_roles: f.sync_roles,
    };
    const data =
        c.type === 'oidc'
            ? {
                  ...common,
                  issuer: f.issuer,
                  client_id: f.client_id,
                  client_secret: f.client_secret,
                  scopes: f.scopes,
              }
            : {
                  ...common,
                  idp_metadata_url: f.idp_metadata_url,
                  refresh_metadata:
                      !pasteXml.value && f.idp_metadata_url.trim() !== '',
                  ...(pasteXml.value && f.idp_metadata_xml.trim()
                      ? { idp_metadata_xml: f.idp_metadata_xml }
                      : {
                            idp_entity_id: f.idp_entity_id,
                            idp_sso_url: f.idp_sso_url,
                            idp_certificates: f.idp_certificates,
                        }),
                  idp_slo_url: f.idp_slo_url,
                  email_attribute: f.email_attribute,
                  name_attribute: f.name_attribute,
                  sign_requests: f.sign_requests,
                  want_assertions_signed: f.want_assertions_signed,
                  require_encrypted_assertions: f.require_encrypted_assertions,
                  allow_idp_initiated: f.allow_idp_initiated,
              };
    router.put(workspacePath(`/settings/sso/${c.uid}`), data, {
        preserveScroll: true,
        onSuccess: () => {
            form.value = fromConnection();
            pasteXml.value = false;
        },
        onError: (e) => (errors.value = e),
        onFinish: () => (saving.value = false),
    });
}

function remove(): void {
    const c = connection.value;
    if (
        !c ||
        !window.confirm(
            trans(
                'Remove :name? People can’t sign in with it any more. Their accounts stay.',
                { name: c.name },
            ),
        )
    )
        return;
    router.delete(workspacePath(`/settings/sso/${c.uid}`), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
        onError: (e) => {
            if (e.connection) toast.error(e.connection);
        },
    });
}

const values = computed(() => {
    const c = connection.value;
    if (!c) return [];
    return c.type === 'oidc'
        ? [
              { label: trans('Redirect URI'), value: c.redirectUri },
              {
                  label: trans('Post-logout redirect URI'),
                  value: props.sso.postLogoutRedirectUri,
              },
              {
                  label: trans('Back-channel logout URL'),
                  value: props.sso.backchannelLogoutUrl,
              },
          ]
        : [
              { label: trans('ACS URL'), value: c.acsUrl },
              { label: trans('Entity ID (audience)'), value: c.spEntityId },
              { label: trans('Metadata URL'), value: c.metadataUrl },
              { label: trans('SLS URL (single logout)'), value: c.slsUrl },
          ];
});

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

const guide = computed<string[]>(() =>
    ssoGuide(provider.value, connection.value?.type ?? type.value),
);

const toggles = computed<
    {
        key: 'want_assertions_signed' | 'sign_requests' | 'allow_idp_initiated';
        label: string;
        hint: string;
    }[]
>(() => [
    {
        key: 'want_assertions_signed',
        label: trans('Require signed assertions'),
        hint: trans('Off, the response as a whole must be signed instead.'),
    },
    {
        key: 'sign_requests',
        label: trans('Sign requests'),
        hint: trans(
            'Our metadata then carries the certificate to check them with. Logout requests are signed whenever there’s an IdP logout URL.',
        ),
    },
    {
        key: 'allow_idp_initiated',
        label: trans('Allow sign-in from the IdP’s app list'),
        hint: trans(
            'Off, sign-ins have to start from ServerOS, which is safer.',
        ),
    },
]);

const label = 'text-[12.5px]/4 text-(--ds-text-muted)';
const hint = 'text-[12.5px]/5 text-(--ds-text-faint)';
const section = 'text-[13px]/5 font-medium';
const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 font-ui-mono text-xs/5 text-(--ds-text) outline-none placeholder:text-(--ds-text-faint) focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal font-ui text-foreground sm:max-w-xl"
        >
            <DialogHeader>
                <DialogTitle>
                    {{
                        step === 'choose'
                            ? $t('Add an SSO connection')
                            : connection?.name
                    }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        step === 'choose'
                            ? $t(
                                  'Pick your identity provider. You can change the details later.',
                              )
                            : connection?.type === 'saml'
                              ? $t('SAML connection')
                              : $t('OpenID Connect connection')
                    }}
                </DialogDescription>
                <GuideButton
                    class="self-start max-sm:self-center"
                    to="/guides/sso"
                    :label="$t('How to set up SSO')"
                />
            </DialogHeader>

            <MorphHeight>
                <Transition name="morph" mode="out-in">
                    <form
                        v-if="step === 'choose'"
                        key="choose"
                        class="flex max-h-[68svh] flex-col gap-5 overflow-y-auto"
                        @submit.prevent="create"
                    >
                        <div class="flex flex-col gap-2">
                            <span :class="label">{{
                                $t('Identity provider')
                            }}</span>
                            <div class="ds-tile ds-tile-rows flex flex-col">
                                <button
                                    v-for="option in providers"
                                    :key="option.value"
                                    type="button"
                                    class="ds-tile-row flex cursor-pointer items-center justify-between gap-3 px-4 py-2.5 text-left text-[13.5px]/5 hover:bg-(--ds-hover)"
                                    :aria-pressed="provider === option.value"
                                    @click="pickProvider(option.value)"
                                >
                                    <span>{{ option.label }}</span>
                                    <Check
                                        v-if="provider === option.value"
                                        class="size-4 text-(--ds-text)"
                                        :stroke-width="1.75"
                                    />
                                </button>
                            </div>
                        </div>

                        <div class="flex flex-col gap-2">
                            <span :class="label">{{ $t('Protocol') }}</span>
                            <div class="ds-segments self-start" role="group">
                                <button
                                    v-for="option in typeOptions"
                                    :key="option.value"
                                    type="button"
                                    class="cursor-pointer"
                                    :aria-pressed="type === option.value"
                                    @click="type = option.value"
                                >
                                    {{ option.label }}
                                </button>
                            </div>
                            <p :class="hint">
                                {{
                                    type === 'saml'
                                        ? $t(
                                              'SAML works with almost every identity provider, can send groups, and encrypts each sign-in to ServerOS.',
                                          )
                                        : $t(
                                              'OpenID Connect is quicker to set up where your provider has it.',
                                          )
                                }}
                            </p>
                        </div>

                        <div class="flex flex-col gap-1.5">
                            <label for="sso-name" :class="label">{{
                                $t('Name')
                            }}</label>
                            <Input
                                id="sso-name"
                                v-model="name"
                                class="h-8 text-[13px]"
                                :placeholder="$t('Acme SSO')"
                                maxlength="80"
                            />
                            <p :class="hint">
                                {{
                                    $t(
                                        'People see it on the sign-in page and in the activity log.',
                                    )
                                }}
                            </p>
                        </div>

                        <div
                            v-if="sso.domains.length"
                            class="flex flex-col gap-2"
                        >
                            <span :class="label">{{
                                $t('Domains it signs in')
                            }}</span>
                            <label
                                v-for="domain in sso.domains"
                                :key="domain.id"
                                class="flex items-center gap-2.5 text-[13px]/5"
                                :class="{
                                    'text-(--ds-text-faint)': domainOwner(
                                        domain.id,
                                    ),
                                }"
                            >
                                <TickBox
                                    :model-value="
                                        newDomains.includes(domain.id)
                                    "
                                    :disabled="!!domainOwner(domain.id)"
                                    @update:model-value="
                                        (on: boolean) =>
                                            (newDomains = toggleDomain(
                                                newDomains,
                                                domain.id,
                                                on,
                                            ))
                                    "
                                />
                                <span class="font-ui-mono text-[12.5px]">{{
                                    domain.domain
                                }}</span>
                                <span
                                    v-if="domainOwner(domain.id)"
                                    class="text-[12px]"
                                    >{{
                                        $t('uses :name', {
                                            name: domainOwner(domain.id) ?? '',
                                        })
                                    }}</span
                                >
                            </label>
                        </div>

                        <InputError :message="chooseError ?? undefined" />

                        <div class="flex justify-end gap-2">
                            <AppButton variant="quiet" @click="open = false">
                                {{ $t('Cancel') }}
                            </AppButton>
                            <AppButton
                                variant="primary"
                                type="submit"
                                :disabled="creating"
                            >
                                {{ $t('Continue') }}
                                <ChevronRight
                                    class="size-3.5"
                                    :stroke-width="1.75"
                                />
                            </AppButton>
                        </div>
                    </form>

                    <form
                        v-else-if="connection"
                        key="configure"
                        class="flex max-h-[68svh] flex-col gap-5 overflow-y-auto"
                        @submit.prevent="save"
                    >
                        <ol
                            class="flex list-decimal flex-col gap-1 pl-5 text-[13px]/5 text-(--ds-text-secondary)"
                        >
                            <li v-for="line in guide" :key="line">
                                {{ line }}
                            </li>
                        </ol>

                        <div class="flex flex-col gap-2">
                            <span :class="label">{{
                                $t('Paste these into your identity provider')
                            }}</span>
                            <div
                                class="rounded-lg border border-(--ds-border) bg-(--ds-field)"
                            >
                                <div
                                    v-for="(item, i) in values"
                                    :key="item.label"
                                    class="flex flex-col gap-0.5 px-3.5 py-2.5"
                                    :class="{
                                        'border-t border-(--ds-divider)': i > 0,
                                    }"
                                >
                                    <span
                                        class="text-[12px]/4 text-(--ds-text-muted)"
                                        >{{ item.label }}</span
                                    >
                                    <button
                                        type="button"
                                        class="flex cursor-pointer items-center gap-1.5 text-left font-ui-mono text-[12px]/5 break-all hover:text-(--ds-text)"
                                        :title="$t('Copy')"
                                        @click="copy(item.value)"
                                    >
                                        {{ item.value }}
                                        <component
                                            :is="
                                                copied === item.value
                                                    ? Check
                                                    : Copy
                                            "
                                            class="size-3 shrink-0 text-(--ds-text-faint)"
                                            :stroke-width="1.75"
                                        />
                                    </button>
                                </div>
                            </div>
                            <p
                                v-if="connection.sharedRedirectUri"
                                class="text-[12.5px]/5 text-(--ds-amber)"
                            >
                                {{
                                    $t(
                                        'This connection still uses the old redirect URI. Add the one above at your identity provider, then run a test sign-in to switch to it.',
                                    )
                                }}
                            </p>
                        </div>

                        <div class="flex flex-col gap-1.5">
                            <label for="sso-edit-name" :class="label">{{
                                $t('Name')
                            }}</label>
                            <Input
                                id="sso-edit-name"
                                v-model="form.name"
                                class="h-8 text-[13px]"
                                maxlength="80"
                            />
                            <InputError :message="errors.name" />
                        </div>

                        <div class="flex flex-col gap-2">
                            <span :class="label">{{
                                $t('Domains it signs in')
                            }}</span>
                            <p v-if="!sso.domains.length" :class="hint">
                                {{
                                    $t(
                                        'Verify a domain first. Only emails on the domains you tick here can sign in through this connection.',
                                    )
                                }}
                            </p>
                            <label
                                v-for="domain in sso.domains"
                                :key="domain.id"
                                class="flex items-center gap-2.5 text-[13px]/5"
                                :class="{
                                    'text-(--ds-text-faint)': domainOwner(
                                        domain.id,
                                    ),
                                }"
                            >
                                <TickBox
                                    :model-value="
                                        form.domains.includes(domain.id)
                                    "
                                    :disabled="!!domainOwner(domain.id)"
                                    @update:model-value="
                                        (on: boolean) =>
                                            (form.domains = toggleDomain(
                                                form.domains,
                                                domain.id,
                                                on,
                                            ))
                                    "
                                />
                                <span class="font-ui-mono text-[12.5px]">{{
                                    domain.domain
                                }}</span>
                                <span
                                    v-if="domainOwner(domain.id)"
                                    class="text-[12px]"
                                    >{{
                                        $t('uses :name', {
                                            name: domainOwner(domain.id) ?? '',
                                        })
                                    }}</span
                                >
                            </label>
                            <InputError :message="errors.domains" />
                        </div>

                        <template v-if="connection.type === 'oidc'">
                            <div class="flex flex-col gap-1.5">
                                <label for="sso-issuer" :class="label">{{
                                    $t('Issuer URL')
                                }}</label>
                                <Input
                                    id="sso-issuer"
                                    v-model="form.issuer"
                                    class="h-8 font-ui-mono text-[12.5px]"
                                    placeholder="https://acme.okta.com"
                                    spellcheck="false"
                                    autocomplete="off"
                                />
                                <InputError :message="errors.issuer" />
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="flex flex-col gap-1.5">
                                    <label for="sso-client-id" :class="label">{{
                                        $t('Client ID')
                                    }}</label>
                                    <Input
                                        id="sso-client-id"
                                        v-model="form.client_id"
                                        class="h-8 font-ui-mono text-[12.5px]"
                                        spellcheck="false"
                                        autocomplete="off"
                                    />
                                    <InputError :message="errors.client_id" />
                                </div>
                                <div class="flex flex-col gap-1.5">
                                    <label
                                        for="sso-client-secret"
                                        :class="label"
                                        >{{ $t('Client secret') }}</label
                                    >
                                    <Input
                                        id="sso-client-secret"
                                        v-model="form.client_secret"
                                        type="password"
                                        class="h-8 font-ui-mono text-[12.5px]"
                                        :placeholder="
                                            connection.hasClientSecret
                                                ? $t(
                                                      'Saved. Leave blank to keep.',
                                                  )
                                                : ''
                                        "
                                        autocomplete="new-password"
                                    />
                                    <InputError
                                        :message="errors.client_secret"
                                    />
                                </div>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="flex flex-col gap-1.5">
                                    <label for="sso-scopes" :class="label">{{
                                        $t('Scopes')
                                    }}</label>
                                    <Input
                                        id="sso-scopes"
                                        v-model="form.scopes"
                                        class="h-8 font-ui-mono text-[12.5px]"
                                        spellcheck="false"
                                    />
                                    <InputError :message="errors.scopes" />
                                </div>
                                <div class="flex flex-col gap-1.5">
                                    <label for="sso-groups" :class="label">{{
                                        $t('Groups claim')
                                    }}</label>
                                    <Input
                                        id="sso-groups"
                                        v-model="form.group_attribute"
                                        class="h-8 font-ui-mono text-[12.5px]"
                                        placeholder="groups"
                                        spellcheck="false"
                                    />
                                    <InputError
                                        :message="errors.group_attribute"
                                    />
                                </div>
                            </div>
                            <p :class="hint">
                                {{
                                    connection.idpLogout
                                        ? $t(
                                              'Logging out of ServerOS logs out at your provider too.',
                                          )
                                        : $t(
                                              'Your provider doesn’t list a logout endpoint, so logging out of ServerOS only logs out of ServerOS.',
                                          )
                                }}
                            </p>
                        </template>

                        <template v-else>
                            <div class="flex flex-col gap-1.5">
                                <div class="flex items-center justify-between">
                                    <label
                                        :for="
                                            pasteXml
                                                ? 'sso-metadata-xml'
                                                : 'sso-metadata-url'
                                        "
                                        :class="label"
                                        >{{
                                            pasteXml
                                                ? $t('IdP metadata XML')
                                                : $t('IdP metadata URL')
                                        }}</label
                                    >
                                    <button
                                        type="button"
                                        class="cursor-pointer text-[12.5px]/4 text-(--ds-text-muted) underline-offset-4 hover:underline"
                                        @click="pasteXml = !pasteXml"
                                    >
                                        {{
                                            pasteXml
                                                ? $t('Use a URL instead')
                                                : $t('Paste XML instead')
                                        }}
                                    </button>
                                </div>
                                <textarea
                                    v-if="pasteXml"
                                    id="sso-metadata-xml"
                                    v-model="form.idp_metadata_xml"
                                    rows="5"
                                    spellcheck="false"
                                    placeholder="<md:EntityDescriptor …>"
                                    :class="textarea"
                                />
                                <Input
                                    v-else
                                    id="sso-metadata-url"
                                    v-model="form.idp_metadata_url"
                                    class="h-8 font-ui-mono text-[12.5px]"
                                    placeholder="https://acme.okta.com/app/…/sso/saml/metadata"
                                    spellcheck="false"
                                    autocomplete="off"
                                />
                                <p :class="hint">
                                    {{
                                        pasteXml
                                            ? $t(
                                                  'Saving reads the entity ID, sign-in and logout URLs and certificates from it.',
                                              )
                                            : $t(
                                                  'Saving reads the entity ID, sign-in and logout URLs and certificates from it, and ServerOS reads it again each day for new certificates.',
                                              )
                                    }}
                                </p>
                                <p
                                    v-if="connection.metadataError"
                                    class="text-[12.5px]/5 text-(--ds-amber)"
                                >
                                    {{
                                        $t(
                                            'The last daily read didn’t work, so the saved copy is in use: :error',
                                            { error: connection.metadataError },
                                        )
                                    }}
                                </p>
                                <InputError
                                    :message="
                                        errors.idp_metadata_xml ??
                                        errors.idp_metadata_url
                                    "
                                />
                            </div>

                            <template v-if="!pasteXml">
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <div class="flex flex-col gap-1.5">
                                        <label
                                            for="sso-entity"
                                            :class="label"
                                            >{{ $t('IdP entity ID') }}</label
                                        >
                                        <Input
                                            id="sso-entity"
                                            v-model="form.idp_entity_id"
                                            class="h-8 font-ui-mono text-[12.5px]"
                                            spellcheck="false"
                                        />
                                        <InputError
                                            :message="errors.idp_entity_id"
                                        />
                                    </div>
                                    <div class="flex flex-col gap-1.5">
                                        <label
                                            for="sso-sso-url"
                                            :class="label"
                                            >{{ $t('IdP sign-in URL') }}</label
                                        >
                                        <Input
                                            id="sso-sso-url"
                                            v-model="form.idp_sso_url"
                                            class="h-8 font-ui-mono text-[12.5px]"
                                            spellcheck="false"
                                        />
                                        <InputError
                                            :message="errors.idp_sso_url"
                                        />
                                    </div>
                                </div>
                                <div class="flex flex-col gap-1.5">
                                    <label for="sso-certs" :class="label">{{
                                        $t('Signing certificates')
                                    }}</label>
                                    <textarea
                                        id="sso-certs"
                                        v-model="form.idp_certificates"
                                        rows="4"
                                        spellcheck="false"
                                        placeholder="-----BEGIN CERTIFICATE-----"
                                        :class="textarea"
                                    />
                                    <p :class="hint">
                                        {{
                                            $t(
                                                'Paste two while your IdP rotates its certificate. Either one is accepted.',
                                            )
                                        }}
                                    </p>
                                    <ul
                                        v-if="connection.idpCertificates.length"
                                        class="flex flex-col gap-0.5"
                                    >
                                        <li
                                            v-for="cert in connection.idpCertificates"
                                            :key="cert.fingerprint"
                                            class="font-ui-mono text-[11.5px]/4 text-(--ds-text-muted)"
                                        >
                                            {{
                                                cert.subject ??
                                                $t('Certificate')
                                            }}
                                            · {{ cert.fingerprint }}
                                            <template v-if="cert.expiresAt">
                                                ·
                                                {{
                                                    $t('until :date', {
                                                        date: new Date(
                                                            cert.expiresAt,
                                                        ).toLocaleDateString(),
                                                    })
                                                }}
                                            </template>
                                        </li>
                                    </ul>
                                    <InputError
                                        :message="errors.idp_certificates"
                                    />
                                </div>
                            </template>

                            <div class="flex flex-col gap-2">
                                <span :class="section">{{
                                    $t('Encryption')
                                }}</span>
                                <SsoEncryptionPanel
                                    v-model:required="
                                        form.require_encrypted_assertions
                                    "
                                    :connection="connection"
                                />
                            </div>

                            <div class="flex flex-col gap-1.5">
                                <span :class="section">{{ $t('Logout') }}</span>
                                <label for="sso-slo-url" :class="label">{{
                                    $t('IdP logout URL')
                                }}</label>
                                <Input
                                    id="sso-slo-url"
                                    v-model="form.idp_slo_url"
                                    class="h-8 font-ui-mono text-[12.5px]"
                                    :placeholder="
                                        $t('From the metadata, or paste it')
                                    "
                                    spellcheck="false"
                                    autocomplete="off"
                                />
                                <p :class="hint">
                                    {{
                                        $t(
                                            'With one, logging out of ServerOS logs out at your IdP too, with a signed request. Logouts your IdP sends to the SLS URL end people’s ServerOS sessions.',
                                        )
                                    }}
                                </p>
                                <a
                                    v-if="connection.idpSloUrl"
                                    :href="
                                        workspacePath(
                                            `/settings/sso/${connection.uid}/certificate?use=signing`,
                                        )
                                    "
                                    :class="
                                        appButtonClasses(
                                            'quiet',
                                            'xs',
                                            'self-start',
                                        )
                                    "
                                    download
                                >
                                    <Download
                                        class="size-3.5"
                                        :stroke-width="1.75"
                                    />
                                    {{ $t('Signing certificate (PEM)') }}
                                </a>
                                <InputError :message="errors.idp_slo_url" />
                            </div>

                            <button
                                type="button"
                                class="flex cursor-pointer items-center gap-1 self-start text-[12.5px]/4 text-(--ds-text-muted) hover:text-(--ds-text)"
                                :aria-expanded="advanced"
                                @click="advanced = !advanced"
                            >
                                <ChevronRight
                                    class="size-3.5 transition-transform"
                                    :class="{ 'rotate-90': advanced }"
                                    :stroke-width="1.75"
                                />
                                {{ $t('Attributes and signing') }}
                            </button>
                            <div v-if="advanced" class="flex flex-col gap-4">
                                <div class="grid gap-3 sm:grid-cols-3">
                                    <div class="flex flex-col gap-1.5">
                                        <label
                                            for="sso-email-attr"
                                            :class="label"
                                            >{{ $t('Email attribute') }}</label
                                        >
                                        <Input
                                            id="sso-email-attr"
                                            v-model="form.email_attribute"
                                            class="h-8 font-ui-mono text-[12.5px]"
                                            :placeholder="$t('email or NameID')"
                                            spellcheck="false"
                                        />
                                    </div>
                                    <div class="flex flex-col gap-1.5">
                                        <label
                                            for="sso-name-attr"
                                            :class="label"
                                            >{{ $t('Name attribute') }}</label
                                        >
                                        <Input
                                            id="sso-name-attr"
                                            v-model="form.name_attribute"
                                            class="h-8 font-ui-mono text-[12.5px]"
                                            placeholder="displayName"
                                            spellcheck="false"
                                        />
                                    </div>
                                    <div class="flex flex-col gap-1.5">
                                        <label
                                            for="sso-groups-attr"
                                            :class="label"
                                            >{{ $t('Groups attribute') }}</label
                                        >
                                        <Input
                                            id="sso-groups-attr"
                                            v-model="form.group_attribute"
                                            class="h-8 font-ui-mono text-[12.5px]"
                                            placeholder="groups"
                                            spellcheck="false"
                                        />
                                    </div>
                                </div>
                                <p class="-mt-2" :class="hint">
                                    {{
                                        $t(
                                            'Left empty, ServerOS looks for the usual names, Entra’s included.',
                                        )
                                    }}
                                </p>
                                <div
                                    v-for="toggle in toggles"
                                    :key="toggle.key"
                                    class="flex items-start justify-between gap-6"
                                >
                                    <div class="flex min-w-0 flex-col gap-0.5">
                                        <span
                                            class="text-[13px]/5 font-medium"
                                            >{{ toggle.label }}</span
                                        >
                                        <span
                                            class="text-[12.5px]/5 text-(--ds-text-muted)"
                                            >{{ toggle.hint }}</span
                                        >
                                    </div>
                                    <ToggleSwitch
                                        v-model="form[toggle.key]"
                                        :label="toggle.label"
                                    />
                                </div>
                            </div>
                        </template>

                        <div class="flex flex-col gap-3">
                            <span :class="section">{{ $t('Roles') }}</span>
                            <div
                                class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2"
                            >
                                <div class="flex min-w-0 flex-col gap-0.5">
                                    <span class="text-[13px]/5">{{
                                        $t('Default role')
                                    }}</span>
                                    <span :class="hint">{{
                                        $t(
                                            'For people joining through it whose groups don’t map to a role.',
                                        )
                                    }}</span>
                                </div>
                                <div class="w-full sm:w-44">
                                    <PickerMenu
                                        id="sso-default-role"
                                        v-model="form.default_role"
                                        :options="roleOptions"
                                    />
                                </div>
                                <InputError
                                    class="w-full"
                                    :message="errors.default_role"
                                />
                            </div>
                            <div class="flex items-start justify-between gap-6">
                                <div class="flex min-w-0 flex-col gap-0.5">
                                    <span class="text-[13px]/5">{{
                                        $t('Keep roles in sync with groups')
                                    }}</span>
                                    <span :class="hint">{{
                                        $t(
                                            'Each sign-in through it sets the member’s role from their groups, or the default role. Off, roles are only set when people first join. The owner never changes.',
                                        )
                                    }}</span>
                                </div>
                                <ToggleSwitch
                                    v-model="form.sync_roles"
                                    :label="
                                        $t('Keep roles in sync with groups')
                                    "
                                />
                            </div>
                        </div>

                        <div
                            v-if="connection.members"
                            class="flex flex-col gap-2"
                        >
                            <span :class="section">{{ $t('People') }}</span>
                            <SsoLinkedPeople :connection="connection" />
                        </div>

                        <div
                            class="flex items-center justify-between gap-2 border-t border-(--ds-divider) pt-4"
                        >
                            <AppButton variant="quiet" @click="remove">
                                {{ $t('Remove') }}
                            </AppButton>
                            <div class="flex gap-2">
                                <AppButton
                                    variant="quiet"
                                    @click="open = false"
                                >
                                    {{ $t('Close') }}
                                </AppButton>
                                <AppButton
                                    variant="primary"
                                    type="submit"
                                    :disabled="saving"
                                >
                                    {{ $t('Save') }}
                                </AppButton>
                            </div>
                        </div>
                    </form>
                </Transition>
            </MorphHeight>
        </DialogContent>
    </Dialog>
</template>
