<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Check, ChevronsUpDown, PinOff, Plus } from '@lucide/vue';
import {
    SolarLayoutGrid as LayoutGrid,
    SolarPin as Pin,
} from '@/lib/solarIcons';
import { computed, ref } from 'vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import CreateWorkspaceDialog from '@/components/workspace/CreateWorkspaceDialog.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import WorkspaceIcon from '@/components/workspace/WorkspaceIcon.vue';
import { usePinnedWorkspaces } from '@/composables/usePinnedWorkspaces';
import { useWorkspaceSwitch } from '@/composables/useWorkspaceSwitch';
import { workspaceAddress } from '@/lib/workspaceRoute';
import { workspaceInitial, workspaceTileColor } from '@/lib/workspaceTile';
import { index as workspacesIndex } from '@/routes/workspaces';
import type { Workspace, WorkspaceSummary } from '@/types';

const { variant = 'inline', collapsed = false } = defineProps<{
    variant?: 'inline' | 'block' | 'crumb' | 'row';
    /** A row in a closed sidebar: only the workspace's tile shows. */
    collapsed?: boolean;
}>();

const page = usePage<{ workspace: Workspace }>();

const current = computed(() => page.props.workspace);
const { isNew } = useDashboardDesign();
const { isPinned, toggle: togglePin } = usePinnedWorkspaces();

const workspaces = computed(() => {
    const all = page.props.workspaces;
    const pinned = all
        .filter(isPinned)
        .sort((a, b) =>
            (a.pinnedAt ?? '\uffff').localeCompare(b.pinnedAt ?? '\uffff'),
        );

    return [...pinned, ...all.filter((w) => !isPinned(w))];
});
const lastPinned = computed(() => workspaces.value.filter(isPinned).length - 1);

const domain = computed(() => new URL(page.props.dashboardUrl).host);

const allWorkspacesUrl = computed(
    () => new URL(workspacesIndex.url(), page.props.appUrl).href,
);

const creating = ref(false);

const { switchingTo, switchTo } = useWorkspaceSwitch();
const shown = computed(() => switchingTo.value ?? current.value);

const subline = computed(() => {
    const billing = current.value.billing;

    if (billing.onTrial && billing.trialDaysLeft !== null) {
        return trans(':count days left in your trial', {
            count: String(billing.trialDaysLeft),
        });
    }

    return trans(
        billing.machineCount === 1 ? ':count machine' : ':count machines',
        { count: String(billing.machineCount) },
    );
});

function onSelect(workspace: WorkspaceSummary): void {
    if (workspace.id !== current.value.id) {
        switchTo(workspace);
    }
}

const row =
    'flex h-8 cursor-pointer items-center gap-2.5 rounded-[7px] px-2 text-[14px]/5 text-(--ds-text-secondary) data-highlighted:text-(--ds-text)';
const icon = 'size-4 shrink-0 text-(--ds-text-muted)';
// The new dashboard's rows line up with the workspace's own row above the menu.
const newRow =
    'flex h-8 cursor-pointer items-center gap-2 rounded-[8px] px-2 text-[13.5px]/5 tracking-[-0.01em] text-fg-secondary data-highlighted:text-fg-primary';
</script>

