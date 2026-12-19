<script setup lang="ts">
// The column beside a page's main content (Usage, links, backups, ...). On wide
// screens it stays in view while the main column scrolls, and scrolls by itself
// when it is taller than the window. The layout sets --rail-offset to the space
// above and below the scrolling area. On narrow screens it stacks below.
defineOptions({ inheritAttrs: false });
</script>

<template>
    <div
        class="w-full shrink-0 border-edge-tabs max-xl:border-t-[0.5px] xl:w-[316px] xl:border-l-[0.5px]"
    >
        <aside
            v-bind="$attrs"
            class="flex flex-col gap-[22px] p-5 xl:sticky xl:top-0 xl:max-h-[calc(100dvh-var(--rail-offset,7rem))] xl:overflow-y-auto"
        >
            <slot />
        </aside>
    </div>
</template>
