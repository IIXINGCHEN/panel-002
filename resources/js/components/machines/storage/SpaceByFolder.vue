<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import { bytesLabel } from '@/components/machines/machineFormat';
import type { DiskNode } from '@/components/machines/storage/storage';

const { tree, root, used, closed, machineName } = defineProps<{
    tree: DiskNode[];
    /** The disk's own folder: / or where it's mounted. */
    root: string;
    used: number;
    /** Docker's image folder: it's in the list, and its layers mean nothing by name. */
    closed: string | null;
    machineName: string;
}>();

const at = ref(root);

type Row = {
    key: string;
    name: string;
    bytes: number;
    icon: FilledIconName;
    note: string | null;
    opens: string | null;
};

const byPath = computed(() => new Map(tree.map((node) => [node.path, node])));

function parentOf(path: string): string {
    return path.slice(0, path.lastIndexOf('/')) || '/';
}

const inside = computed(() => {
    const map = new Map<string, DiskNode[]>();
    for (const node of tree) {
        const parent = parentOf(node.path);
        map.set(parent, [...(map.get(parent) ?? []), node]);
    }

    return map;
});

// A new scan may not have the folder they were in any more.
watch([() => tree, () => root], () => {
    if (at.value !== root && !byPath.value.has(at.value)) at.value = root;
});

const total = computed(() =>
    at.value === root ? used : (byPath.value.get(at.value)?.bytes ?? 0),
);

const rows = computed<Row[]>(() => {
    const children = (inside.value.get(at.value) ?? []).toSorted(
        (a, b) => b.bytes - a.bytes,
    );
    const listed: Row[] = children.map((node) => {
        const docker = node.path === closed;

        return {
            key: node.path,
            name: node.path.slice(node.path.lastIndexOf('/') + 1),
            bytes: node.bytes,
            icon: docker
                ? 'package-fill'
                : node.file
                  ? 'file-fill'
                  : 'folder-fill',
            note: docker ? trans('Docker’s images and build cache') : null,
            opens:
                !docker && !node.file && inside.value.has(node.path)
                    ? node.path
                    : null,
        };
    });
    const rest =
        total.value - children.reduce((sum, node) => sum + node.bytes, 0);
    if (rest >= 1024 ** 2) {
        listed.push({
            key: '',
            name: children.length
                ? trans('Everything smaller')
                : trans('Lots of small files'),
            bytes: rest,
            icon: 'layers-fill',
            note: null,
            opens: null,
        });
    }

    return listed;
});

const crumbs = computed(() => {
    const below = at.value.slice(root === '/' ? 1 : root.length + 1);
    const names = at.value === root ? [] : below.split('/');
    const start = root === '/' ? '' : root;

    return [
        { path: root, name: root === '/' ? machineName : root },
        ...names.map((name, index) => ({
            path: `${start}/${names.slice(0, index + 1).join('/')}`,
            name,
        })),
    ];
});
</script>

<template>
    <div class="border-t-[0.5px] border-edge-row">
        <nav
            class="flex min-h-10 flex-wrap items-center gap-x-1 border-b-[0.5px] border-edge-row px-3 py-1.5"
            :aria-label="$t('Folder')"
        >
            <template v-for="(crumb, index) in crumbs" :key="crumb.path">
                <span
                    v-if="index > 0"
                    class="text-[13px]/5 text-fg-faint"
                    aria-hidden="true"
                    >/</span
                >
                <button
                    type="button"
                    class="max-w-56 cursor-pointer truncate rounded-[5px] px-1.5 py-0.5 text-[13px]/5 transition-colors duration-150 hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                    :class="
                        index === crumbs.length - 1
                            ? 'text-fg-primary'
                            : 'text-fg-tertiary hover:text-fg-primary'
                    "
                    :aria-current="
                        index === crumbs.length - 1 ? 'location' : undefined
                    "
                    @click="at = crumb.path"
                >
                    {{ crumb.name }}
                </button>
            </template>
            <span
                class="ml-auto px-2 text-[13px]/5 text-fg-tertiary tabular-nums"
                >{{ bytesLabel(total) }}</span
            >
        </nav>
        <ul>
            <li
                v-for="row in rows"
                :key="row.key"
                class="border-b-[0.5px] border-edge-row last:border-b-0"
            >
                <component
                    :is="row.opens ? 'button' : 'div'"
                    :type="row.opens ? 'button' : undefined"
                    class="flex min-h-11 w-full items-center gap-3 px-5 py-2 text-left text-[13px]/5"
                    :class="
                        row.opens
                            ? 'cursor-pointer transition-colors duration-150 hover:bg-surface-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)'
                            : ''
                    "
                    @click="row.opens && (at = row.opens)"
                >
                    <FilledIcon
                        :name="row.icon"
                        :size="15"
                        class="text-fg-muted"
                    />
                    <span class="flex min-w-0 flex-1 items-baseline gap-2">
                        <span
                            class="truncate"
                            :class="
                                row.key ? 'text-fg-primary' : 'text-fg-tertiary'
                            "
                            :title="row.key || undefined"
                            >{{ row.name }}</span
                        >
                        <span
                            v-if="row.note"
                            class="truncate text-fg-muted max-sm:hidden"
                            >{{ row.note }}</span
                        >
                    </span>
                    <span
                        class="h-2 w-40 shrink-0 overflow-hidden rounded-full max-md:w-16"
                        aria-hidden="true"
                    >
                        <span
                            class="block h-full min-w-[3px] rounded-full"
                            :class="
                                row.key
                                    ? 'bg-[#4c5ee6] dark:bg-[#7181ee]'
                                    : 'bg-[#c4c4c4] dark:bg-[#4a4a4a]'
                            "
                            :style="{
                                width: `${total ? (row.bytes / total) * 100 : 0}%`,
                            }"
                        />
                    </span>
                    <span
                        class="w-16 shrink-0 text-right text-fg-primary tabular-nums"
                        >{{ bytesLabel(row.bytes) }}</span
                    >
                    <FilledIcon
                        name="chevron-right"
                        :size="13"
                        class="text-fg-muted"
                        :class="{ invisible: !row.opens }"
                    />
                </component>
            </li>
        </ul>
    </div>
</template>
