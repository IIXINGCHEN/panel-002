<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

// The link at the end of a section's title on Home, to the page with all of it.
defineProps<{ href: string; label: string }>();
</script>

<template>
    <Link
        :href="href"
        class="rounded-[4px] text-[13px]/5 text-fg-muted transition-colors hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
        >{{ label }}</Link
    >
</template>
