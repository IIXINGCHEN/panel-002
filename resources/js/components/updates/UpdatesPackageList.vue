<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashCheckbox from '@/components/dash/DashCheckbox.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { workspacePath } from '@/lib/workspaceRoute';
import { severityLabel } from './updates';
import type { UpdatesMachine, UpdatesPackage } from './updates';

/** The new dashboard's packages: security fixes first, then the rest, a page of each at a time. */
const { packages, machines, canManage } = defineProps<{
    packages: UpdatesPackage[];
    machines: UpdatesMachine[];
    canManage: boolean;
}>();

const selected = defineModel<string[]>('selected', { required: true });

const SHOWN = 20;
const whole = ref<string[]>([]);
const expanded = ref<string[]>([]);

const names = computed(() => new Map(machines.map((m) => [m.id, m.name])));

const groups = computed(() =>
    [
        {
            key: 'security',
            label: trans('Security updates'),
            packages: packages.filter((p) => p.security),
        },
        {
            key: 'other',
            label: trans('Other updates'),
            packages: packages.filter((p) => !p.security && p.versions.length),
        },
        {
            key: 'held',
            label: trans('Held back, nothing waiting'),
            packages: packages.filter((p) => !p.security && !p.versions.length),
        },
    ]
        .filter((group) => group.packages.length)
        .map((group) => {
            const picked = group.packages.filter((p) =>
                selected.value.includes(p.name),
            ).length;

            return {
                ...group,
                all: picked === group.packages.length,
                some: picked > 0 && picked < group.packages.length,
                shown: whole.value.includes(group.key)
                    ? group.packages
                    : group.packages.slice(0, SHOWN),
            };
        }),
);

function pick(list: UpdatesPackage[], on: boolean): void {
    const changed = list.map((p) => p.name);
    selected.value = on
        ? [...new Set([...selected.value, ...changed])]
        : selected.value.filter((name) => !changed.includes(name));
}

// Only drawn when a package has something to say.
const anyNotes = computed(() =>
    packages.some((p) => p.fixes || p.restartAfterInstall || p.heldOn.length),
);
const columns = computed(() => (anyNotes.value ? 4 : 3));

const machineIds = (pkg: UpdatesPackage) => [
    ...new Set([...pkg.machineIds, ...pkg.heldOn]),
];
const nameOf = (id: number) => names.value.get(id) ?? `#${id}`;

function toggle(name: string): void {
    expanded.value = expanded.value.includes(name)
        ? expanded.value.filter((n) => n !== name)
        : [...expanded.value, name];
}

function rowClick(pkg: UpdatesPackage): void {
    if (canManage) pick([pkg], !selected.value.includes(pkg.name));
    else if (machineIds(pkg).length > 1) toggle(pkg.name);
}

function heldNote(pkg: UpdatesPackage): string {
    return pkg.heldOn.length === 1
        ? trans('Held back on :name', { name: nameOf(pkg.heldOn[0]) })
        : trans('Held back on :count machines', {
              count: String(pkg.heldOn.length),
          });
}

const cveCount = (count: number) =>
    count === 1
        ? trans('1 CVE')
        : trans(':count CVEs', { count: String(count) });

const on = (pkg: UpdatesPackage, id: number) =>
    pkg.on.find((row) => row.id === id);
</script>

