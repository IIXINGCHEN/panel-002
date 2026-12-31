<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import ReadAgainDialog from '@/components/imports/ReadAgainDialog.vue';
import type {
    ImportData,
    ImportMove,
    ImportNote,
    ImportPreview,
    ImportRow,
    ImportSummary,
} from '@/components/imports/types';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import SelectMenu from '@/components/ui/select/SelectMenu.vue';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import importRoutes from '@/routes/workspace/imports';
import serviceRoutes from '@/routes/workspace/services';
import type { Workspace } from '@/types';

const props = defineProps<{
    workspace: Workspace;
    summary: ImportSummary;
    preview: ImportPreview | null;
    moves?: Record<string, ImportMove>;
    machines: { id: number; name: string }[];
    // Copy data is switched on here.
    canCopyData?: boolean;
}>();

const platformName = computed(() =>
    props.summary.platform === 'coolify' ? 'Coolify' : 'Dokploy',
);
const servicesUrl = computed(
    () => onWorkspace(serviceRoutes.index(props.workspace.slug)).url,
);
const retryUrl = computed(
    () =>
        onWorkspace(
            serviceRoutes.index(props.workspace.slug, {
                query: {
                    import: props.summary.platform,
                    ...(props.summary.machine
                        ? { machine: props.summary.machine }
                        : {}),
                },
            }),
        ).url,
);
const importArgs = computed(() => ({
    workspace: props.workspace.slug,
    import: props.summary.id,
}));

const moves = computed(() => props.moves ?? {});
// A move queued or running (before any service is deploying, or between
// runs), a service still deploying, or a database's data being copied.
const moving = computed(
    () =>
        props.summary.moving ||
        Object.values(moves.value).some(
            (move) =>
                move.state === 'deploying' ||
                ['adopting', 'copying'].includes(move.data?.state ?? ''),
        ),
);
// Databases that have moved, whose data Copy data copies.
const DATABASE_KINDS = [
    'postgres',
    'mysql',
    'mariadb',
    'mongo',
    'redis',
    'valkey',
    'keydb',
    'dragonfly',
    'clickhouse',
];
const movedDatabases = computed(
    () =>
        (props.preview?.rows ?? []).filter(
            (row) =>
                DATABASE_KINDS.includes(row.kind) &&
                moves.value[row.key]?.state === 'done',
        ).length,
);
// What Move would start: ready services not moving or moved already.
const movable = computed(
    () =>
        (props.preview?.rows ?? []).filter(
            (row) =>
                row.state === 'ready' &&
                !['deploying', 'done'].includes(
                    moves.value[row.key]?.state ?? '',
                ),
        ).length,
);

// Reading and moving run in the background: look again until they're done.
let timer: ReturnType<typeof setTimeout> | null = null;
function poll(): void {
    if (timer) clearTimeout(timer);
    if (props.summary.status !== 'reading' && !moving.value) return;
    timer = setTimeout(
        () =>
            router.reload({
                only: ['summary', 'preview', 'moves'],
                onFinish: poll,
            }),
        2500,
    );
}
watch(() => [props.summary.status, moving.value], poll, { immediate: true });
onBeforeUnmount(() => timer && clearTimeout(timer));

type Filter = 'all' | ImportRow['state'];
const filter = ref<Filter>('all');
const search = ref('');

const pills = computed(() => [
    {
        value: 'all' as Filter,
        label: trans('All'),
        count: props.preview?.rows.length ?? 0,
    },
    {
        value: 'ready' as Filter,
        label: trans('Ready'),
        count: props.preview?.counts.ready ?? 0,
    },
    {
        value: 'input' as Filter,
        label: trans('Needs something'),
        count: props.preview?.counts.input ?? 0,
    },
    {
        value: 'skip' as Filter,
        label: trans('Can’t import'),
        count: props.preview?.counts.skip ?? 0,
    },
]);

const rows = computed(() => {
    const term = search.value.trim().toLowerCase();

    return (props.preview?.rows ?? []).filter(
        (row) =>
            (filter.value === 'all' || row.state === filter.value) &&
            (term === '' ||
                [
                    row.name,
                    row.project,
                    row.environment,
                    row.target,
                    ...row.domains,
                ]
                    .join(' ')
                    .toLowerCase()
                    .includes(term)),
    );
});

