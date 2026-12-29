<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import FieldSelect from '@/components/machines/settings/FieldSelect.vue';
import { hint, label } from './styles';
import { runtimeOptions } from './runtimes';
import type { Runtime } from './runtimes';

/** The PHP, Node and other versions an app is built on, one picker each. */
const { runtimes, detected = {} } = defineProps<{
    runtimes: Runtime[];
    /** What the repository asks for, by language. */
    detected?: Record<string, string>;
}>();

const versions = defineModel<Record<string, string>>({ required: true });

function note(runtime: Runtime): string {
    const picked = versions.value[runtime.key];
    if (runtime.versions.find((v) => v.value === picked)?.ended) {
        return trans(':name :version no longer gets security updates.', {
            name: runtime.label,
            version: picked,
        });
    }
    if (detected[runtime.key]) {
        return picked === detected[runtime.key]
            ? trans('Picked from your repository.')
            : trans('Your repository suggests :version.', {
                  version: detected[runtime.key],
              });
    }

    return '';
}
</script>

<template>
    <div class="grid gap-4 sm:grid-cols-2">
        <div
            v-for="runtime in runtimes"
            :key="runtime.key"
            class="flex flex-col gap-1.5"
        >
            <span :class="label">{{
                $t(':name version', { name: runtime.label })
            }}</span>
            <FieldSelect
                :model-value="versions[runtime.key] ?? ''"
                :options="runtimeOptions(runtime)"
                :label="$t(':name version', { name: runtime.label })"
                align="start"
                @update:model-value="
                    (value) =>
                        (versions = { ...versions, [runtime.key]: value })
                "
            />
            <p v-if="note(runtime)" :class="hint">{{ note(runtime) }}</p>
        </div>
    </div>
</template>