<template>
    <div class="min-w-0">
        <DropdownMenu>
            <DropdownMenuTrigger v-if="variant === 'crumb'" as-child>
                <button
                    type="button"
                    class="group flex h-7 max-w-full min-w-0 cursor-pointer items-center gap-2 rounded-[6px] text-left font-ui focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                    :aria-label="
                        $t('Switch workspace (current: :name)', {
                            name: String(shown.name),
                        })
                    "
                >
                    <span
                        class="dash-tile size-5 text-[11px]/3.5 font-medium"
                        aria-hidden="true"
                    >
                        <WorkspaceIcon v-if="isNew" :workspace="shown" />
                        <template v-else
                            ><img
                                v-if="shown.logoUrl"
                                :src="shown.logoUrl"
                                alt=""
                                class="size-full object-cover"
                            />
                            <template v-else>{{
                                workspaceInitial(shown.name)
                            }}</template>
                        </template>
                    </span>
                    <span
                        class="truncate text-[13px]/5 font-medium tracking-[-0.01em] text-fg-secondary transition-colors group-hover:text-fg-primary group-data-[state=open]:text-fg-primary"
                    >
                        {{ switchingTo ? $t('Switching…') : shown.name }}
                    </span>
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuTrigger v-else-if="variant === 'row'" as-child>
                <button
                    type="button"
                    class="group flex h-8 w-full min-w-0 cursor-pointer items-center gap-2 overflow-hidden rounded-[8px] px-2 text-left font-ui transition-colors hover:bg-black/[0.035] focus-visible:outline-2 focus-visible:outline-(--ds-ring) data-[state=open]:bg-black/[0.055] dark:hover:bg-white/[0.045] dark:data-[state=open]:bg-white/[0.075]"
                    :aria-label="
                        $t('Switch workspace (current: :name)', {
                            name: String(shown.name),
                        })
                    "
                >
                    <span
                        class="dash-tile size-5 shrink-0 text-[11px]/3.5 font-medium"
                        aria-hidden="true"
                    >
                        <WorkspaceIcon v-if="isNew" :workspace="shown" />
                        <template v-else
                            ><img
                                v-if="shown.logoUrl"
                                :src="shown.logoUrl"
                                alt=""
                                class="size-full object-cover"
                            />
                            <template v-else>{{
                                workspaceInitial(shown.name)
                            }}</template>
                        </template>
                    </span>
                    <span
                        class="min-w-0 flex-1 truncate text-[13.5px]/5 font-medium tracking-[-0.01em] text-fg-primary transition-opacity duration-150 motion-reduce:transition-none"
                        :class="{ 'opacity-0': collapsed }"
                        >{{ switchingTo ? $t('Switching…') : shown.name }}</span
                    >
                    <ChevronsUpDown
                        class="size-3.5 shrink-0 text-fg-muted transition-opacity duration-150 motion-reduce:transition-none"
                        :class="{ 'opacity-0': collapsed }"
                        :stroke-width="1.75"
                    />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuTrigger v-else-if="variant === 'block'" as-child>
                <button
                    type="button"
                    class="group flex h-10 w-full min-w-0 cursor-pointer items-center gap-2 rounded-[12px] p-1 text-left transition-colors duration-150 hover:bg-(--ds-hover) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring) data-[state=open]:bg-(--ds-hover)"
                    :aria-label="
                        $t('Switch workspace (current: :name)', {
                            name: String(shown.name),
                        })
                    "
                >
                    <span
                        class="flex size-8 shrink-0 items-center justify-center overflow-hidden rounded-[10px] text-[13px]/4 font-semibold"
                        :class="workspaceTileColor(shown.id)"
                        aria-hidden="true"
                    >
                        <img
                            v-if="shown.logoUrl"
                            :src="shown.logoUrl"
                            alt=""
                            class="size-full object-cover"
                        />
                        <template v-else>{{
                            workspaceInitial(shown.name)
                        }}</template>
                    </span>
                    <span class="flex min-w-0 flex-1 flex-col">
                        <span
                            class="truncate text-[14px]/4.5 text-(--ds-text)"
                            >{{
                                switchingTo ? $t('Switching…') : shown.name
                            }}</span
                        >
                        <span
                            class="truncate text-[11.5px]/4 text-(--ds-text-muted)"
                            >{{ subline }}</span
                        >
                    </span>
                    <ChevronsUpDown
                        class="mr-1 size-3.5 shrink-0 text-(--ds-text-faint) transition-colors group-hover:text-(--ds-text-muted)"
                        :stroke-width="1.75"
                    />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuTrigger v-else as-child>
                <button
                    type="button"
                    class="group flex h-8 max-w-full min-w-0 cursor-pointer items-center gap-2 rounded-[8px] pr-1.5 pl-1.5 text-left transition-colors duration-150 hover:bg-(--ds-hover) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring) data-[state=open]:bg-(--ds-hover)"
                    :aria-label="
                        $t('Switch workspace (current: :name)', {
                            name: String(shown.name),
                        })
                    "
                >
                    <span
                        class="flex size-4.5 shrink-0 items-center justify-center overflow-hidden rounded-[5px] text-[10px]/3 font-semibold"
                        :class="workspaceTileColor(shown.id)"
                        aria-hidden="true"
                    >
                        <img
                            v-if="shown.logoUrl"
                            :src="shown.logoUrl"
                            alt=""
                            class="size-full object-cover"
                        />
                        <template v-else>{{
                            workspaceInitial(shown.name)
                        }}</template>
                    </span>
                    <span
                        class="truncate text-[14px]/5 font-medium tracking-[-0.01em] text-(--ds-text)"
                    >
                        {{ switchingTo ? $t('Switching…') : shown.name }}
                    </span>
                    <ChevronsUpDown
                        class="size-3.5 shrink-0 text-(--ds-text-faint) transition-colors group-hover:text-(--ds-text-muted)"
                        :stroke-width="1.75"
                    />
                </button>
            </DropdownMenuTrigger>

            <DropdownMenuContent
                class="ds-modal font-ui"
                :class="[
                    isNew ? 'rounded-[12px] p-1' : 'rounded-[12px] p-1.5',
                    isNew && variant === 'row'
                        ? 'w-[max(14rem,calc(var(--reka-dropdown-menu-trigger-width)+10px))]'
                        : 'w-56',
                ]"
                :side="variant === 'block' ? 'top' : 'bottom'"
                :align-offset="
                    variant === 'crumb'
                        ? -4
                        : isNew && variant === 'row'
                          ? -5
                          : 0
                "
                align="start"
                :side-offset="6"
            >
                <div
                    :class="
                        isNew
                            ? 'ds-thin-scroll max-h-[min(292px,50vh)] overflow-y-auto'
                            : 'contents'
                    "
                >
                    <div
                        v-for="(workspace, index) in workspaces"
                        :key="workspace.id"
                        class="group/row relative"
                        :class="
                            !isNew &&
                            index === lastPinned &&
                            lastPinned < workspaces.length - 1
                                ? 'mb-1 border-b border-(--ds-divider) pb-1'
                                : ''
                        "
                    >
                        <DropdownMenuItem as-child>
                            <a
                                :href="workspace.url"
                                :class="[
                                    isNew ? newRow : row,
                                    'pr-14',
                                    workspace.id === current.id
                                        ? isNew
                                            ? 'font-medium text-fg-primary'
                                            : 'text-(--ds-text)'
                                        : '',
                                ]"
                                :aria-current="
                                    workspace.id === current.id
                                        ? 'page'
                                        : undefined
                                "
                                :title="workspaceAddress(workspace.url)"
                                @click.prevent="onSelect(workspace)"
                            >
                                <span
                                    :class="
                                        isNew
                                            ? 'dash-tile size-5 shrink-0 text-[11px]/3.5 font-medium'
                                            : [
                                                  'flex size-4.5 shrink-0 items-center justify-center overflow-hidden rounded-[5px] text-[10px]/3 font-semibold',
                                                  workspaceTileColor(
                                                      workspace.id,
                                                  ),
                                              ]
                                    "
                                    aria-hidden="true"
                                >
                                    <WorkspaceIcon
                                        v-if="isNew"
                                        :workspace="workspace"
                                    />
                                    <template v-else
                                        ><img
                                            v-if="workspace.logoUrl"
                                            :src="workspace.logoUrl"
                                            alt=""
                                            class="size-full object-cover"
                                        />
                                        <template v-else>{{
                                            workspaceInitial(workspace.name)
                                        }}</template></template
                                    >
                                </span>
                                <span class="truncate">{{
                                    workspace.name
                                }}</span>
                            </a>
                        </DropdownMenuItem>
                        <div
                            class="pointer-events-none absolute inset-y-0 right-2 flex items-center gap-1"
                        >
                            <button
                                type="button"
                                class="pointer-events-auto flex size-6 cursor-pointer items-center justify-center rounded-md text-(--ds-text-faint) opacity-0 group-hover/row:opacity-100 hover:bg-(--ds-active) hover:text-(--ds-text) focus-visible:opacity-100 focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                :aria-label="
                                    isPinned(workspace)
                                        ? $t('Unpin :name', {
                                              name: String(workspace.name),
                                          })
                                        : $t('Pin :name to the top', {
                                              name: String(workspace.name),
                                          })
                                "
                                :aria-pressed="isPinned(workspace)"
                                :title="
                                    isPinned(workspace)
                                        ? $t('Unpin')
                                        : $t('Pin to the top')
                                "
                                @click.stop.prevent="togglePin(workspace)"
                            >
                                <PinOff
                                    v-if="isPinned(workspace)"
                                    class="hidden size-3.5 group-hover/row:block"
                                    :stroke-width="1.75"
                                />
                                <Pin
                                    class="size-3.5"
                                    :class="{
                                        'fill-current group-hover/row:hidden':
                                            isPinned(workspace),
                                    }"
                                    :stroke-width="1.75"
                                />
                            </button>
                            <Check
                                v-if="workspace.id === current.id"
                                class="size-3.5 shrink-0 text-(--ds-text)"
                                :stroke-width="2"
                            />
                            <span v-else class="size-3.5 shrink-0" />
                        </div>
                    </div>
                </div>

                <div
                    v-if="isNew"
                    class="-mx-1 my-1 h-px bg-edge"
                    role="separator"
                />
                <DropdownMenuItem
                    as-child
                    :class="isNew ? newRow : [row, 'text-(--ds-text-muted)']"
                >
                    <a :href="allWorkspacesUrl">
                        <LayoutGrid
                            :class="[icon, { 'mx-0.5': isNew }]"
                            :stroke-width="1.6"
                        />
                        {{ $t('All workspaces') }}
                    </a>
                </DropdownMenuItem>
                <DropdownMenuItem
                    :class="isNew ? newRow : [row, 'text-(--ds-text-muted)']"
                    @select="creating = true"
                >
                    <Plus
                        :class="[icon, { 'mx-0.5': isNew }]"
                        :stroke-width="1.6"
                    />
                    {{ $t('Create workspace') }}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>

        <CreateWorkspaceDialog v-model:open="creating" :domain="domain" />
    </div>
</template>
