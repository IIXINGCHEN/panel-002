<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { ref } from 'vue';
import LayoutThumb from '@/components/explore/LayoutThumb.vue';
import type { Template } from '@/components/explore/NewDashboard.vue';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';

/** The ready-made dashboards. One click makes a copy to change. */
const { templates } = defineProps<{ templates: Template[] }>();

const making = ref<string | null>(null);

function make(key: string): void {
    if (making.value) return;
    making.value = key;
    router.post(
        workspacePath('/monitors/dashboards'),
        { template: key },
        {
            onError: (errors) => toast.error(Object.values(errors)[0] ?? ''),
            onFinish: () => (making.value = null),
        },
    );
}
</script>

<template>
    <ul class="flex flex-col">
        <li
            v-for="one in templates"
            :key="one.key"
            class="border-b-[0.5px] border-edge-row last:border-b-0"
        >
            <button
                type="button"
                class="flex w-full cursor-pointer items-center gap-4 px-5 py-3 text-left transition-colors hover:bg-surface-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring) disabled:cursor-default disabled:opacity-60"
                :disabled="making !== null"
                @click="make(one.key)"
            >
                <LayoutThumb :charts="one.charts" class="w-[92px] shrink-0" />
                <span class="flex min-w-0 flex-1 flex-col">
                    <span
                        class="text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                        >{{ $t(one.name) }}</span
                    >
                    <span class="text-[13px]/5 text-pretty text-fg-tertiary">{{
                        $t(one.about)
                    }}</span>
                </span>
                <LoaderCircle
                    v-if="making === one.key"
                    class="size-4 shrink-0 animate-spin text-fg-muted"
                    :stroke-width="1.8"
                />
            </button>
        </li>
    </ul>
</template>
