<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DashCheckbox from '@/components/dash/DashCheckbox.vue';
import InputError from '@/components/InputError.vue';
import type {
    SignalName,
    TelemetryDestination,
    TelemetryMachine,
    TelemetryRule,
} from '@/components/telemetry/telemetry';
import GuideButton from '@/components/docs/GuideButton.vue';
import { signalName } from '@/components/telemetry/telemetry';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import AppButton from '@/components/workspace/AppButton.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import ToggleSwitch from '@/components/workspace/ToggleSwitch.vue';
import { workspacePath } from '@/lib/workspaceRoute';

const props = defineProps<{
    destination: TelemetryDestination | null;
    machines: TelemetryMachine[];
    tags: { id: number; name: string }[];
    /** Whether this person may send the panel's own traces and logs. */
    panel: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });

/** Where each service takes OTLP and the headers it signs in with. */
const services: {
    name: string;
    endpoint: string;
    headers: { name: string; hint: string }[];
    without?: SignalName[];
}[] = [
    {
        name: 'Grafana Cloud',
        endpoint: 'https://otlp-gateway-prod-eu-west-2.grafana.net/otlp',
        headers: [{ name: 'authorization', hint: 'Basic …' }],
    },
    {
        name: 'Honeycomb',
        endpoint: 'https://api.honeycomb.io',
        headers: [{ name: 'x-honeycomb-team', hint: trans('Your API key') }],
    },
    {
        name: 'Axiom',
        endpoint: 'https://us-east-1.aws.edge.axiom.co',
        headers: [
            { name: 'authorization', hint: 'Bearer …' },
            { name: 'x-axiom-dataset', hint: trans('Your dataset’s name') },
        ],
        without: ['metrics'],
    },
    {
        name: 'New Relic',
        endpoint: 'https://otlp.nr-data.net',
        headers: [{ name: 'api-key', hint: trans('Your license key') }],
    },
    {
        name: 'SigNoz',
        endpoint: 'https://ingest.eu.signoz.cloud',
        headers: [
            {
                name: 'signoz-ingestion-key',
                hint: trans('Your ingestion key'),
            },
        ],
    },
];

const form = useForm({
    name: '',
    endpoint: '',
    headers: [] as { name: string; value: string }[],
    traces: true,
    metrics: true,
    logs: true,
    panel: false,
    rules: [] as { field: TelemetryRule['field']; value: string }[],
});
const picked = ref<string | null>(null);
const onlySome = ref(false);

const service = computed(
    () => services.find((one) => one.name === picked.value) ?? null,
);
const signals = computed<{ key: SignalName; text: string }[]>(() => [
    {
        key: 'traces',
        text: trans(
            'From apps on machines with app traces on, plus your deploys, backups and workflow runs.',
        ),
    },
    {
        key: 'metrics',
        text: trans(
            'Machines, services, sites and monitors, once a minute. Your apps’ own metrics too.',
        ),
    },
    {
        key: 'logs',
        text: trans(
            'Every line ServerOS keeps, about a minute behind. Your apps’ own logs too.',
        ),
    },
]);

watch(open, (is) => {
    if (!is) return;
    const was = props.destination;
    form.defaults({
        name: was?.name ?? '',
        endpoint: was?.endpoint ?? '',
        headers: was
            ? was.headers.map((name) => ({ name, value: '' }))
            : [{ name: '', value: '' }],
        traces: was?.traces ?? true,
        metrics: was?.metrics ?? true,
        logs: was?.logs ?? true,
        panel: was?.panel ?? false,
        rules: (was?.rules ?? []).map(({ field, value }) => ({ field, value })),
    });
    form.reset();
    form.clearErrors();
    picked.value = null;
    onlySome.value = (was?.rules.length ?? 0) > 0;
});

function pick(name: string): void {
    const chosen = services.find((one) => one.name === name);
    if (!chosen) return;
    picked.value = name;
    form.endpoint = chosen.endpoint;
    form.headers = chosen.headers.map((header) => ({
        name: header.name,
        value: '',
    }));
    for (const { key } of signals.value) {
        form[key] = !chosen.without?.includes(key);
    }
    form.clearErrors();
}

function hint(name: string): string {
    if (props.destination?.headers.includes(name.toLowerCase())) {
        return trans('Leave empty to keep it');
    }

    return (
        service.value?.headers.find((one) => one.name === name)?.hint ??
        trans('Value')
    );
}

function covers(field: 'machine' | 'tag', id: number): boolean {
    return form.rules.some(
        (rule) => rule.field === field && rule.value === String(id),
    );
}

function toggle(field: 'machine' | 'tag', id: number, on: boolean): void {
    form.rules = form.rules.filter(
        (rule) => !(rule.field === field && rule.value === String(id)),
    );
    if (on) form.rules.push({ field, value: String(id) });
}

/** Rules made through the API that this form has no box for, like a region. */
const otherRules = computed(() =>
    (props.destination?.rules ?? []).filter(
        (rule) => rule.field !== 'machine' && rule.field !== 'tag',
    ),
);

