<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Check, Copy, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import { select as selectClass } from '@/components/deploy/styles';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { SelectMenu } from '@/components/ui/select';
import type { SelectMenuGroup } from '@/components/ui/select';
import { onWorkspace } from '@/lib/workspaceRoute';
import { toast } from '@/lib/toast';
import serverlessRoutes from '@/routes/workspace/serverless';
import { ago, bare, copyText, firstError, providerName } from './serverless';
import type {
    DnsRecord,
    Domain,
    DomainDns,
    ServerlessApp,
    ZoneChoices,
} from './serverless';

const props = defineProps<{
    workspaceSlug: string;
    app: ServerlessApp;
    domains: Domain[];
    canManage: boolean;
    now: number;
    /** Undefined until asked for: listing them calls Cloudflare. */
    zones?: ZoneChoices | null;
}>();

const form = useForm({ hostname: '' });
const checking = ref<number | null>(null);
const removing = ref<Domain | null>(null);
const removeBusy = ref(false);
const copied = ref<string | null>(null);

const args = (domain?: Domain) => ({
    workspace: props.workspaceSlug,
    app: props.app.id,
    ...(domain ? { domain: domain.id } : {}),
});

// The domains in the connected Cloudflare account, to pick from. A full reload leaves optional
// props out, so the list is kept here once it's come.
const zoneChoices = ref<ZoneChoices | null | undefined>(props.zones);
watch(
    () => props.zones,
    (value) => {
        if (value !== undefined) zoneChoices.value = value;
    },
);
onMounted(() => {
    if (props.canManage && zoneChoices.value === undefined) {
        // Async, so the page's own refreshes don't cancel it.
        router.reload({ only: ['zones'], async: true });
    }
});

const zoneList = computed(() => zoneChoices.value?.zones ?? []);
const zonesLoading = computed(() => zoneChoices.value === undefined);
const OTHER = '\u0000other';

// Pick one of the zones (with a subdomain in front, or none for the zone itself), or type any name.
// A Worker's zones are always on Cloudflare, so its picker shows while they load.
const picked = ref<'zone' | 'other' | null>(null);
const mode = computed<'zone' | 'other'>(
    () =>
        picked.value ??
        (zoneList.value.length ||
        (zonesLoading.value && props.app.provider === 'cloudflare')
            ? 'zone'
            : 'other'),
);
const sub = ref('');
const zone = ref('');
watch(
    zoneList,
    (list) => {
        if (!list.some((z) => z.name === zone.value)) {
            zone.value = list[0]?.name ?? '';
        }
    },
    { immediate: true },
);

const zoneOptions = computed<SelectMenuGroup<string>[]>(() => {
    const accounts = [...new Set(zoneList.value.map((z) => z.account))];

    return [
        ...accounts.map((account) => ({
            label: account,
            options: zoneList.value
                .filter((z) => z.account === account)
                .map((z) => ({ value: z.name, label: z.name })),
        })),
        {
            label: trans('Not listed'),
            options: [{ value: OTHER, label: trans('Another domain…') }],
        },
    ];
});

const zoneHost = computed(() => {
    const label = sub.value
        .trim()
        .toLowerCase()
        .replace(/^\.+|\.+$/g, '');

    return label && zone.value ? `${label}.${zone.value}` : zone.value;
});

const otherInput = ref<HTMLInputElement | null>(null);

function pickZone(value: string): void {
    if (value !== OTHER) {
        zone.value = value;

        return;
    }
    picked.value = 'other';
    form.clearErrors();
    form.hostname = sub.value.trim() ? `${sub.value.trim()}.` : '';
    void nextTick(() => otherInput.value?.focus());
}

/** Once they start typing a name, a list that arrives late doesn't take the field away. */
function keepTyping(): void {
    picked.value ??= 'other';
}

function backToZones(): void {
    picked.value = 'zone';
    form.clearErrors();
}

const canAdd = computed(() =>
    mode.value === 'zone' ? zoneHost.value !== '' : form.hostname.trim() !== '',
);

function add(): void {
    const typed = mode.value === 'zone' ? zoneHost.value : form.hostname;
    form.transform(() => ({
        hostname: typed
            .trim()
            .replace(/^https?:\/\//i, '')
            .replace(/\/.*$/, ''),
    })).post(onWorkspace(serverlessRoutes.domains.store(args())).url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            sub.value = '';
        },
    });
}