const stateLook: Record<ImportRow['state'], { label: string; dot: string }> = {
    ready: { label: 'Ready', dot: 'bg-status-live' },
    input: { label: 'Needs something', dot: 'bg-status-pending' },
    skip: { label: 'Can’t import', dot: 'bg-status-down' },
};

const noteTone: Record<ImportNote['tone'], string> = {
    bad: 'text-status-down',
    input: 'text-status-pending',
    warn: 'text-fg-secondary',
    info: 'text-fg-muted',
};

const plural = (count: number, one: string, many: string): string =>
    count === 1 ? trans(one) : trans(many, { count: String(count) });

const summaryLine = computed(() => {
    const preview = props.preview;
    if (!preview) return '';

    return trans(':projects, :services, :databases and :domains', {
        projects: plural(preview.projects, '1 project', ':count projects'),
        services: plural(preview.rows.length, '1 service', ':count services'),
        databases: plural(preview.databases, '1 database', ':count databases'),
        domains: plural(preview.domains, '1 domain', ':count domains'),
    });
});

// Rows that need something open as they come to need it (a move that failed
// or has something to say included), so what to do is in view; rows opened
// or closed by hand stay so.
const open = ref<Set<string>>(new Set());
const attended = new Set<string>();
const hasNotes = (row: ImportRow): boolean =>
    row.notes.length > 0 ||
    Boolean(moves.value[row.key]?.error) ||
    !!moves.value[row.key]?.data?.note;
watch(
    () =>
        (props.preview?.rows ?? [])
            .filter(
                (row) =>
                    (row.state !== 'ready' && row.notes.length) ||
                    Boolean(moves.value[row.key]?.error) ||
                    moves.value[row.key]?.data?.state === 'failed',
            )
            .map((row) => row.key),
    (keys) => {
        const next = new Set(open.value);
        for (const key of keys) {
            if (!attended.has(key)) next.add(key);
            attended.add(key);
        }
        open.value = next;
    },
    { immediate: true },
);

function toggle(row: ImportRow): void {
    if (!hasNotes(row)) return;
    const next = new Set(open.value);
    if (next.has(row.key)) next.delete(row.key);
    else next.add(row.key);
    open.value = next;
}

const machineOptions = computed(() => [
    { value: 0, label: trans('Choose a machine') },
    ...props.machines.map((m) => ({ value: m.id, label: m.name })),
]);

function moveTo(machine: number): void {
    router.patch(
        onWorkspace(importRoutes.update(importArgs.value)).url,
        { machine: machine || null },
        {
            preserveScroll: true,
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? trans('Couldn’t change it.'),
                ),
        },
    );
}

const moveLook: Record<ImportMove['state'], { label: string; dot: string }> = {
    deploying: { label: 'Moving', dot: 'bg-status-deploying' },
    done: { label: 'Moved', dot: 'bg-status-live' },
    failed: { label: 'Couldn’t move', dot: 'bg-status-down' },
};

const dataLook: Record<ImportData['state'], { label: string; tone: string }> = {
    adopting: { label: 'Copying data', tone: 'text-fg-muted' },
    copying: { label: 'Copying data', tone: 'text-fg-muted' },
    copied: { label: 'Data copied', tone: 'text-status-live' },
    failed: { label: 'Data didn’t copy', tone: 'text-status-down' },
    skipped: { label: 'Not copied', tone: 'text-fg-muted' },
};

const confirmingCopy = ref(false);
const copyBusy = ref(false);

function copyData(): void {
    router.post(
        onWorkspace(importRoutes.data(importArgs.value)).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (copyBusy.value = true),
            onSuccess: () => {
                confirmingCopy.value = false;
                toast.success(trans('Copying started.'));
                setTimeout(
                    () => router.reload({ only: ['moves'], onFinish: poll }),
                    1500,
                );
            },
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ??
                        trans('Couldn’t start copying.'),
                ),
            onFinish: () => (copyBusy.value = false),
        },
    );
}

