<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import TagChip from '@/components/tags/TagChip.vue';
import type { Tag } from '@/components/tags/tags';
import { workspacePath } from '@/lib/workspaceRoute';

/** A machine's tags. Each opens the machines that share it. */
const { tags, max = 3 } = defineProps<{ tags: Tag[]; max?: number }>();
</script>

<template>
    <span v-if="tags.length" class="flex min-w-0 items-center gap-1.5">
        <Link
            v-for="tag in tags.slice(0, max)"
            :key="tag.id"
            :href="workspacePath(`/machines?tags=${tag.id}`)"
            class="flex min-w-0 rounded-[6px] hover:brightness-110 focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            :aria-label="$t('Machines tagged :name', { name: tag.name })"
        >
            <TagChip
                :name="tag.name"
                :color="tag.color"
                class="max-w-40! min-w-0 shrink!"
            />
        </Link>
        <span
            v-if="tags.length > max"
            class="shrink-0 text-[12px]/4 text-fg-muted tabular-nums"
            :title="
                tags
                    .slice(max)
                    .map((tag) => tag.name)
                    .join(', ')
            "
            >+{{ tags.length - max }}</span
        >
    </span>
</template>