function check(domain: Domain): void {
    checking.value = domain.id;
    router.post(
        onWorkspace(
            serverlessRoutes.domains.check({ ...args(), domain: domain.id }),
        ).url,
        {},
        {
            preserveScroll: true,
            only: ['domains'],
            onError: (errors) => {
                const message = firstError(errors);
                if (message) toast.error(message);
            },
            onFinish: () => (checking.value = null),
        },
    );
}

function remove(): void {
    const domain = removing.value;
    if (!domain) return;
    removeBusy.value = true;
    router.delete(
        onWorkspace(
            serverlessRoutes.domains.destroy({ ...args(), domain: domain.id }),
        ).url,
        {
            preserveScroll: true,
            onError: (errors) => {
                const message = firstError(errors);
                if (message) toast.error(message);
            },
            onFinish: () => {
                removeBusy.value = false;
                removing.value = null;
            },
        },
    );
}

function copy(text: string): void {
    copyText(
        text,
        (value) => (copied.value = value),
        () => toast.error(trans('Couldn’t copy; select it and copy by hand.')),
    );
}

function badge(domain: Domain): { status: DashStatus; label: string } {
    switch (domain.state) {
        case 'active':
            return { status: 'live', label: trans('Active') };
        case 'failed':
            return { status: 'down', label: trans('Failed') };
        default:
            return { status: 'pending', label: trans('Waiting for DNS') };
    }
}

/** What ServerOS did about a record in Cloudflare, if its name is in a connected zone. */
function dnsFor(domain: Domain, record: DnsRecord): DomainDns | null {
    return (
        domain.dns.find(
            (entry) =>
                entry.type === record.type &&
                entry.name === record.name.toLowerCase(),
        ) ?? null
    );
}

/** The zone ServerOS put every one of a domain's records in, when it did. */
function allInCloudflare(domain: Domain): string | null {
    const entries = domain.records.map((record) => dnsFor(domain, record));

    return entries.length && entries.every((entry) => entry?.status === 'set')
        ? (entries[0]?.zone ?? null)
        : null;
}

function purpose(record: DnsRecord): string {
    if (record.purpose === 'validation') {
        return trans(
            'Validation: proves you own the name, for the HTTPS certificate. Keep it there, so the certificate renews.',
        );
    }
    if (record.purpose === 'traffic') {
        return trans('Traffic: points the name at the app.');
    }

    return record.purpose;
}
</script>

