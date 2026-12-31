<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import { bytesLabel } from '@/components/machines/machineFormat';
import type { AutoClean } from '@/components/machines/storage/storage';
import { timeAgo } from '@/lib/timeAgo';

const { auto, keepsDocker } = defineProps<{
    auto: AutoClean;
    keepsDocker: boolean;
}>();

const emit = defineEmits<{ pick: [when: AutoClean['when']] }>();

const options = computed((): { value: AutoClean['when']; label: string }[] => [
    { value: 'off', label: trans('Off') },
    { value: 'weekly', label: trans('Every week') },
    { value: 'full', label: trans('When nearly full') },
]);

const what = computed(() =>
    keepsDocker
        ? trans('It clears package downloads and old logs, and nothing else.')
        : trans(
              'It clears Docker’s build cache, images no container uses, package downloads and old logs, and nothing else.',
          ),
);

const last = computed(() => {
    if (auto.ranAt) {
        const when = timeAgo(auto.ranAt);

        return auto.freed
            ? trans('It last ran :when and freed :size.', {
                  when,
                  size: bytesLabel(auto.freed),
              })
            : trans('It last ran :when. There was hardly anything to clear.', {
                  when,
              });
    }

    return auto.when === 'weekly'
        ? trans('The first clean-up starts within the hour.')
        : null;
});
</script>

<template>
    <div
        class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3 border-t-[0.5px] border-edge-row px-[18px] py-3"
    >
        <div class="flex min-w-0 flex-1 basis-64 flex-col text-[13px]/5">
            <span class="text-fg-primary">{{
                $t('Clear it automatically')
            }}</span>
            <span class="text-pretty text-fg-tertiary">
                {{ what }}
                <template v-if="auto.when === 'full'">
                    {{
                        $t(
                            'It runs while the disk is 85% full or more, once a day at most.',
                        )
                    }}
                </template>
                <template v-if="auto.when !== 'off' && last">
                    {{ last }}
                </template>
            </span>
        </div>
        <FilterPills
            :model-value="auto.when"
            :options="options"
            :label="$t('Clear it automatically')"
            @update:model-value="emit('pick', $event)"
        />
    </div>
</template>
