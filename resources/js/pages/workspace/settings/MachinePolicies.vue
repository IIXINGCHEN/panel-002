<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ArrowDown, ArrowUp, Plus, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PolicySends from '@/components/machines/PolicySends.vue';
import PolicySwitches from '@/components/machines/PolicySwitches.vue';
import TagChip from '@/components/tags/TagChip.vue';
import type { Tag } from '@/components/tags/tags';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SelectMenu } from '@/components/ui/select';
import AppButton from '@/components/workspace/AppButton.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import TickBox from '@/components/workspace/TickBox.vue';
import Tile from '@/components/workspace/Tile.vue';
import {
    fieldLabel,
    policyBaseline,
    policySettings,
    policySummary,
} from '@/lib/machinePolicies';
import type {
    MachinePolicy,
    PolicyRule,
    PolicySettings,
} from '@/lib/machinePolicies';
import { onWorkspace } from '@/lib/workspaceRoute';
import settingsRoutes from '@/routes/workspace/settings';
import machinePoliciesRoutes from '@/routes/workspace/settings/machine-policies';
import type { Workspace } from '@/types';

type Row = MachinePolicy & {
    machines: number;
    pending: number;
    updatable: number;
    outdated: string[];
};

const props = defineProps<{
    workspace: Workspace;
    canManage: boolean;
    defaultPolicyId: number;
    policies: Row[];
    metadata: {
        providers: string[];
        regions: string[];
        tiers: string[];
    };
    tags: Tag[];
    releases: string[];
    since: string;
}>();

const base = computed(
    () => onWorkspace(settingsRoutes.machinePolicies(props.workspace.slug)).url,
);

const open = ref(false);
const editing = ref<Row | null>(null);
const name = ref('');
const settings = ref<PolicySettings>({ ...policyBaseline });
const clearLogs = ref(false);
const saving = ref(false);
const errors = ref<Record<string, string>>({});
const rules = ref<PolicyRule[]>([]);
const protectedServices = ref('');

const logsGoingOff = computed(
    () => editing.value !== null && editing.value.logs && !settings.value.logs,
);
const maskingGoingOn = computed(
    () =>
        editing.value !== null &&
        settings.value.logs &&
        editing.value.log_ip_masking === 'off' &&
        settings.value.log_ip_masking !== 'off',
);
const offerClear = computed(
    () =>
        (editing.value?.machines ?? 0) > 0 &&
        (logsGoingOff.value || maskingGoingOn.value),
);

function newPolicy(): void {
    editing.value = null;
    name.value = '';
    const start = props.policies.find((p) => p.id === props.defaultPolicyId);
    settings.value = start ? policySettings(start) : { ...policyBaseline };
    rules.value = [];
    protectedServices.value = '';
    clearLogs.value = false;
    errors.value = {};
    open.value = true;
}

function edit(policy: Row): void {
    editing.value = policy;
    name.value = policy.name;
    settings.value = policySettings(policy);
    rules.value = (policy.appliesTo ?? []).map((rule) => ({ ...rule }));
    protectedServices.value = (policy.protectedServices ?? []).join(', ');
    clearLogs.value = false;
    errors.value = {};
    open.value = true;
}

const requestOptions = {
    preserveScroll: true,
    preserveState: true,
    onStart: () => (saving.value = true),
    onFinish: () => (saving.value = false),
    onError: (bag: Record<string, string>) => (errors.value = bag),
    onSuccess: () => (open.value = false),
};

function save(): void {
    const payload = {
        name: name.value.trim(),
        ...settings.value,
        applies_to: rules.value.filter((rule) => rule.value.trim() !== ''),
        clear_logs: offerClear.value && clearLogs.value,
        protected_services: protectedServices.value
            .split(/[\s,]+/)
            .map((unit) => unit.trim())
            .filter(Boolean),
    };
    if (editing.value) {
        router.put(
            `${base.value}/${editing.value.id}`,
            payload,
            requestOptions,
        );
    } else {
        router.post(base.value, payload, requestOptions);
    }
}

const ruleFieldOptions = computed(() =>
    ['provider', 'region', 'tier', 'tag'].map((field) => ({
        value: field,
        label: fieldLabel(field),
    })),
);
const tagOptions = computed(() =>
    props.tags.map((tag) => ({ value: String(tag.id), label: tag.name })),
);

