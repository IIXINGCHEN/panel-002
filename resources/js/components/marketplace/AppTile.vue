<script setup lang="ts">
import BrandLogo from '@/components/dash/BrandLogo.vue';
import TemplateLogo from '@/components/deploy/TemplateLogo.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import type { ReiconName } from '@/components/icons/reicons';

/** An app's icon, or a brand's logo, on a dark rounded tile. */
const {
    icon,
    logo = null,
    initials = null,
    own = undefined,
    size = 60,
} = defineProps<{
    icon?: string;
    logo?: string | null;
    initials?: string | null;
    /** One of the panel's own icons. */
    own?: ReiconName;
    size?: number;
}>();
</script>

<template>
    <!-- Always on the dark tile, so its logo is drawn in its dark-mode colours. -->
    <span
        class="dark flex shrink-0 items-center justify-center bg-linear-to-b from-[#2b2c3e] to-[#1e1f2f] text-[#dfe3ff] shadow-[inset_0_1px_0_rgb(255_255_255/0.12),inset_0_0_0_1px_rgb(255_255_255/0.04),0_1px_3px_rgb(0_0_0/0.4)]"
        :style="{
            width: `${size}px`,
            height: `${size}px`,
            borderRadius: `${Math.round(size * 0.24)}px`,
        }"
        aria-hidden="true"
    >
        <span
            v-if="initials"
            class="font-medium"
            :style="{ fontSize: `${Math.round(size * 0.32)}px` }"
            >{{ initials }}</span
        >
        <ReIcon v-else-if="own" :name="own" :size="Math.round(size * 0.48)" />
        <TemplateLogo
            v-else-if="icon"
            :icon="icon"
            :size="Math.round(size * 0.54)"
        />
        <BrandLogo
            v-else
            :name="logo"
            :size="Math.round(size * 0.5)"
            :titled="false"
        />
    </span>
</template>
