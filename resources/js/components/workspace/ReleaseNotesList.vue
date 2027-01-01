<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { countChanges, releaseDate } from '@/lib/releaseNotes';
import type { ReleaseNote } from '@/lib/releaseNotes';

const props = defineProps<{
    notes: ReleaseNote[];
    /** Lines to show before the rest is folded away. Everything without it. */
    limit?: number;
}>();

const expanded = ref(false);
const total = computed(() => countChanges(props.notes));
// One line over isn't worth a button.
const folded = computed(
    () => !!props.limit && !expanded.value && total.value > props.limit + 1,
);

watch(
    () => props.notes.map((note) => note.version).join(),
    () => (expanded.value = false),
);

const shown = computed(() => {
    if (!folded.value) return props.notes;
    let left = props.limit ?? 0;
    const notes: ReleaseNote[] = [];
    for (const note of props.notes) {
        if (left <= 0) break;
        notes.push({ ...note, changes: note.changes.slice(0, left) });
        left -= Math.max(1, note.changes.length);
    }

    return notes;
});

const name = (note: ReleaseNote): string => {
    const version = note.version.replace(/^v/, '');

    return note.part === 'daemon' ? `serverosd ${version}` : version;
};
</script>

<template>
    <div class="flex flex-col gap-5">
        <section
            v-for="note in shown"
            :key="`${note.part}-${note.version}`"
            class="flex flex-col gap-1.5"
        >
            <header class="flex flex-wrap items-baseline gap-x-2">
                <component
                    :is="note.url ? 'a' : 'span'"
                    :href="note.url ?? undefined"
                    :target="note.url ? '_blank' : undefined"
                    :rel="note.url ? 'noopener' : undefined"
                    class="rounded text-[13px]/5 font-medium text-(--ds-text)"
                    :class="
                        note.url &&
                        'hover:underline hover:underline-offset-4 focus-visible:outline-2 focus-visible:outline-(--ds-ring)'
                    "
                    >{{ name(note) }}</component
                >
                <span class="text-[12px]/5 text-(--ds-text-muted)">{{
                    releaseDate(note.publishedAt)
                }}</span>
                <span
                    v-if="note.security"
                    class="text-[12px]/5 font-medium text-(--ds-red)"
                    >{{ $t('Security fix') }}</span
                >
            </header>
            <p
                v-if="note.intro"
                class="text-[13px]/5 text-pretty text-(--ds-text)"
            >
                {{ note.intro }}
            </p>
            <ul v-if="note.changes.length" class="flex flex-col gap-1">
                <li
                    v-for="(change, index) in note.changes"
                    :key="index"
                    class="flex gap-2.5 text-[13px]/5 text-(--ds-text-secondary)"
                >
                    <span
                        aria-hidden="true"
                        class="mt-2 size-1 shrink-0 bg-(--ds-text-muted)"
                    />
                    <span class="min-w-0 text-pretty wrap-anywhere">{{
                        change
                    }}</span>
                </li>
            </ul>
            <p
                v-else-if="!note.intro"
                class="text-[13px]/5 text-(--ds-text-muted)"
            >
                {{ $t('Small fixes and library updates.') }}
            </p>
        </section>
        <button
            v-if="folded"
            type="button"
            class="w-fit cursor-pointer rounded text-[13px]/5 font-medium text-(--ds-text) underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            @click="expanded = true"
        >
            {{ $t('Show all :count changes', { count: String(total) }) }}
        </button>
    </div>
</template>
