<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { Group } from '@/components/workspace/settingsNav';

// Whose settings these are: the workspace's, for everyone in it, or your own.
const { groups } = defineProps<{ groups: Group[] }>();

const scopes = computed(() => {
    const mine = groups.find((group) => group.key === 'account');
    const onMine = !!mine?.items.some((item) => item.current);
    const shared = groups.find((group) => group.key === 'workspace');

    return [shared, mine]
        .filter((group): group is Group => !!group?.items.length)
        .map((group) => ({
            key: group.key,
            label: group.label,
            href: group.items[0].href,
            current: (group.key === 'account') === onMine,
        }));
});
</script>

<template>
    <div
        class="flex shrink-0 gap-0.5 rounded-[9px] bg-black/[0.045] p-0.5 dark:bg-white/[0.06]"
    >
        <Link
            v-for="scope in scopes"
            :key="scope.key"
            :href="scope.href"
            class="flex h-7 min-w-0 flex-1 items-center justify-center rounded-[7px] px-2 text-[13px]/5 font-medium tracking-[-0.01em] whitespace-nowrap transition-colors focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
            :class="
                scope.current
                    ? 'bg-white text-fg-primary shadow-[0_1px_2px_rgb(0_0_0/0.12)] dark:bg-white/[0.1] dark:shadow-none'
                    : 'text-fg-tertiary hover:text-fg-primary'
            "
            :aria-current="scope.current ? 'true' : undefined"
            >{{ scope.label }}</Link
        >
    </div>
</template>
