<script setup lang="ts">
import AppTile from '@/components/marketplace/AppTile.vue';

type App = { slug: string; name: string; icon: string };

defineProps<{ apps: App[] }>();
const emit = defineEmits<{ open: [slug: string] }>();
</script>

<template>
    <!-- Eight across, then four: both divide what it is given, so no row is left short. -->
    <ul class="grid grid-cols-4 gap-x-2 gap-y-5 @min-[720px]:grid-cols-8">
        <li v-for="app in apps" :key="app.slug" class="min-w-0">
            <button
                type="button"
                class="flex w-full cursor-pointer flex-col items-center gap-2.5 rounded-[12px] text-center transition-transform duration-150 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-(--ds-ring) active:scale-[0.97]"
                @click="emit('open', app.slug)"
            >
                <AppTile :icon="app.icon" />
                <span
                    class="w-full truncate text-[13px]/[18px] text-fg-primary"
                    >{{ app.name }}</span
                >
            </button>
        </li>
    </ul>
</template>
