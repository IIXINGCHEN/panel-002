<script setup lang="ts">
import { LoaderCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import { trans } from 'laravel-vue-i18n';
import { bytesLabel, sizePair } from '@/components/machines/machineFormat';
import { partColours, partLabel } from '@/components/machines/storage/storage';
import type {
    DiskGrowth,
    DiskReport,
    PartKey,
} from '@/components/machines/storage/storage';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';

const { total, used, available, report, growth, partial, scanning } =
    defineProps<{
        total: number;
        used: number;
        available: number;
        report: DiskReport | null;
        growth: DiskGrowth | null;
        partial: boolean;
        scanning: boolean;
    }>();

const pointed = ref<PartKey | null>(null);

const parts = computed(() =>
    (report?.parts ?? []).map((part) => ({
        ...part,
        label: partLabel(part.key),
        share: share(part.bytes),
    })),
);

function share(bytes: number): string {
    const percent = total ? (bytes / total) * 100 : 0;

    return percent < 1 ? '<1%' : `${Math.round(percent)}%`;
}

const size = computed(() => sizePair(used, total));
// Linux filesystems hold a few percent back, so free and used don't add up to the disk.
const reserved = computed(() => {
    const bytes = total - used - available;

    return bytes > total * 0.01 ? bytesLabel(bytes) : null;
});

const growing = computed(() => {
    if (!growth) return null;
    const size = bytesLabel(growth.bytes);
    const grew = trans('It grew by :size in the last :days days.', {
        size,
        days: String(growth.days),
    });
    if (growth.fullInDays === null) return grew;

    return `${grew} ${
        growth.fullInDays === 1
            ? trans('At that rate it’s full in a day.')
            : trans('At that rate it’s full in about :days days.', {
                  days: String(growth.fullInDays),
              })
    }`;
});
</script>

<template>
    <div class="flex flex-col gap-4 px-[18px] pt-4 pb-[18px]">
        <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-1">
            <p class="flex items-baseline gap-2">
                <span
                    class="text-[24px]/8 font-medium tracking-[-0.02em] text-fg-primary"
                    >{{ bytesLabel(available) }}</span
                >
                <span class="text-[13px]/5 text-fg-tertiary">{{
                    $t('free')
                }}</span>
            </p>
            <p class="text-[13px]/5 text-fg-tertiary tabular-nums">
                {{
                    $t(':used of :total used', {
                        used: size.used,
                        total: size.total,
                    })
                }}
            </p>
        </div>

        <TooltipProvider :delay-duration="60">
            <div
                class="flex h-7 w-full gap-0.5 overflow-hidden rounded-[6px] bg-[#e8eaf5] dark:bg-[#262837]"
                role="group"
                :aria-label="$t('What the space is used for')"
            >
                <template v-if="parts.length">
                    <Tooltip v-for="part in parts" :key="part.key">
                        <TooltipTrigger as-child>
                            <span
                                tabindex="0"
                                role="img"
                                :aria-label="`${part.label}: ${bytesLabel(part.bytes)}, ${part.share}`"
                                class="h-full min-w-[3px] rounded-[4px] transition-opacity duration-150 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring) motion-reduce:transition-none"
                                :class="[
                                    partColours[part.key],
                                    pointed && pointed !== part.key
                                        ? 'opacity-35'
                                        : '',
                                ]"
                                :style="{
                                    width: `${(part.bytes / total) * 100}%`,
                                }"
                                @pointerenter="pointed = part.key"
                                @pointerleave="pointed = null"
                                @focus="pointed = part.key"
                                @blur="pointed = null"
                            />
                        </TooltipTrigger>
                        <TooltipContent class="text-[13px]/5">
                            <span class="font-medium">{{
                                bytesLabel(part.bytes)
                            }}</span>
                            {{ part.label }}
                        </TooltipContent>
                    </Tooltip>
                </template>
                <!-- What the machine reports by itself, until a scan says more. -->
                <span
                    v-else
                    class="h-full rounded-[4px] bg-[#9a9a9a] dark:bg-[#727272]"
                    :class="{
                        'animate-pulse motion-reduce:animate-none': scanning,
                    }"
                    :style="{ width: `${(used / total) * 100}%` }"
                />
            </div>
        </TooltipProvider>

        <ul
            v-if="parts.length"
            class="-mx-2 grid grid-cols-1 gap-x-4 sm:grid-cols-2 xl:grid-cols-4"
        >
            <li
                v-for="part in parts"
                :key="part.key"
                class="flex min-w-0 items-center gap-2 rounded-[6px] px-2 py-1.5 text-[13px]/5 transition-colors duration-150"
                :class="{ 'bg-surface-hover': pointed === part.key }"
                @pointerenter="pointed = part.key"
                @pointerleave="pointed = null"
            >
                <span
                    class="size-2.5 shrink-0 rounded-[3px]"
                    :class="partColours[part.key]"
                    aria-hidden="true"
                />
                <span class="min-w-0 truncate text-fg-secondary">{{
                    part.label
                }}</span>
                <span class="ml-auto shrink-0 text-fg-primary tabular-nums">{{
                    bytesLabel(part.bytes)
                }}</span>
                <span
                    class="w-9 shrink-0 text-right text-fg-muted tabular-nums"
                    >{{ part.share }}</span
                >
            </li>
        </ul>
        <p
            v-else-if="scanning"
            class="flex items-center gap-2 text-[13px]/5 text-fg-tertiary"
        >
            <LoaderCircle
                class="size-3.5 shrink-0 animate-spin motion-reduce:animate-none"
            />
            {{
                $t(
                    'Reading the disk. A big one takes up to a minute, and nothing is changed.',
                )
            }}
        </p>

        <div
            v-if="growing || partial || reserved || report?.held.length"
            class="flex flex-col gap-1.5 text-[13px]/5 text-pretty text-fg-tertiary"
        >
            <p v-if="growing">{{ growing }}</p>
            <p v-for="held in report?.held.slice(0, 3)" :key="held.process">
                {{
                    $t(
                        ':process still holds :size of files that were deleted. Restart it to get the space back.',
                        {
                            process: held.process,
                            size: bytesLabel(held.bytes),
                        },
                    )
                }}
            </p>
            <p v-if="reserved">
                {{
                    $t(
                        'Linux keeps :size back for itself, so a full disk can still be fixed.',
                        { size: reserved },
                    )
                }}
            </p>
            <p v-if="partial">
                {{
                    $t(
                        'The disk is big, so the scan stopped after a minute. Some folders may show less than they hold.',
                    )
                }}
            </p>
        </div>
    </div>
</template>