<template>
    <div class="flex flex-col gap-3">
        <DashTray
            icon="globe-fill"
            :title="$t('Custom domains')"
            panel-class="px-0 py-0"
        >
            <template #meta>
                <span class="text-fg-tertiary">{{
                    app.provider === 'cloudflare'
                        ? $t('Live as soon as they’re added')
                        : $t('HTTPS from ACM, once the DNS checks out')
                }}</span>
            </template>

            <div
                v-if="app.url"
                class="flex min-h-11 items-center gap-3 border-b-[0.5px] border-edge-tabs px-[18px] py-2"
            >
                <FilledIcon name="globe" class="shrink-0 text-fg-muted" />
                <a
                    :href="app.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="min-w-0 truncate text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary hover:underline hover:underline-offset-4"
                    >{{ bare(app.url) }}</a
                >
                <span class="shrink-0 text-[12px]/4 text-fg-muted">{{
                    $t(':provider address', {
                        provider: providerName(app.provider),
                    })
                }}</span>
            </div>

            <ul v-if="domains.length">
                <li
                    v-for="domain in domains"
                    :key="domain.id"
                    class="flex flex-col gap-3 border-b-[0.5px] border-edge-tabs px-[18px] py-3 last:border-b-0"
                >
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <a
                            v-if="domain.state === 'active'"
                            :href="`https://${domain.hostname}`"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="min-w-0 truncate text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary hover:underline hover:underline-offset-4"
                            >{{ domain.hostname }}</a
                        >
                        <span
                            v-else
                            class="min-w-0 truncate text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                            >{{ domain.hostname }}</span
                        >
                        <StatusBadge v-bind="badge(domain)" />
                        <span
                            v-if="domain.checkedAt && domain.state !== 'active'"
                            class="text-[12px]/4 text-fg-muted"
                            >{{
                                $t('Checked :time', {
                                    time: ago(domain.checkedAt, now),
                                })
                            }}</span
                        >
                        <span class="flex-1" />
                        <span v-if="canManage" class="flex shrink-0 gap-2">
                            <DashButton
                                v-if="domain.state !== 'active'"
                                size="sm"
                                :label="$t('Check now')"
                                :loading="checking === domain.id"
                                :disabled="checking !== null"
                                @click="check(domain)"
                            />
                            <DashButton
                                size="sm"
                                :label="$t('Remove')"
                                @click="removing = domain"
                            />
                        </span>
                    </div>

                    <p
                        v-if="domain.error"
                        class="text-[12.5px]/[18px] text-status-down"
                        role="alert"
                    >
                        {{ domain.error }}
                    </p>

                    <div
                        v-if="
                            domain.records.length && domain.state !== 'active'
                        "
                        class="flex flex-col gap-2"
                    >
                        <p class="text-[12.5px]/[18px] text-fg-tertiary">
                            {{
                                allInCloudflare(domain)
                                    ? $t(
                                          'ServerOS put these in :zone on Cloudflare. ACM checks them, which can take a few minutes.',
                                          {
                                              zone:
                                                  allInCloudflare(domain) ?? '',
                                          },
                                      )
                                    : $t(
                                          'Add these where the domain’s DNS is managed. ServerOS checks every few minutes.',
                                      )
                            }}
                        </p>
                        <div
                            v-for="record in domain.records"
                            :key="`${record.type}-${record.name}`"
                            class="overflow-hidden rounded-[8px] border-[0.5px] border-edge-tray-panel bg-surface-well"
                        >
                            <div
                                class="flex items-start gap-2 border-b-[0.5px] border-edge-tray-panel px-3 py-2"
                            >
                                <span
                                    class="shrink-0 rounded-[4px] bg-surface-raised px-1.5 font-ui-mono text-[11px]/[18px] font-medium text-fg-primary"
                                    >{{ record.type }}</span
                                >
                                <span
                                    class="min-w-0 flex-1 text-[12px]/[18px] text-fg-tertiary"
                                    >{{ purpose(record) }}</span
                                >
                                <span
                                    v-if="
                                        dnsFor(domain, record)?.status === 'set'
                                    "
                                    class="flex shrink-0 items-center gap-1 text-[11.5px]/[18px] text-status-live"
                                >
                                    <Check
                                        class="size-3"
                                        :stroke-width="2.25"
                                    />
                                    {{ $t('In Cloudflare') }}
                                </span>
                            </div>
                            <p
                                v-if="dnsFor(domain, record)?.error"
                                class="border-b-[0.5px] border-edge-tray-panel px-3 py-2 text-[12px]/[18px] text-status-down"
                                role="alert"
                            >
                                {{ dnsFor(domain, record)?.error }}
                            </p>
                            <dl
                                class="grid grid-cols-[52px_minmax(0,1fr)] text-[12px]/5"
                            >
                                <template
                                    v-for="part in [
                                        {
                                            label: $t('Name'),
                                            value: record.name,
                                        },
                                        {
                                            label: $t('Value'),
                                            value: record.value,
                                        },
                                    ]"
                                    :key="part.label"
                                >
                                    <dt class="px-3 py-1.5 text-fg-muted">
                                        {{ part.label }}
                                    </dt>
                                    <dd class="min-w-0 py-1 pr-1.5">
                                        <button
                                            type="button"
                                            class="group flex w-full cursor-pointer items-start gap-2 rounded-[5px] px-1.5 py-0.5 text-left font-ui-mono break-all text-fg-primary hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                            :title="$t('Copy')"
                                            @click="copy(part.value)"
                                        >
                                            <span class="min-w-0 flex-1">{{
                                                part.value
                                            }}</span>
                                            <component
                                                :is="
                                                    copied === part.value
                                                        ? Check
                                                        : Copy
                                                "
                                                class="mt-1 size-3 shrink-0 text-fg-faint group-hover:text-fg-secondary"
                                                :stroke-width="1.75"
                                            />
                                        </button>
                                    </dd>
                                </template>
                            </dl>
                        </div>
                    </div>
                </li>
            </ul>
            <p v-else class="px-[18px] py-6 text-[13px]/5 text-fg-muted">
                {{ $t('No custom domains yet.') }}
            </p>

            <form
                v-if="canManage"
                class="flex flex-col gap-1.5 border-t-[0.5px] border-edge-tabs px-[18px] py-3"
                @submit.prevent="add"
            >
                <div
                    v-if="mode === 'zone'"
                    class="flex flex-wrap items-center gap-2"
                >
                    <div
                        class="flex max-w-full min-w-48 grow basis-72 items-center gap-1.5"
                    >
                        <div class="dash-field w-32 shrink-0">
                            <input
                                v-model="sub"
                                type="text"
                                autocomplete="off"
                                spellcheck="false"
                                :aria-label="$t('Subdomain')"
                                placeholder="www"
                                class="text-right font-ui-mono text-[12.5px]"
                            />
                        </div>
                        <span
                            class="shrink-0 font-ui-mono text-[13px] text-fg-muted"
                            aria-hidden="true"
                            >.</span
                        >
                        <SelectMenu
                            :model-value="zonesLoading ? null : zone"
                            :options="zoneOptions"
                            :disabled="zonesLoading"
                            :placeholder="$t('Loading your domains…')"
                            :aria-label="$t('Domain')"
                            :class="[
                                selectClass,
                                'min-w-0 flex-1 font-ui-mono text-[12.5px]',
                            ]"
                            @update:model-value="pickZone"
                        />
                    </div>
                    <DashButton
                        type="submit"
                        :icon="Plus"
                        :label="$t('Add')"
                        :loading="form.processing"
                        :disabled="!canAdd"
                    />
                </div>
                <div v-else class="flex flex-wrap items-center gap-2">
                    <div class="dash-field max-w-full min-w-48 grow basis-64">
                        <input
                            ref="otherInput"
                            v-model="form.hostname"
                            type="text"
                            inputmode="url"
                            autocomplete="off"
                            spellcheck="false"
                            :aria-label="$t('Domain')"
                            :placeholder="$t('www.example.com')"
                            class="font-ui-mono text-[12.5px]"
                            @input="keepTyping"
                        />
                    </div>
                    <DashButton
                        type="submit"
                        :icon="Plus"
                        :label="$t('Add')"
                        :loading="form.processing"
                        :disabled="!canAdd"
                    />
                </div>
                <p
                    v-if="form.errors.hostname"
                    class="text-[12px]/4 text-status-down"
                    role="alert"
                >
                    {{ form.errors.hostname }}
                </p>
                <p v-else class="text-[12px]/4 text-fg-muted">
                    <template v-if="mode === 'zone' && zoneHost">
                        {{
                            app.provider === 'cloudflare'
                                ? $t(
                                      'Adds :host. Cloudflare makes its DNS record and looks after its certificate.',
                                      { host: zoneHost },
                                  )
                                : $t(
                                      'Adds :host. ServerOS asks ACM for its certificate and puts its DNS records in Cloudflare.',
                                      { host: zoneHost },
                                  )
                        }}
                    </template>
                    <template v-else-if="mode === 'zone'">
                        {{
                            $t(
                                'Your domains on Cloudflare. Leave the first box empty for the domain itself.',
                            )
                        }}
                    </template>
                    <template v-else>
                        {{
                            app.provider === 'cloudflare'
                                ? $t(
                                      'It has to be in a zone on the same Cloudflare account. Cloudflare looks after its certificate.',
                                  )
                                : $t(
                                      'ServerOS asks ACM for its certificate and shows the DNS records to add.',
                                  )
                        }}
                        <template v-if="zoneChoices?.error && !zoneList.length">
                            {{
                                $t('Its domains couldn’t be listed: :error', {
                                    error: zoneChoices.error,
                                })
                            }}
                        </template>
                    </template>
                    <button
                        v-if="mode === 'other' && zoneList.length"
                        type="button"
                        class="cursor-pointer font-medium text-fg-secondary underline decoration-edge-control underline-offset-4 hover:text-fg-primary"
                        @click="backToZones"
                    >
                        {{ $t('Pick one of your Cloudflare domains') }}
                    </button>
                </p>
            </form>
        </DashTray>

        <Dialog
            :open="removing !== null"
            @update:open="(value) => !value && (removing = null)"
        >
            <DialogContent class="gap-0 p-0 font-ui sm:max-w-md">
                <div class="flex flex-col gap-1 p-5">
                    <DialogTitle
                        class="text-[15px]/6 font-medium text-fg-primary"
                    >
                        {{
                            $t('Take :domain off :app?', {
                                domain: removing?.hostname ?? '',
                                app: app.name,
                            })
                        }}
                    </DialogTitle>
                    <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                        {{
                            $t(
                                'It stops answering for the app straight away. DNS records you added stay where they are.',
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="dash-card-footer gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="removing = null"
                    />
                    <DashButton
                        variant="danger"
                        :label="$t('Remove domain')"
                        :loading="removeBusy"
                        @click="remove"
                    />
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>