const confirmingMove = ref(false);
const moveBusy = ref(false);
const machineName = computed(
    () =>
        props.machines.find((m) => m.id === props.summary.machine)?.name ?? '',
);

function move(): void {
    router.post(
        onWorkspace(importRoutes.move(importArgs.value)).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (moveBusy.value = true),
            // The page comes back saying it's moving, and looks again until it's over.
            onSuccess: () => {
                confirmingMove.value = false;
                toast.success(trans('Moving started.'));
            },
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? trans('Couldn’t start moving.'),
                ),
            onFinish: () => (moveBusy.value = false),
        },
    );
}

const readingAgain = ref(false);
const discarding = ref(false);
const discardBusy = ref(false);

function discard(): void {
    router.delete(onWorkspace(importRoutes.destroy(importArgs.value)).url, {
        onStart: () => (discardBusy.value = true),
        // Refused while a copy holds one of Dokploy's containers: it says so.
        onError: (errors) => {
            discarding.value = false;
            toast.error(
                Object.values(errors)[0] ?? trans('Couldn’t discard it.'),
            );
        },
        onFinish: () => (discardBusy.value = false),
    });
}
</script>

<template>
    <Head :title="$t('Import from :platform', { platform: platformName })" />

    <DashHeader
        :crumbs="[
            { label: $t('Services'), href: servicesUrl },
            { label: $t('Import from :platform', { platform: platformName }) },
        ]"
        :guide="
            summary.platform === 'coolify'
                ? '/guides/moving-from-coolify'
                : '/guides/moving-from-dokploy'
        "
    >
        <template #actions>
            <DashButton
                v-if="
                    summary.status !== 'reading' &&
                    !(
                        summary.status === 'failed' &&
                        summary.errorField === 'url'
                    )
                "
                :label="$t('Read again')"
                class="max-sm:hidden"
                data-test="import-read-again"
                @click="readingAgain = true"
            />
            <DashButton :label="$t('Discard')" @click="discarding = true" />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col">
        <div
            class="flex flex-col gap-1 border-b-[0.5px] border-edge-tabs px-5 py-4"
        >
            <p class="text-[13px]/5 text-fg-muted">
                {{
                    summary.source === 'api'
                        ? $t('Read from :address', { address: summary.label })
                        : $t('Read from the export :file', {
                              file: summary.label,
                          })
                }}
                <template v-if="summary.version">
                    ·
                    {{
                        $t(':platform :version', {
                            platform: platformName,
                            version: summary.version,
                        })
                    }}
                </template>
                <!-- On a phone the header has room for Discard only. -->
                <template
                    v-if="
                        summary.status !== 'reading' &&
                        !(
                            summary.status === 'failed' &&
                            summary.errorField === 'url'
                        )
                    "
                >
                    <span class="sm:hidden"> · </span>
                    <button
                        type="button"
                        class="font-medium text-fg-primary underline underline-offset-2 sm:hidden"
                        data-test="import-read-again-phone"
                        @click="readingAgain = true"
                    >
                        {{ $t('Read again') }}
                    </button>
                </template>
            </p>
            <p
                v-if="summary.status === 'ready' && preview"
                class="text-[15px]/6 font-medium text-fg-primary"
                data-test="import-summary"
            >
                {{ summaryLine }}
            </p>
            <p
                v-if="
                    summary.status === 'ready' &&
                    summary.error &&
                    summary.errorField === 'move'
                "
                class="max-w-prose text-[13px]/5 text-status-down"
                data-test="import-move-error"
            >
                {{ $t('Moving stopped. :error', { error: summary.error }) }}
            </p>
            <p
                v-else-if="summary.status === 'ready' && summary.error"
                class="max-w-prose text-[13px]/5 text-status-down"
                data-test="import-read-error"
            >
                {{
                    $t(
                        'Reading it again didn’t work, so this is what it read before. :error',
                        { error: summary.error },
                    )
                }}
            </p>
        </div>

        <div
            v-if="summary.status === 'reading'"
            class="flex flex-col gap-1 px-5 py-8"
            data-test="import-reading"
        >
            <p class="text-[15px]/6 font-medium text-fg-primary">
                {{ $t('Reading :platform…', { platform: platformName }) }}
            </p>
            <p class="text-[13px]/5 text-fg-muted">
                {{
                    summary.source === 'file'
                        ? $t(
                              'Opening an export takes a few seconds. This page updates when it’s done.',
                          )
                        : $t(
                              'ServerOS asks :platform for each project and service. This page updates when it’s done.',
                              { platform: platformName },
                          )
                }}
            </p>
        </div>

        <div
            v-else-if="summary.status === 'failed'"
            class="flex flex-col items-start gap-3 px-5 py-8"
            data-test="import-failed"
        >
            <div class="flex flex-col gap-1">
                <p class="text-[15px]/6 font-medium text-fg-primary">
                    {{ $t('ServerOS couldn’t read it') }}
                </p>
                <p class="max-w-prose text-[13px]/5 text-fg-secondary">
                    {{ summary.error }}
                </p>
            </div>
            <DashButton
                variant="primary"
                :label="$t('Try again')"
                :href="retryUrl"
            />
        </div>

        <div
            v-else-if="summary.cleared"
            class="flex flex-col items-start gap-3 px-5 py-8"
            data-test="import-cleared"
        >
            <p class="max-w-prose text-[13px]/5 text-fg-secondary">
                {{
                    $t(
                        'What it read was cleared after :days days, since it holds every app’s secrets. Read it again, then move the rest.',
                        { days: '30' },
                    )
                }}
            </p>
            <DashButton
                variant="primary"
                :label="$t('Read again')"
                @click="readingAgain = true"
            />
        </div>

        <template v-else-if="preview">
            <div
                class="flex flex-col gap-3 border-b-[0.5px] border-edge-tabs px-5 py-4 sm:flex-row sm:items-center sm:justify-between"
            >
                <p class="max-w-prose text-[13px]/5 text-fg-secondary">
                    {{
                        canCopyData
                            ? $t(
                                  'Move puts each ready service on the machine next to :platform, without its domains, so :platform keeps serving. Databases start empty: Copy data brings their data over.',
                                  { platform: platformName },
                              )
                            : $t(
                                  'Move puts each ready service on the machine next to :platform, without its domains, so :platform keeps serving. Databases start empty: their data moves in a later step.',
                                  { platform: platformName },
                              )
                    }}
                </p>
                <div class="flex shrink-0 flex-wrap items-center gap-2">
                    <label class="flex shrink-0 items-center gap-2">
                        <span class="text-[13px]/5 text-fg-muted">{{
                            $t('Move to')
                        }}</span>
                        <SelectMenu
                            :model-value="summary.machine ?? 0"
                            class="ds-raised-button h-8 w-52 text-[13px]"
                            :options="machineOptions"
                            :aria-label="$t('Move to')"
                            :disabled="Object.keys(moves).length > 0"
                            @update:model-value="moveTo"
                        />
                    </label>
                    <DashButton
                        v-if="
                            summary.status === 'ready' &&
                            preview &&
                            (movable > 0 || !Object.keys(moves).length)
                        "
                        variant="primary"
                        icon="upload-fill"
                        :label="
                            movable === 1
                                ? $t('Move 1 service')
                                : $t('Move :count services', {
                                      count: String(movable),
                                  })
                        "
                        :disabled="
                            !movable || !summary.machine || summary.moving
                        "
                        data-test="move-import"
                        @click="confirmingMove = true"
                    />
                    <DashButton
                        v-if="canCopyData && movedDatabases > 0"
                        icon="database-fill"
                        :label="$t('Copy data')"
                        :disabled="moving"
                        data-test="copy-data"
                        @click="confirmingCopy = true"
                    />
                </div>
            </div>

            <div
                class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3 lg:flex-nowrap lg:py-0"
            >
                <SearchWell
                    v-model="search"
                    :placeholder="$t('Search services')"
                    :width="300"
                    class="max-sm:w-full!"
                />
                <div class="max-w-full overflow-x-auto">
                    <FilterPills
                        v-model="filter"
                        :label="$t('Show')"
                        :options="pills"
                    />
                </div>
            </div>

            <DashTable class="border-t-[0.5px] border-edge-tabs">
                <template #head>
                    <DashTh icon="layers-fill" :width="220" first>{{
                        $t('Service')
                    }}</DashTh>
                    <DashTh icon="projects-fill" :width="150">{{
                        $t('Project')
                    }}</DashTh>
                    <DashTh icon="branch-fill" :width="190">{{
                        $t('From')
                    }}</DashTh>
                    <DashTh icon="package-fill" :width="160">{{
                        $t('Becomes')
                    }}</DashTh>
                    <DashTh icon="globe-fill" :width="170">{{
                        $t('Domains')
                    }}</DashTh>
                    <DashTh icon="list-checks" fill class="border-r-0!">{{
                        $t('Status')
                    }}</DashTh>
                </template>

                <template v-for="row in rows" :key="row.key">
                    <DashTr
                        :clickable="hasNotes(row)"
                        :data-state="row.state"
                        :aria-expanded="
                            hasNotes(row) ? open.has(row.key) : undefined
                        "
                        @click="toggle(row)"
                    >
                        <DashTd first>
                            <span class="flex flex-col py-2">
                                <span
                                    class="truncate text-[13px]/5 font-medium text-fg-primary"
                                    >{{ row.name }}</span
                                >
                                <span class="text-[12px]/4 text-fg-muted">{{
                                    row.type
                                }}</span>
                            </span>
                        </DashTd>
                        <DashTd>
                            <span class="flex flex-col py-2">
                                <span class="truncate text-[13px]/5">{{
                                    row.project
                                }}</span>
                                <span class="text-[12px]/4 text-fg-muted">{{
                                    row.environment
                                }}</span>
                            </span>
                        </DashTd>
                        <DashTd>
                            <span
                                v-if="row.from"
                                class="block max-w-[170px] truncate text-[12.5px]/5 text-fg-secondary"
                                :title="row.from"
                                >{{ row.from }}</span
                            >
                            <span
                                v-else
                                class="text-[12.5px]/5 text-fg-faint"
                                >{{ $t('None') }}</span
                            >
                        </DashTd>
                        <DashTd>
                            <span class="font-ui-mono text-[12.5px]/5">{{
                                moves[row.key]?.service ?? row.target
                            }}</span>
                        </DashTd>
                        <DashTd>
                            <span class="flex flex-col py-2 text-[12.5px]/5">
                                <span
                                    v-for="domain in row.domains"
                                    :key="domain"
                                    class="truncate"
                                    >{{ domain }}</span
                                >
                                <span
                                    v-if="!row.domains.length"
                                    class="text-fg-faint"
                                    >{{ $t('None') }}</span
                                >
                            </span>
                        </DashTd>
                        <DashTd>
                            <span
                                class="flex items-center gap-2 text-[13px]/5 font-medium text-fg-primary"
                            >
                                <span
                                    class="size-1.5 shrink-0 rounded-full"
                                    :class="
                                        moves[row.key]
                                            ? moveLook[moves[row.key].state].dot
                                            : stateLook[row.state].dot
                                    "
                                    aria-hidden="true"
                                />
                                {{
                                    $t(
                                        moves[row.key]
                                            ? moveLook[moves[row.key].state]
                                                  .label
                                            : stateLook[row.state].label,
                                    )
                                }}
                                <span
                                    v-if="row.notes.length"
                                    class="font-normal text-fg-muted"
                                    >·
                                    {{
                                        plural(
                                            row.notes.length,
                                            '1 note',
                                            ':count notes',
                                        )
                                    }}</span
                                >
                                <span
                                    v-if="moves[row.key]?.data"
                                    class="font-normal"
                                    :class="
                                        dataLook[moves[row.key].data!.state]
                                            .tone
                                    "
                                    data-test="data-state"
                                    >·
                                    {{
                                        $t(
                                            dataLook[moves[row.key].data!.state]
                                                .label,
                                        )
                                    }}</span
                                >
                            </span>
                        </DashTd>
                    </DashTr>
                    <tr v-if="open.has(row.key)" :data-notes="row.key">
                        <td
                            colspan="6"
                            class="border-b-[0.5px] border-b-edge bg-surface-well px-5 py-3"
                        >
                            <ul
                                class="sticky left-5 flex w-[min(65ch,calc(100vw-2.5rem))] flex-col gap-1"
                            >
                                <li
                                    v-if="moves[row.key]?.error"
                                    class="text-[12.5px]/5 text-pretty"
                                    :class="
                                        moves[row.key].state === 'failed'
                                            ? 'text-status-down'
                                            : 'text-status-pending'
                                    "
                                    data-test="move-error"
                                >
                                    {{ moves[row.key].error }}
                                </li>
                                <li
                                    v-if="moves[row.key]?.data?.note"
                                    class="text-[12.5px]/5 text-pretty whitespace-pre-line"
                                    :class="
                                        dataLook[moves[row.key].data!.state]
                                            .tone
                                    "
                                >
                                    {{ moves[row.key].data!.note }}
                                </li>
                                <li
                                    v-for="(note, i) in row.notes"
                                    :key="i"
                                    class="text-[12.5px]/5 text-pretty"
                                    :class="noteTone[note.tone]"
                                >
                                    {{ note.text }}
                                </li>
                            </ul>
                        </td>
                    </tr>
                </template>
                <tr v-if="!rows.length">
                    <td
                        colspan="6"
                        class="px-5 py-10 text-center text-[13px]/5 text-fg-muted"
                    >
                        {{ $t('No services match.') }}
                    </td>
                </tr>
            </DashTable>

            <div
                v-if="preview.warnings.length"
                class="flex flex-col gap-1.5 border-t-[0.5px] border-edge-tabs px-5 py-4"
                data-test="import-warnings"
            >
                <p class="text-[13px]/5 font-medium text-fg-primary">
                    {{ $t('Also worth knowing') }}
                </p>
                <ul class="flex list-disc flex-col gap-1 pl-5">
                    <li
                        v-for="(warning, i) in preview.warnings"
                        :key="i"
                        class="max-w-prose text-[12.5px]/5 text-fg-secondary"
                    >
                        {{ warning }}
                    </li>
                </ul>
            </div>
        </template>
    </div>

    <Dialog v-if="canCopyData" v-model:open="confirmingCopy">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-4 p-5">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('Copy the databases’ data?')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'Each moved database’s copy on ServerOS is emptied and filled with :platform’s data. Anything written to those copies on ServerOS is lost. A database whose apps have a domain on ServerOS is skipped. The rows are then checked against the dump, as it was when it was taken, not against :platform’s live database: :platform keeps taking writes, so copy again right before switching domains.',
                                { platform: platformName },
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="confirmingCopy = false"
                    />
                    <DashButton
                        variant="danger"
                        :label="$t('Replace their data')"
                        :disabled="copyBusy"
                        data-test="confirm-copy"
                        @click="copyData"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="confirmingMove">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-4 p-5">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('Move to :machine?', { machine: machineName })
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            canCopyData
                                ? $t(
                                      'ServerOS makes the projects and deploys each ready service next to :platform, with its env but not its domains. :platform keeps serving, and nothing in :platform changes. Databases start empty: copy their data once they’ve moved.',
                                      { platform: platformName },
                                  )
                                : $t(
                                      'ServerOS makes the projects and deploys each ready service next to :platform, with its env but not its domains. :platform keeps serving, and nothing in :platform changes. Databases start empty: their data moves in a later step.',
                                      { platform: platformName },
                                  )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="confirmingMove = false"
                    />
                    <DashButton
                        variant="primary"
                        :label="$t('Move')"
                        :disabled="moveBusy"
                        data-test="confirm-move"
                        @click="move"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>
    <ReadAgainDialog
        v-model:open="readingAgain"
        :workspace-slug="workspace.slug"
        :summary="summary"
    />

    <Dialog v-model:open="discarding">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-4 p-5">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('Discard this import?')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'ServerOS forgets what it read from :platform. :platform and your apps stay as they are.',
                                { platform: platformName },
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="discarding = false"
                    />
                    <DashButton
                        variant="danger"
                        :label="$t('Discard')"
                        :disabled="discardBusy"
                        @click="discard"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