<template>
    <DashTable>
        <template #head>
            <DashTh :width="280" first>{{ $t('Package') }}</DashTh>
            <DashTh :width="250">{{ $t('New version') }}</DashTh>
            <DashTh :width="230" :fill="!anyNotes">{{ $t('Machines') }}</DashTh>
            <DashTh v-if="anyNotes" fill>{{ $t('Good to know') }}</DashTh>
        </template>

        <template v-for="group in groups" :key="group.key">
            <tr class="bg-surface-card-footer">
                <td :colspan="columns" class="border-b-[0.5px] border-edge p-0">
                    <div class="flex h-10 items-center gap-3 px-5">
                        <DashCheckbox
                            v-if="canManage"
                            :model-value="group.all"
                            :indeterminate="group.some"
                            :label="
                                $t('Select all of :name', { name: group.label })
                            "
                            @update:model-value="
                                pick(group.packages, !group.all)
                            "
                        />
                        <h2 class="text-[13px]/5 font-medium text-fg-primary">
                            {{ group.label }}
                        </h2>
                        <span
                            class="text-[13px]/5 text-fg-muted tabular-nums"
                            >{{ group.packages.length }}</span
                        >
                    </div>
                </td>
            </tr>

            <template v-for="pkg in group.shown" :key="pkg.name">
                <DashTr
                    :clickable="canManage || machineIds(pkg).length > 1"
                    :selected="selected.includes(pkg.name)"
                    @click="rowClick(pkg)"
                >
                    <DashTd first>
                        <template v-if="canManage" #lead>
                            <DashCheckbox
                                :model-value="selected.includes(pkg.name)"
                                :label="$t('Select :name', { name: pkg.name })"
                                @update:model-value="
                                    (value: boolean) => pick([pkg], value)
                                "
                            />
                        </template>
                        <span
                            class="max-w-[220px] truncate font-medium tracking-[-0.01em] text-fg-primary"
                            :title="pkg.name"
                            >{{ pkg.name }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <span
                            v-if="pkg.versions.length"
                            class="max-w-[210px] truncate font-ui-mono text-[12px]/4 text-fg-tertiary"
                            :title="
                                pkg.versions
                                    .map(
                                        (v) =>
                                            `${v.version} (${v.os ?? v.release})`,
                                    )
                                    .join('\n')
                            "
                            >{{ pkg.versions[0].version }}</span
                        >
                        <span
                            v-if="pkg.versions.length > 1"
                            class="text-[12px]/4 text-fg-muted"
                            >+{{ pkg.versions.length - 1 }}</span
                        >
                        <span v-if="!pkg.versions.length" class="text-fg-faint"
                            >–</span
                        >
                    </DashTd>
                    <DashTd>
                        <span
                            v-if="machineIds(pkg).length === 1"
                            class="max-w-[200px] truncate"
                            >{{ nameOf(machineIds(pkg)[0]) }}</span
                        >
                        <button
                            v-else
                            type="button"
                            class="-ml-1 flex cursor-pointer items-center gap-1 rounded-[5px] px-1 hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                            :aria-expanded="expanded.includes(pkg.name)"
                            @click.stop="toggle(pkg.name)"
                        >
                            {{
                                $t(':count machines', {
                                    count: String(machineIds(pkg).length),
                                })
                            }}
                            <component
                                :is="
                                    expanded.includes(pkg.name)
                                        ? ChevronDown
                                        : ChevronRight
                                "
                                class="size-3.5 text-fg-muted"
                                :stroke-width="2"
                                aria-hidden="true"
                            />
                        </button>
                    </DashTd>
                    <DashTd v-if="anyNotes">
                        <DropdownMenu v-if="pkg.fixes">
                            <DropdownMenuTrigger as-child>
                                <button
                                    type="button"
                                    class="cursor-pointer rounded-[4px] underline decoration-transparent underline-offset-2 transition-colors hover:decoration-current focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                    :class="
                                        pkg.fixes.exploited ||
                                        pkg.fixes.severity === 'critical'
                                            ? 'text-status-down'
                                            : 'text-fg-secondary'
                                    "
                                    @click.stop
                                >
                                    {{
                                        $t('Fixes :cves, :severity', {
                                            cves: cveCount(pkg.fixes.count),
                                            severity: severityLabel(
                                                pkg.fixes.severity,
                                            ).toLowerCase(),
                                        })
                                    }}
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="start"
                                class="w-80 font-ui"
                                @click.stop
                            >
                                <DropdownMenuItem
                                    v-for="cve in pkg.fixes.cves"
                                    :key="cve.cve"
                                    as-child
                                >
                                    <a
                                        :href="cve.url"
                                        target="_blank"
                                        rel="noopener"
                                        class="flex flex-col items-start gap-0.5"
                                    >
                                        <span class="flex w-full gap-2">
                                            <span
                                                class="font-ui-mono text-[12px] text-fg-primary"
                                                >{{ cve.cve }}</span
                                            >
                                            <span
                                                class="text-[12px] text-fg-tertiary"
                                                >{{
                                                    cve.cvss
                                                        ? `${severityLabel(cve.severity)} ${cve.cvss.toFixed(1)}`
                                                        : severityLabel(
                                                              cve.severity,
                                                          )
                                                }}</span
                                            >
                                            <span
                                                v-if="cve.exploited"
                                                class="ml-auto text-[12px] text-status-down"
                                                >{{ $t('Exploited') }}</span
                                            >
                                        </span>
                                        <span
                                            v-if="cve.title"
                                            class="line-clamp-2 text-[12px]/4 text-fg-secondary"
                                            >{{ cve.title }}</span
                                        >
                                    </a>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                        <span
                            v-if="pkg.fixes?.exploited"
                            class="text-status-down"
                            :title="
                                $t(
                                    'On CISA’s list of vulnerabilities attackers are using now',
                                )
                            "
                            >{{ $t('Exploited') }}</span
                        >
                        <span
                            v-if="pkg.restartAfterInstall"
                            class="text-fg-tertiary"
                            :title="
                                $t(
                                    'Updates to this package usually take effect only after the machine restarts.',
                                )
                            "
                            >{{ $t('Needs a restart after') }}</span
                        >
                        <span
                            v-if="pkg.heldOn.length"
                            class="text-fg-tertiary"
                            >{{ heldNote(pkg) }}</span
                        >
                    </DashTd>
                </DashTr>

                <template v-if="expanded.includes(pkg.name)">
                    <tr
                        v-for="id in machineIds(pkg)"
                        :key="`${pkg.name}-${id}`"
                        class="bg-surface-card-footer"
                    >
                        <DashTd :height="36" first>
                            <Link
                                :href="workspacePath(`/machines/${id}`)"
                                class="truncate text-fg-secondary hover:text-fg-primary hover:underline hover:underline-offset-2"
                                :class="canManage && 'pl-[27px]'"
                                >{{ nameOf(id) }}</Link
                            >
                        </DashTd>
                        <DashTd :height="36">
                            <span
                                class="max-w-[210px] truncate font-ui-mono text-[12px]/4 text-fg-muted"
                                >{{ on(pkg, id)?.candidate ?? '–' }}</span
                            >
                        </DashTd>
                        <DashTd :height="36">
                            <span
                                v-if="on(pkg, id)?.installed"
                                class="text-[12px]/4 text-fg-muted"
                                >{{
                                    $t('now :version', {
                                        version: on(pkg, id)?.installed ?? '',
                                    })
                                }}</span
                            >
                        </DashTd>
                        <DashTd v-if="anyNotes" :height="36">
                            <span
                                v-if="pkg.heldOn.includes(id)"
                                class="text-[12px]/4 text-fg-tertiary"
                                >{{ $t('Held back') }}</span
                            >
                        </DashTd>
                    </tr>
                </template>
            </template>

            <tr v-if="group.shown.length < group.packages.length">
                <td :colspan="columns" class="border-b-[0.5px] border-edge p-0">
                    <button
                        type="button"
                        class="flex h-11 w-full cursor-pointer items-center px-5 text-[13px]/5 font-medium text-fg-secondary hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
                        @click="whole = [...whole, group.key]"
                    >
                        {{
                            $t('Show all :count', {
                                count: String(group.packages.length),
                            })
                        }}
                    </button>
                </td>
            </tr>
        </template>
    </DashTable>
</template>