function valuesFor(field: string): string[] {
    if (field === 'provider') return props.metadata.providers;
    if (field === 'region') return props.metadata.regions;
    if (field === 'tier') return props.metadata.tiers;

    return [];
}

function tagFor(value: string): Tag | undefined {
    return props.tags.find(
        (tag) => String(tag.id) === value || tag.name === value,
    );
}

function setField(rule: PolicyRule, field: string): void {
    if (rule.field === field) return;
    rule.field = field;
    rule.value = '';
}

function addRule(): void {
    rules.value = [
        ...rules.value,
        props.tags.length
            ? { field: 'tag', value: '' }
            : { field: 'tier', value: '' },
    ];
}

function detailRules(policy: Row): PolicyRule[] {
    return (policy.appliesTo ?? []).filter((rule) => rule.field !== 'tag');
}

function tagRules(policy: Row): Tag[] {
    return (policy.appliesTo ?? [])
        .filter((rule) => rule.field === 'tag')
        .map((rule) => tagFor(rule.value))
        .filter((tag): tag is Tag => tag !== undefined);
}

function rulesText(policy: Row): string {
    return detailRules(policy)
        .map((rule) => `${fieldLabel(rule.field)}: ${rule.value}`)
        .join(', ');
}

const ordered = computed(() =>
    props.policies.filter((policy) => !policy.isDefault),
);
const reordering = ref(false);

function move(policy: Row, by: -1 | 1): void {
    const ids = ordered.value.map((p) => p.id);
    const from = ids.indexOf(policy.id);
    const to = from + by;
    if (from < 0 || to < 0 || to >= ids.length) return;
    [ids[from], ids[to]] = [ids[to], ids[from]];
    router.post(
        onWorkspace(machinePoliciesRoutes.reorder(props.workspace.slug)).url,
        { policies: ids },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (reordering.value = true),
            onFinish: () => (reordering.value = false),
            onError: (bag) => (errors.value = bag),
        },
    );
}

function installUpdates(policy: Row): void {
    router.post(
        `${base.value}/${policy.id}/install-updates`,
        {},
        { preserveScroll: true, onError: (bag) => (errors.value = bag) },
    );
}

function makeDefault(policy: Row): void {
    router.post(`${base.value}/${policy.id}/default`, {}, requestOptions);
}

function remove(policy: Row): void {
    router.delete(`${base.value}/${policy.id}`, requestOptions);
}

const outdated = computed(() => [
    ...new Set(props.policies.flatMap((policy) => policy.outdated)),
]);

/** The first few by name: a big workspace can have hundreds waiting. */
const outdatedNames = computed(() => {
    const [first, second, ...rest] = outdated.value;

    return rest.length > 1
        ? trans(':first, :second and :count more', {
              first,
              second,
              count: String(rest.length),
          })
        : outdated.value.join(', ');
});

function followers(policy: Row): string {
    if (policy.machines === 0) return trans('No machines');

    return policy.machines === 1
        ? trans('1 machine')
        : trans(':count machines', { count: String(policy.machines) });
}

const th = 'px-3 py-2.5 text-left text-[12px]/4 font-medium';
const labelClass = 'text-[13px]/5 font-medium text-(--ds-text-muted)';
</script>

