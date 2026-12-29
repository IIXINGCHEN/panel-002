<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, shallowRef, useId, watch } from 'vue';
import type { Component } from 'vue';
import { useAdminNav } from '@/components/admin/adminNav';
import ReIcon from '@/components/icons/ReIcon.vue';
import type { ReiconName } from '@/components/icons/reicons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';

// The admin's search, from the top bar or ⌘K: jump to a page, or open People, Workspaces or
// Machines already narrowed down to what you typed (their lists read ?q=). When a package gives
// admin a search address (the adminSearch prop), the people, workspaces and machines that match
// show up here as you type, and open straight to their page.

const open = defineModel<boolean>('open', { default: false });

type Command = {
    id: string;
    group: string;
    label: string;
    hint?: string;
    reicon?: ReiconName;
    icon?: Component;
    avatar?: { src: string | null; initial: string };
    run: () => void;
};

type Found = {
    people: {
        id: number;
        name: string;
        email: string;
        avatar: string | null;
    }[];
    workspaces: {
        id: number;
        name: string;
        slug: string;
        owner: string | null;
    }[];
    machines: {
        id: number;
        name: string;
        ip: string | null;
        workspace: string | null;
    }[];
};

const page = usePage<{ adminSearch?: string | null }>();
const nav = useAdminNav();
const query = ref('');
const found = shallowRef<Found | null>(null);
let timer: ReturnType<typeof setTimeout> | undefined;
let asked = 0;

// Ask the server once typing pauses; an answer to an older question is dropped.
watch(query, (value) => {
    clearTimeout(timer);
    const q = value.trim();
    const url = page.props.adminSearch;
    if (!url || q.length < 2) {
        found.value = null;
        return;
    }
    timer = setTimeout(async () => {
        const ask = ++asked;
        try {
            const response = await fetch(`${url}?q=${encodeURIComponent(q)}`, {
                headers: { Accept: 'application/json' },
            });
            if (ask === asked && response.ok) {
                found.value = (await response.json()) as Found;
            }
        } catch {}
    }, 140);
});
const activeIndex = ref(0);
const listId = useId();

watch(open, (value) => {
    if (value) {
        query.value = '';
        activeIndex.value = 0;
    }
});

function go(href: string, external = false): void {
    open.value = false;
    if (external) {
        window.open(href, '_blank', 'noopener');
    } else {
        router.visit(href);
    }
}

const finders = [
    { key: 'people', label: 'People', path: '/admin/users', reicon: 'people' },
    {
        key: 'workspaces',
        label: 'Workspaces',
        path: '/admin/workspaces',
        reicon: 'grid',
    },
    {
        key: 'machines',
        label: 'Machines',
        path: '/admin/machines',
        reicon: 'server',
    },
] as const;

const results = computed<Command[]>(() => {
    const q = query.value.trim();
    const needle = q.toLowerCase();
    const pages = nav.value.all
        .filter(
            ({ leaf, group }) =>
                !needle ||
                `${leaf.label} ${group ?? ''}`.toLowerCase().includes(needle),
        )
        .map(({ leaf, group }) => ({
            id: `page-${leaf.key}`,
            group: 'Pages',
            label: leaf.label,
            hint: group ?? undefined,
            reicon: leaf.reicon,
            icon: typeof leaf.icon === 'string' ? undefined : leaf.icon,
            run: () => go(leaf.href),
        }));
    const tools = nav.value.tools
        .filter((leaf) => needle && leaf.label.toLowerCase().includes(needle))
        .map((leaf) => ({
            id: `tool-${leaf.key}`,
            group: 'Pages',
            label: leaf.label,
            hint: 'Opens in a new tab',
            icon: typeof leaf.icon === 'string' ? undefined : leaf.icon,
            run: () => go(leaf.href, true),
        }));
    const finds = q
        ? finders
              .filter((finder) =>
                  nav.value.all.some(({ leaf }) => leaf.key === finder.key),
              )
              .map((finder) => ({
                  id: `find-${finder.key}`,
                  group: 'Find',
                  label: `${finder.label} matching “${q}”`,
                  reicon: finder.reicon,
                  run: () => go(`${finder.path}?q=${encodeURIComponent(q)}`),
              }))
        : [];

    const records: Command[] = q
        ? [
              ...(found.value?.people ?? []).map((person) => ({
                  id: `person-${person.id}`,
                  group: 'People',
                  label: person.name,
                  hint: person.email,
                  avatar: {
                      src: person.avatar,
                      initial: person.name.charAt(0).toUpperCase(),
                  },
                  run: () => go(`/admin/users/${person.id}`),
              })),
              ...(found.value?.workspaces ?? []).map((workspace) => ({
                  id: `workspace-${workspace.id}`,
                  group: 'Workspaces',
                  label: workspace.name,
                  hint: workspace.owner ?? workspace.slug,
                  reicon: 'grid' as const,
                  run: () => go(`/admin/workspaces/${workspace.id}`),
              })),
              ...(found.value?.machines ?? []).map((machine) => ({
                  id: `machine-${machine.id}`,
                  group: 'Machines',
                  label: machine.name,
                  hint: [machine.ip, machine.workspace]
                      .filter(Boolean)
                      .join(' · '),
                  reicon: 'server' as const,
                  run: () =>
                      go(
                          `/admin/machines?q=${encodeURIComponent(machine.name)}`,
                      ),
              })),
          ]
        : [];

    // With a query, the people and workspaces it finds are usually the point, so they come first.
    return [...records, ...pages, ...tools, ...finds];
});

