<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, useTemplateRef } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    nodeName,
    ago,
    linkSettings,
    nodeLogo,
    nodeSoftware,
    stateBadge,
} from './format';
import { useTableLabels } from '@/lib/tableLabels';
import NodeMenuItems from './NodeMenuItems.vue';
import ResourceApps from './ResourceApps.vue';
import type { Member, NodeLink, ProjectLink, ProjectNode } from './types';

const {
    nodes,
    links,
    members,
    canManage = false,
} = defineProps<{
    nodes: ProjectNode[];
    links: ProjectLink[];
    members: Member[];
    canManage?: boolean;
}>();

const emit = defineEmits<{
    settings: [node: ProjectNode];
    connect: [app: ProjectNode, resource: ProjectNode];
    disconnect: [link: ProjectLink];
    remove: [node: ProjectNode];
    delete: [node: ProjectNode];
}>();

const nodeById = computed(() => new Map(nodes.map((n) => [n.id, n])));
const rows = computed(() =>
    [...nodes].sort(
        (a, b) =>
            Number(b.kind === 'app') - Number(a.kind === 'app') || a.id - b.id,
    ),
);

function linksOf(node: ProjectNode): NodeLink[] {
    return links
        .filter((l) =>
            node.kind === 'app' ? l.app === node.id : l.resource === node.id,
        )
        .map((link) => ({
            link,
            other: nodeById.value.get(
                node.kind === 'app' ? link.resource : link.app,
            ),
        }));
}

function unlinked(app: ProjectNode): ProjectNode[] {
    if (app.kind !== 'app') return [];
    const used = new Set(
        links.filter((l) => l.app === app.id).map((l) => l.resource),
    );

    return nodes.filter((r) => r.kind !== 'app' && !used.has(r.id));
}

function address(node: ProjectNode): string | null {
    const member = members.find((m) => m.machine === node.machine.id);
    if (!member) return null;

    return node.port ? `${member.address}:${node.port}` : member.address;
}

function setting(link: ProjectLink): string {
    const resource = nodeById.value.get(link.resource);

    return (
        link.env[0] ??
        (resource?.template ? linkSettings[resource.template] : null) ??
        (resource ? nodeName(resource) : null) ??
        ''
    );
}

function sub(node: ProjectNode): string {
    const software = nodeSoftware(node);
    if (!node.data) return software;
    const data =
        node.data.state === 'copied'
            ? trans('Data copied :when', { when: ago(node.data.at) })
            : node.data.state === 'copying'
              ? trans('Copying data…')
              : node.data.state === 'waiting'
                ? trans('Data copy waiting')
                : trans('Couldn’t copy data');

    return `${software} · ${data}`;
}

const head =
    'p-0 text-left text-[12px]/4 font-medium whitespace-nowrap text-fg-tertiary';

useTableLabels(useTemplateRef<HTMLTableElement>('table'));
</script>

