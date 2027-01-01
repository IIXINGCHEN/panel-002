<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { brandMark } from '@/lib/brandLogos';

/** After the brand guide's machine labels: a machine's name paired with who hosts it, and a line on how it is. */
defineProps<{
    name: string;
    provider?: string | null;
    iconUrl?: string | null;
    /** Left out for a machine with no page yet. */
    href?: string | null;
    offline?: boolean;
}>();
</script>

<template>
    <span class="flex min-w-0 items-center gap-3">
        <span
            class="tile machine-tile"
            :class="offline && 'opacity-80 brightness-125 grayscale'"
            aria-hidden="true"
        >
            <img v-if="iconUrl" :src="iconUrl" alt="" />
            <BrandLogo
                v-else-if="provider && brandMark(provider)"
                :name="provider"
                :size="18"
                :titled="false"
            />
            <FilledIcon v-else name="machines-fill" :size="18" />
        </span>
        <span class="flex min-w-0 flex-col">
            <Link
                v-if="href"
                :href="href"
                class="truncate text-[14px]/5 font-medium tracking-[-0.015em] text-fg-primary underline-offset-4 hover:underline focus-visible:underline focus-visible:outline-none"
                :title="name"
                @click.stop
                >{{ name }}</Link
            >
            <span
                v-else
                class="truncate text-[14px]/5 font-medium tracking-[-0.015em] text-fg-primary"
                >{{ name }}</span
            >
            <span class="truncate text-[12px]/4 text-fg-tertiary">
                <span
                    v-if="provider && provider !== 'Other'"
                    class="machine-provider"
                    >{{ provider }} ·
                </span>
                <slot />
            </span>
        </span>
    </span>
</template>

<style scoped>
.tile {
    display: flex;
    flex-shrink: 0;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    background: #e9ebf6;
    clip-path: polygon(0 0, 100% 0, 100% 76%, 76% 100%, 0 100%);
    color: #090915;
}

:global(.dark .machine-tile) {
    background: #24263d;
    color: #f7f8fe;
}

.tile img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
</style>