const grouped = computed(() => {
    const sections: {
        group: string;
        items: { command: Command; index: number }[];
    }[] = [];
    results.value.forEach((command, index) => {
        const section = sections.find((s) => s.group === command.group);
        if (section) {
            section.items.push({ command, index });
        } else {
            sections.push({
                group: command.group,
                items: [{ command, index }],
            });
        }
    });

    return sections;
});

watch(query, () => (activeIndex.value = 0));

function onInputKeydown(event: KeyboardEvent): void {
    const count = results.value.length;
    if (event.key === 'ArrowDown' && count) {
        event.preventDefault();
        activeIndex.value = (activeIndex.value + 1) % count;
    } else if (event.key === 'ArrowUp' && count) {
        event.preventDefault();
        activeIndex.value = (activeIndex.value - 1 + count) % count;
    } else if (event.key === 'Enter') {
        event.preventDefault();
        results.value[activeIndex.value]?.run();
    }
}

const kbd =
    'flex h-[18px] min-w-[18px] items-center justify-center rounded-[5px] border-[0.5px] border-edge-control px-1 font-ui text-[11px]/3.5 text-fg-tertiary';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="ds-modal top-[18%] translate-y-0 gap-0 overflow-hidden p-0 font-ui text-fg-primary sm:max-w-[600px]"
            :show-close-button="false"
        >
            <DialogTitle class="sr-only">Search admin</DialogTitle>
            <DialogDescription class="sr-only">
                Jump to an admin page, or find people, workspaces and machines.
            </DialogDescription>

            <label
                class="flex h-[52px] items-center gap-3 border-b-[0.5px] border-edge-row px-4"
            >
                <ReIcon
                    name="search-outline"
                    :size="17"
                    class="shrink-0 text-fg-muted"
                />
                <span class="sr-only">Search admin</span>
                <input
                    v-model="query"
                    v-focus
                    type="text"
                    role="combobox"
                    aria-expanded="true"
                    :aria-controls="listId"
                    :aria-activedescendant="
                        results.length
                            ? `admin-command-${activeIndex}`
                            : undefined
                    "
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="Search pages, or find a person, workspace or machine…"
                    class="h-full min-w-0 grow bg-transparent text-[14.5px] tracking-[-0.01em] text-fg-primary outline-none placeholder:text-fg-faint"
                    @keydown="onInputKeydown"
                />
            </label>

            <div
                :id="listId"
                role="listbox"
                aria-label="Results"
                class="ds-thin-scroll max-h-[min(420px,56vh)] scroll-py-2 overflow-y-auto p-2"
            >
                <p
                    v-if="results.length === 0"
                    class="px-3 py-10 text-center text-[13px]/5 text-fg-muted"
                >
                    Nothing matches “{{ query }}”.
                </p>

                <div
                    v-for="(section, sectionIndex) in grouped"
                    :key="section.group"
                    :class="{ 'mt-2': sectionIndex > 0 }"
                >
                    <p
                        class="px-2.5 pt-1.5 pb-1 text-[11.5px]/4 font-medium text-fg-muted"
                        aria-hidden="true"
                    >
                        {{ section.group }}
                    </p>
                    <div
                        v-for="{ command, index } in section.items"
                        :id="`admin-command-${index}`"
                        :key="command.id"
                        role="option"
                        :aria-selected="index === activeIndex"
                        class="flex h-9 cursor-pointer items-center gap-3 rounded-[8px] px-2.5 text-[13.5px]/5 tracking-[-0.005em]"
                        :class="
                            index === activeIndex
                                ? 'bg-black/[0.055] text-fg-primary dark:bg-white/[0.075]'
                                : 'text-fg-secondary'
                        "
                        @mousemove="activeIndex = index"
                        @click="command.run()"
                    >
                        <span
                            class="flex size-4 shrink-0 items-center justify-center"
                            :class="
                                index === activeIndex
                                    ? 'text-fg-primary'
                                    : 'text-fg-muted'
                            "
                            aria-hidden="true"
                        >
                            <span
                                v-if="command.avatar"
                                class="flex size-4 items-center justify-center overflow-hidden rounded-full bg-surface-avatar text-[9px]/none font-medium"
                            >
                                <img
                                    v-if="command.avatar.src"
                                    :src="command.avatar.src"
                                    alt=""
                                    class="size-full object-cover"
                                />
                                <template v-else>{{
                                    command.avatar.initial
                                }}</template>
                            </span>
                            <ReIcon
                                v-else-if="command.reicon"
                                :name="command.reicon"
                                :size="16"
                            />
                            <component
                                :is="command.icon"
                                v-else-if="command.icon"
                                class="size-4"
                                :stroke-width="1.6"
                            />
                        </span>
                        <span class="min-w-0 truncate">{{
                            command.label
                        }}</span>
                        <span
                            v-if="command.hint"
                            class="ml-auto min-w-0 shrink truncate pl-3 text-[12px]/4 text-fg-muted"
                        >
                            {{ command.hint }}
                        </span>
                    </div>
                </div>
            </div>

            <div
                class="flex h-10 items-center gap-4 border-t-[0.5px] border-edge-row px-4 text-[11.5px]/4 text-fg-muted pointer-coarse:hidden"
                aria-hidden="true"
            >
                <span class="flex items-center gap-1.5">
                    <kbd :class="kbd">↑</kbd><kbd :class="kbd">↓</kbd> Move
                </span>
                <span class="flex items-center gap-1.5">
                    <kbd :class="kbd">↵</kbd> Open
                </span>
                <span class="ml-auto flex items-center gap-1.5">
                    <kbd :class="kbd">Esc</kbd> Close
                </span>
            </div>
        </DialogContent>
    </Dialog>
</template>