<template>
    <div class="dash-table dash-table-bare overflow-x-auto">
        <table
            ref="table"
            class="w-full min-w-[760px] border-separate border-spacing-0"
        >
            <thead>
                <tr class="h-9 [&>th]:border-b-[0.5px] [&>th]:border-edge-tabs">
                    <th :class="head" class="w-[30%] pl-4">
                        {{ $t('Service') }}
                    </th>
                    <th :class="head" class="w-[20%]">{{ $t('Status') }}</th>
                    <th :class="head" class="w-[28%]">
                        {{ $t('Connected to') }}
                    </th>
                    <th :class="head">{{ $t('Machine') }}</th>
                    <th :class="head" class="w-12">
                        <span class="sr-only">{{ $t('Options') }}</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="node in rows"
                    :key="node.id"
                    class="transition-colors hover:bg-surface-hover sm:h-14 [&:last-child>td]:border-b-0 [&>td]:border-b-[0.5px] [&>td]:border-edge-tabs"
                >
                    <td class="p-0 pl-4">
                        <div class="flex items-center gap-2 pr-3">
                            <span
                                class="flex size-7 shrink-0 items-center justify-center rounded-[7px] border-[0.5px] border-(color:--light-e0) bg-(color:--light-f4) dark:border-(color:--dark-35) dark:bg-(color:--dark-23)"
                            >
                                <BrandLogo
                                    :name="nodeLogo(node)"
                                    :src="node.icon"
                                />
                            </span>
                            <span class="flex min-w-0 flex-col">
                                <component
                                    :is="node.href ? Link : 'span'"
                                    :href="node.href ?? undefined"
                                    class="truncate text-[13px]/[18px] font-medium tracking-[-0.01em] text-fg-primary"
                                    :class="
                                        node.href &&
                                        'hover:underline hover:underline-offset-4'
                                    "
                                    >{{ nodeName(node) }}</component
                                >
                                <span
                                    class="truncate text-[12px]/4 tracking-[-0.005em]"
                                    :class="
                                        node.data?.state === 'failed'
                                            ? 'text-status-down'
                                            : 'text-fg-tertiary'
                                    "
                                    :title="node.data?.error ?? undefined"
                                    >{{ sub(node) }}</span
                                >
                            </span>
                        </div>
                    </td>
                    <td class="p-0">
                        <StatusBadge v-bind="stateBadge(node)" />
                    </td>
                    <td class="p-0">
                        <span
                            v-if="node.kind === 'app' && linksOf(node).length"
                            class="flex flex-wrap items-center gap-x-3 gap-y-1 py-1 pr-3"
                        >
                            <span
                                v-for="item in linksOf(node)"
                                :key="item.link.id"
                                class="flex min-w-0 items-center gap-1.5 text-[13px]/5"
                                :class="
                                    item.link.state === 'failed'
                                        ? 'text-status-down'
                                        : item.link.state === 'pending' ||
                                            item.link.note
                                          ? 'text-status-deploying'
                                          : 'text-fg-secondary'
                                "
                                :title="
                                    item.link.error ??
                                    item.link.note ??
                                    $t('Set as :name', {
                                        name: setting(item.link),
                                    })
                                "
                            >
                                <BrandLogo
                                    v-if="item.other"
                                    :name="nodeLogo(item.other)"
                                    :src="item.other.icon"
                                    :size="14"
                                    :titled="false"
                                />
                                <span class="truncate">{{
                                    item.other
                                        ? nodeName(item.other)
                                        : setting(item.link)
                                }}</span>
                            </span>
                        </span>
                        <span
                            v-else-if="node.kind === 'app'"
                            class="text-[13px]/5 text-fg-faint"
                            >–</span
                        >
                        <ResourceApps
                            v-else
                            :name="nodeName(node)"
                            :links="linksOf(node)"
                        />
                    </td>
                    <td class="p-0">
                        <span class="flex items-center gap-2 pr-3">
                            <BrandLogo
                                :name="node.machine.provider"
                                :fallback="false"
                            />
                            <span class="flex min-w-0 flex-col">
                                <span
                                    class="truncate text-[13px]/[18px] tracking-[-0.01em] text-fg-secondary"
                                    >{{ node.machine.name }}</span
                                >
                                <span
                                    v-if="address(node)"
                                    class="font-ui-mono text-[11.5px]/4 whitespace-nowrap text-fg-muted"
                                    :title="$t('Private address')"
                                    >{{ address(node) }}</span
                                >
                            </span>
                        </span>
                    </td>
                    <td class="p-0 pr-3 text-right">
                        <DropdownMenu v-if="canManage">
                            <DropdownMenuTrigger as-child>
                                <button
                                    type="button"
                                    class="inline-flex h-6 w-7 cursor-pointer items-center justify-center rounded-[6px] text-[14px]/4 font-medium text-fg-faint transition-colors hover:bg-surface-hover hover:text-fg-secondary focus-visible:outline-2 focus-visible:outline-(--ds-ring) data-[state=open]:text-fg-secondary"
                                    :aria-label="
                                        $t('Options for :name', {
                                            name: nodeName(node),
                                        })
                                    "
                                >
                                    ···
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                class="ds-modal min-w-52 font-ui"
                                align="end"
                            >
                                <NodeMenuItems
                                    :node="node"
                                    :unlinked="unlinked(node)"
                                    :links="linksOf(node)"
                                    @open="node.href && router.visit(node.href)"
                                    @settings="emit('settings', node)"
                                    @connect="(r) => emit('connect', node, r)"
                                    @disconnect="(l) => emit('disconnect', l)"
                                    @remove="emit('remove', node)"
                                    @delete="emit('delete', node)"
                                />
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
