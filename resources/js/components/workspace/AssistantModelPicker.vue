<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted } from 'vue';
import AiModelPicker from '@/components/integrations/AiModelPicker.vue';
import { useAssistant } from '@/composables/useAssistant';
import { onWorkspace } from '@/lib/workspaceRoute';
import settingsRoutes from '@/routes/workspace/settings';

const props = defineProps<{ mode: 'button' | 'note' }>();

const page = usePage<{ workspace: { slug: string } }>();
const mcpHref = computed(
    () => onWorkspace(settingsRoutes.mcp(page.props.workspace.slug)).url,
);

const { model, modelOptions, loadModels, streaming } = useAssistant();

onMounted(() => void loadModels());

const value = computed<string>({
    get() {
        const options = modelOptions.value ?? [];
        const pick = model.value;
        if (pick) {
            const [provider, ...rest] = pick.split(':');
            const option = options.find((o) => o.provider === provider);
            if (option?.models.some((m) => m.id === rest.join(':')))
                return pick;
        }
        return options[0] ? `${options[0].provider}:${options[0].default}` : '';
    },
    set(next: string) {
        model.value = next || null;
    },
});

const current = computed(() => {
    const [provider, ...rest] = value.value.split(':');
    const id = rest.join(':');
    const option = modelOptions.value?.find((o) => o.provider === provider);

    return option?.models.find((m) => m.id === id)?.label ?? id;
});

const groups = computed(() =>
    (modelOptions.value ?? []).map((option) => ({
        label: trans('Your :provider key', { provider: option.label }),
        name: option.label,
        options: option.models.map((m) => ({
            value: `${option.provider}:${m.id}`,
            label: m.label,
            id: m.id,
            hint: m.id === option.default ? trans('default') : undefined,
        })),
    })),
);

const focusRing =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <AiModelPicker
        v-if="props.mode === 'button' && modelOptions?.length"
        v-model="value"
        :groups="groups"
        :label="$t('Model: :model', { model: current })"
        :disabled="streaming"
        align="end"
        side="top"
        width="w-72"
    >
        <template #trigger="{ controls }">
            <button
                type="button"
                class="flex h-8 max-w-[220px] min-w-0 cursor-pointer items-center gap-1 rounded-[7px] px-2 text-[12px]/4 text-(--ds-text-muted) hover:bg-(--ds-hover) hover:text-(--ds-text) disabled:cursor-default disabled:opacity-60"
                :class="focusRing"
                :disabled="streaming"
                aria-haspopup="listbox"
                :aria-controls="controls"
                :title="$t('Model: :model', { model: current })"
                :aria-label="$t('Model: :model', { model: current })"
            >
                <span class="truncate">{{ current }}</span>
                <ChevronDown class="size-3 shrink-0" :stroke-width="2" />
            </button>
        </template>
    </AiModelPicker>

    <template
        v-else-if="
            props.mode === 'note' && modelOptions && !modelOptions.length
        "
    >
        {{ ' ' + $t('Runs on ServerOS AI.') + ' ' }}
        <Link
            :href="mcpHref"
            class="underline decoration-(--ds-text-muted)/50 underline-offset-2 hover:text-(--ds-text)"
            >{{ $t('Use your own key') }}</Link
        >
        {{ ' ' + $t('to pick a model.') + ' ' }}
    </template>
</template>