function submit(): void {
    if (onlySome.value && form.rules.length === 0) {
        form.setError('rules', trans('Pick at least one machine or tag.'));

        return;
    }
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };
    form.transform((data) => ({
        ...data,
        headers: data.headers.filter((one) => one.name.trim() !== ''),
        rules: onlySome.value ? data.rules : [],
        ...(props.panel ? {} : { panel: undefined }),
    }));
    if (props.destination) {
        form.put(
            workspacePath(`/monitors/telemetry/${props.destination.id}`),
            options,
        );
    } else {
        form.post(workspacePath('/monitors/telemetry'), options);
    }
}

function headerError(): string | undefined {
    const errors = form.errors as Record<string, string | undefined>;

    return (
        errors.headers ??
        Object.entries(errors).find(([key]) => key.startsWith('headers.'))?.[1]
    );
}

const labelClass = 'text-[13px]/5 font-medium text-(--ds-text-muted)';
const focusRing =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal max-h-[90dvh] gap-0 overflow-y-auto p-0 font-ui text-foreground sm:max-w-xl"
        >
            <form class="flex flex-col" @submit.prevent="submit">
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        destination
                            ? $t('Edit destination')
                            : $t('New destination')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                        >{{
                            $t(
                                'Any service that takes OpenTelemetry over HTTP: one of these, or your own collector.',
                            )
                        }}</DialogDescription
                    >
                    <GuideButton
                        class="mt-1.5 self-start"
                        to="/guides/traces#sending-to-your-own-service"
                        :label="$t('What do I put here?')"
                    />
                </div>

                <div class="flex flex-col gap-4 p-5">
                    <div
                        v-if="!destination"
                        class="flex flex-wrap gap-1.5"
                        role="group"
                        :aria-label="$t('Fill in for')"
                    >
                        <button
                            v-for="one in services"
                            :key="one.name"
                            type="button"
                            class="h-7 cursor-pointer rounded-full border-[0.5px] border-edge-control px-2.5 text-[12px]/4 font-medium hover:text-fg-primary"
                            :class="[
                                focusRing,
                                picked === one.name
                                    ? 'bg-surface-raised text-fg-primary'
                                    : 'bg-surface-control text-fg-secondary',
                            ]"
                            :aria-pressed="picked === one.name"
                            @click="pick(one.name)"
                        >
                            {{ one.name }}
                        </button>
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <label for="telemetry-endpoint" :class="labelClass">{{
                            $t('OTLP address')
                        }}</label>
                        <Input
                            id="telemetry-endpoint"
                            v-model="form.endpoint"
                            inputmode="url"
                            placeholder="https://otlp.example.com"
                            autocomplete="off"
                            spellcheck="false"
                            class="font-ui-mono text-[13px]"
                            required
                        />
                        <span
                            v-if="picked && !form.errors.endpoint"
                            class="text-xs/4 text-(--ds-text-muted)"
                            >{{
                                $t(
                                    'Check the region: yours may be another one.',
                                )
                            }}</span
                        >
                        <InputError :message="form.errors.endpoint" />
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <span :class="labelClass">{{ $t('Headers') }}</span>
                        <div
                            v-for="(header, i) in form.headers"
                            :key="i"
                            class="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)_32px] items-center gap-2"
                        >
                            <Input
                                v-model="header.name"
                                placeholder="x-api-key"
                                :aria-label="$t('Header name')"
                                autocomplete="off"
                                spellcheck="false"
                                class="font-ui-mono text-[13px]"
                            />
                            <Input
                                v-model="header.value"
                                type="password"
                                :placeholder="hint(header.name)"
                                :aria-label="
                                    $t('Value of :name', { name: header.name })
                                "
                                autocomplete="new-password"
                                spellcheck="false"
                                class="font-ui-mono text-[13px]"
                            />
                            <button
                                type="button"
                                class="flex size-8 cursor-pointer items-center justify-center rounded-[8px] text-fg-muted hover:bg-surface-hover hover:text-fg-primary"
                                :class="focusRing"
                                :aria-label="$t('Remove this header')"
                                @click="form.headers.splice(i, 1)"
                            >
                                <X class="size-4" />
                            </button>
                        </div>
                        <button
                            v-if="form.headers.length < 10"
                            type="button"
                            class="flex cursor-pointer items-center gap-1 self-start text-[13px]/5 font-medium text-(--ds-text-secondary) hover:text-(--ds-text)"
                            :class="focusRing"
                            @click="form.headers.push({ name: '', value: '' })"
                        >
                            <Plus class="size-3.5" />{{ $t('Add a header') }}
                        </button>
                        <InputError :message="headerError()" />
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <span :class="labelClass">{{ $t('Send') }}</span>
                        <div
                            class="flex flex-col divide-y divide-(--ds-divider) rounded-[10px] border border-(--ds-border)"
                        >
                            <div
                                v-for="signal in signals"
                                :key="signal.key"
                                class="flex items-center justify-between gap-4 px-4 py-3"
                            >
                                <span class="flex flex-col">
                                    <span class="text-[13px]/5 font-medium">{{
                                        signalName(signal.key)
                                    }}</span>
                                    <span
                                        class="text-xs/4 text-pretty text-(--ds-text-muted)"
                                        >{{ signal.text }}</span
                                    >
                                </span>
                                <ToggleSwitch
                                    v-model="form[signal.key]"
                                    :label="signalName(signal.key)"
                                />
                            </div>
                            <div
                                v-if="panel"
                                class="flex items-center justify-between gap-4 px-4 py-3"
                            >
                                <span class="flex flex-col">
                                    <span class="text-[13px]/5 font-medium">{{
                                        $t('This panel’s own traces and logs')
                                    }}</span>
                                    <span
                                        class="text-xs/4 text-pretty text-(--ds-text-muted)"
                                        >{{
                                            $t(
                                                'Each page, job and database query of the panel itself, and its errors with where they came from.',
                                            )
                                        }}</span
                                    >
                                </span>
                                <ToggleSwitch
                                    v-model="form.panel"
                                    :label="
                                        $t('This panel’s own traces and logs')
                                    "
                                />
                            </div>
                        </div>
                        <InputError
                            :message="form.errors.traces ?? form.errors.panel"
                        />
                    </div>

                    <div class="flex flex-col gap-2">
                        <span :class="labelClass">{{ $t('From') }}</span>
                        <div
                            class="ds-segments self-start"
                            role="group"
                            :aria-label="$t('From')"
                        >
                            <button
                                type="button"
                                class="cursor-pointer"
                                :class="focusRing"
                                :aria-pressed="!onlySome"
                                @click="onlySome = false"
                            >
                                {{ $t('Every machine') }}
                            </button>
                            <button
                                type="button"
                                class="cursor-pointer"
                                :class="focusRing"
                                :aria-pressed="onlySome"
                                @click="onlySome = true"
                            >
                                {{ $t('Only some') }}
                            </button>
                        </div>
                        <div
                            v-if="onlySome"
                            class="flex max-h-56 flex-col gap-3 overflow-y-auto rounded-[10px] border border-(--ds-border) p-3"
                        >
                            <div
                                v-for="group in [
                                    {
                                        field: 'tag' as const,
                                        title: $t('Machines tagged'),
                                        items: tags,
                                    },
                                    {
                                        field: 'machine' as const,
                                        title: $t('Machines'),
                                        items: machines,
                                    },
                                ].filter((one) => one.items.length)"
                                :key="group.field"
                                class="flex flex-col gap-1"
                            >
                                <span
                                    class="text-xs/4 text-(--ds-text-muted)"
                                    >{{ group.title }}</span
                                >
                                <span
                                    v-for="item in group.items"
                                    :key="item.id"
                                    class="flex min-h-7 items-center gap-2.5 text-[13px]/5"
                                >
                                    <DashCheckbox
                                        :model-value="
                                            covers(group.field, item.id)
                                        "
                                        :label="item.name"
                                        @update:model-value="
                                            toggle(
                                                group.field,
                                                item.id,
                                                $event === true,
                                            )
                                        "
                                    />
                                    <button
                                        type="button"
                                        tabindex="-1"
                                        aria-hidden="true"
                                        class="min-w-0 cursor-pointer truncate text-left"
                                        @click="
                                            toggle(
                                                group.field,
                                                item.id,
                                                !covers(group.field, item.id),
                                            )
                                        "
                                    >
                                        {{ item.name }}
                                    </button>
                                </span>
                            </div>
                            <span
                                v-if="otherRules.length"
                                class="text-xs/4 text-(--ds-text-muted)"
                                >{{
                                    $t('And machines in :list', {
                                        list: otherRules
                                            .map((rule) => rule.label)
                                            .join(', '),
                                    })
                                }}</span
                            >
                        </div>
                        <InputError :message="form.errors.rules" />
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <label for="telemetry-name" :class="labelClass">{{
                            $t('Name')
                        }}</label>
                        <Input
                            id="telemetry-name"
                            v-model="form.name"
                            maxlength="80"
                            :placeholder="$t('Its address, unless you name it')"
                            autocomplete="off"
                        />
                        <InputError :message="form.errors.name" />
                    </div>
                </div>

                <div
                    class="flex items-center justify-between gap-3 border-t border-(--ds-divider) px-5 py-4 max-sm:flex-col max-sm:items-stretch"
                >
                    <span
                        class="text-xs/4 text-pretty text-(--ds-text-muted)"
                        >{{
                            $t(
                                'Saving sends one test of each, so a wrong address or key shows up now.',
                            )
                        }}</span
                    >
                    <span class="flex shrink-0 justify-end gap-2">
                        <AppButton
                            size="sm"
                            variant="quiet"
                            @click="open = false"
                            >{{ $t('Cancel') }}</AppButton
                        >
                        <SubmitButton
                            :label="destination ? $t('Save') : $t('Connect')"
                            :busy-label="$t('Checking…')"
                            :processing="form.processing"
                        />
                    </span>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