<template>
    <Head :title="$t('Machine policies')" />

    <div class="flex flex-col">
        <Tile
            :title="$t('Machine policies')"
            guide="/guides/machine-policies"
            :guide-label="$t('What’s a policy?')"
            :description="
                $t(
                    'Choose what your machines look for, collect and send. A machine follows its own policy, else the first policy whose rules match it, else the default.',
                )
            "
            icon="machines-fill"
            :padded="false"
        >
            <template v-if="canManage" #actions>
                <AppButton size="sm" @click="newPolicy">
                    <Plus class="size-3.5" :stroke-width="2" />
                    {{ $t('New policy') }}
                </AppButton>
            </template>

            <div class="overflow-x-auto">
                <table class="w-full text-[13px]/5 sm:min-w-[640px]">
                    <thead>
                        <tr class="text-(--ds-text-muted)">
                            <th :class="[th, 'pl-5']">{{ $t('Name') }}</th>
                            <th :class="th">{{ $t('What it does') }}</th>
                            <th :class="[th, 'max-sm:hidden']">
                                {{ $t('Followed by') }}
                            </th>
                            <th :class="[th, 'pr-5']" />
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="policy in policies"
                            :key="policy.id"
                            class="border-t border-(--ds-divider) align-top"
                        >
                            <td class="px-3 py-3 pl-5">
                                <span class="flex items-center gap-2">
                                    <span class="font-medium">{{
                                        policy.name
                                    }}</span>
                                    <span
                                        v-if="policy.isDefault"
                                        class="rounded-full bg-(--ds-blue-bg) px-1.75 py-px text-[11px]/4 font-medium text-(--ds-blue) ring-1 ring-(--ds-blue-border)"
                                        >{{ $t('Default') }}</span
                                    >
                                </span>
                            </td>
                            <td class="px-3 py-3 text-(--ds-text-secondary)">
                                <span class="flex flex-col">
                                    <span>{{ policySummary(policy) }}</span>
                                    <span
                                        v-if="policy.appliesTo?.length"
                                        class="flex flex-wrap items-center gap-1 text-[12px]/4 text-(--ds-text-muted)"
                                    >
                                        <span>{{ $t('Applies to') }}</span>
                                        <span
                                            v-if="detailRules(policy).length"
                                            >{{ rulesText(policy) }}</span
                                        >
                                        <TagChip
                                            v-for="tag in tagRules(policy)"
                                            :key="tag.id"
                                            :name="tag.name"
                                            :color="tag.color"
                                            size="sm"
                                        />
                                    </span>
                                </span>
                            </td>
                            <td
                                class="px-3 py-3 text-(--ds-text-secondary) max-sm:hidden"
                            >
                                <span class="flex flex-col">
                                    <span>{{ followers(policy) }}</span>
                                    <span
                                        v-if="policy.pending"
                                        class="text-[12px]/4 text-(--ds-amber)"
                                    >
                                        {{
                                            $t(
                                                ':count offline, sent when they reconnect',
                                                {
                                                    count: String(
                                                        policy.pending,
                                                    ),
                                                },
                                            )
                                        }}
                                    </span>
                                </span>
                            </td>
                            <td class="px-3 py-2.5 pr-5 text-right">
                                <span class="inline-flex items-center gap-2">
                                    <AppButton
                                        v-if="canManage && policy.updatable"
                                        size="sm"
                                        @click="installUpdates(policy)"
                                    >
                                        {{
                                            policy.updatable === 1
                                                ? $t('Update 1 machine')
                                                : $t('Update :count machines', {
                                                      count: String(
                                                          policy.updatable,
                                                      ),
                                                  })
                                        }}
                                    </AppButton>
                                    <template
                                        v-if="
                                            canManage &&
                                            !policy.isDefault &&
                                            ordered.length > 1
                                        "
                                    >
                                        <AppButton
                                            size="sm"
                                            variant="quiet"
                                            :aria-label="$t('Move up')"
                                            :title="$t('Move up')"
                                            :disabled="
                                                reordering ||
                                                ordered[0]?.id === policy.id
                                            "
                                            @click="move(policy, -1)"
                                        >
                                            <ArrowUp class="size-3.5" />
                                        </AppButton>
                                        <AppButton
                                            size="sm"
                                            variant="quiet"
                                            :aria-label="$t('Move down')"
                                            :title="$t('Move down')"
                                            :disabled="
                                                reordering ||
                                                ordered[ordered.length - 1]
                                                    ?.id === policy.id
                                            "
                                            @click="move(policy, 1)"
                                        >
                                            <ArrowDown class="size-3.5" />
                                        </AppButton>
                                    </template>
                                    <AppButton
                                        v-if="canManage"
                                        size="sm"
                                        @click="edit(policy)"
                                    >
                                        {{ $t('Edit') }}
                                    </AppButton>
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p
                class="border-t border-(--ds-divider) px-5 py-3 text-[12.5px]/4.5 text-(--ds-text-muted)"
            >
                {{
                    $t(
                        'When a machine matches more than one policy, it follows the first.',
                    )
                }}
                {{
                    $t(
                        'Health (CPU, memory, disk and network) is always sent: it’s how ServerOS knows a machine is up. Give a machine its own policy in its settings, or give a policy rules to match its tags.',
                    )
                }}
            </p>
        </Tile>

        <InputError v-if="!open" :message="errors.update" />

        <p
            v-if="outdated.length"
            class="rounded-[10px] border border-(--ds-amber-border) bg-(--ds-amber-bg) px-3.5 py-3 text-[13px]/5 text-(--ds-amber-strong)"
        >
            {{
                $t(
                    ':names run a daemon older than :version, so they can’t turn discovery or logs off at the source, or wait for update approval, yet. They update themselves. Logs a policy turns off are still dropped as they arrive.',
                    { names: outdatedNames, version: since },
                )
            }}
        </p>
    </div>

    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 overflow-hidden p-0 font-ui text-foreground sm:max-w-4xl"
        >
            <form class="flex min-w-0 flex-col" @submit.prevent="save">
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">
                        {{ editing ? $t('Edit policy') : $t('New policy') }}
                    </DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            editing && editing.machines > 0
                                ? $t(
                                      'Saving sends it to the :count machines that follow it. Offline ones get it when they reconnect.',
                                      { count: String(editing.machines) },
                                  )
                                : $t(
                                      'Give it to machines in their settings, match them by tag below, or pick it when you connect one.',
                                  )
                        }}
                    </DialogDescription>
                </div>

                <div
                    class="grid max-h-[70svh] gap-5 overflow-y-auto p-5 lg:grid-cols-[minmax(0,1fr)_300px]"
                >
                    <div class="flex min-w-0 flex-col gap-4">
                        <div class="flex flex-col gap-1.5">
                            <label for="policy-name" :class="labelClass">
                                {{ $t('Name') }}
                            </label>
                            <Input
                                id="policy-name"
                                v-model="name"
                                maxlength="60"
                                :placeholder="$t('Customer servers')"
                                autocomplete="off"
                                required
                            />
                            <InputError :message="errors.name" />
                        </div>

                        <PolicySwitches
                            v-model="settings"
                            :releases="releases"
                        />
                        <InputError :message="errors.pinned_version" />

                        <div class="flex flex-col gap-1.5">
                            <label for="policy-protected" :class="labelClass">
                                {{ $t('Protected services') }}
                            </label>
                            <Input
                                id="policy-protected"
                                v-model="protectedServices"
                                placeholder="postgresql.service, docker.service"
                                autocomplete="off"
                                class="font-ui-mono"
                            />
                            <span
                                class="text-[13px]/4.5 text-(--ds-text-muted)"
                            >
                                {{
                                    $t(
                                        'Scheduled installs and rollouts leave out updates that may restart these. People can still install them by hand.',
                                    )
                                }}
                            </span>
                            <InputError
                                :message="
                                    errors.protected_services ??
                                    Object.entries(errors).find(([key]) =>
                                        key.startsWith('protected_services.'),
                                    )?.[1]
                                "
                            />
                        </div>

                        <div
                            v-if="!editing?.isDefault"
                            class="flex flex-col gap-2 rounded-[10px] border border-(--ds-border) px-3.5 py-3"
                        >
                            <div class="flex flex-col">
                                <span class="text-[14px]/5 font-medium">{{
                                    $t('Applies to')
                                }}</span>
                                <span
                                    class="text-[13px]/4.5 text-(--ds-text-muted)"
                                >
                                    {{
                                        $t(
                                            'Machines with any of these details follow it, unless they picked a policy themselves.',
                                        )
                                    }}
                                </span>
                            </div>
                            <div
                                v-for="(rule, index) in rules"
                                :key="index"
                                class="flex items-center gap-2"
                            >
                                <SelectMenu
                                    :model-value="rule.field"
                                    :options="ruleFieldOptions"
                                    class="ds-raised-button h-8 w-36 shrink-0 text-[13px]"
                                    :aria-label="$t('Detail')"
                                    @update:model-value="
                                        setField(rule, String($event))
                                    "
                                />
                                <span
                                    class="text-[13px] text-(--ds-text-muted)"
                                    >{{
                                        rule.field === 'tag'
                                            ? $t('has')
                                            : $t('is')
                                    }}</span
                                >
                                <template v-if="rule.field === 'tag'">
                                    <SelectMenu
                                        v-model="rule.value"
                                        :options="tagOptions"
                                        :placeholder="
                                            tags.length
                                                ? $t('Pick a tag')
                                                : $t('No tags yet')
                                        "
                                        :disabled="!tags.length"
                                        class="ds-raised-button h-8 min-w-0 grow text-[13px]"
                                        :aria-label="$t('Tag')"
                                    />
                                    <TagChip
                                        v-if="tagFor(rule.value)"
                                        :name="tagFor(rule.value)!.name"
                                        :color="tagFor(rule.value)!.color"
                                        size="sm"
                                        class="max-sm:hidden"
                                    />
                                </template>
                                <Input
                                    v-else
                                    v-model="rule.value"
                                    class="h-8 grow"
                                    :list="`policy-rule-values-${index}`"
                                    :placeholder="$t('performance')"
                                    :aria-label="$t('Value')"
                                />
                                <datalist
                                    v-if="rule.field !== 'tag'"
                                    :id="`policy-rule-values-${index}`"
                                >
                                    <option
                                        v-for="value in valuesFor(rule.field)"
                                        :key="value"
                                        :value="value"
                                    />
                                </datalist>
                                <AppButton
                                    size="sm"
                                    variant="quiet"
                                    :aria-label="$t('Remove')"
                                    @click="rules.splice(index, 1)"
                                >
                                    <X class="size-3.5" />
                                </AppButton>
                            </div>
                            <div>
                                <AppButton size="sm" @click="addRule">
                                    <Plus class="size-3.5" :stroke-width="2" />
                                    {{ $t('Add a rule') }}
                                </AppButton>
                            </div>
                            <InputError
                                :message="
                                    Object.entries(errors).find(([key]) =>
                                        key.startsWith('applies_to'),
                                    )?.[1]
                                "
                            />
                        </div>

                        <label
                            v-if="offerClear"
                            class="flex cursor-pointer items-start gap-2.5 rounded-[10px] border border-(--ds-border) bg-(--ds-subtle) px-3.5 py-3"
                        >
                            <TickBox v-model="clearLogs" class="mt-0.5" />
                            <span class="flex flex-col">
                                <span class="text-[13.5px]/5 font-medium">
                                    {{
                                        maskingGoingOn
                                            ? $t(
                                                  'Also delete the logs they sent with full IP addresses',
                                              )
                                            : $t(
                                                  'Also delete the logs they already sent',
                                              )
                                    }}
                                </span>
                                <span
                                    class="text-[12.5px]/4.5 text-(--ds-text-muted)"
                                >
                                    {{
                                        $t(
                                            'From the :count machines that follow this policy. This can’t be undone.',
                                            {
                                                count: String(
                                                    editing?.machines ?? 0,
                                                ),
                                            },
                                        )
                                    }}
                                </span>
                            </span>
                        </label>
                        <InputError :message="errors.policy" />
                    </div>

                    <div class="flex flex-col gap-2">
                        <span :class="labelClass">{{
                            $t('What its servers send')
                        }}</span>
                        <PolicySends :settings="settings" />
                    </div>
                </div>

                <div
                    class="flex flex-wrap items-center gap-2 border-t border-(--ds-border) px-4 py-3"
                >
                    <template v-if="editing && !editing.isDefault">
                        <AppButton
                            size="sm"
                            variant="quiet"
                            class="text-(--ds-red)"
                            :disabled="saving"
                            @click="remove(editing)"
                        >
                            {{ $t('Delete') }}
                        </AppButton>
                        <AppButton
                            size="sm"
                            variant="quiet"
                            :disabled="saving"
                            @click="makeDefault(editing)"
                        >
                            {{ $t('Make default') }}
                        </AppButton>
                    </template>
                    <span class="grow" />
                    <AppButton size="sm" variant="quiet" @click="open = false">
                        {{ $t('Cancel') }}
                    </AppButton>
                    <SubmitButton
                        :label="editing ? $t('Save') : $t('Create policy')"
                        :busy-label="$t('Saving…')"
                        :processing="saving"
                        :disabled="name.trim() === ''"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
