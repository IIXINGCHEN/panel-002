<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashCheckbox from '@/components/dash/DashCheckbox.vue';
import { bytesLabel } from '@/components/machines/machineFormat';
import { clearDetail, clearLabel } from '@/components/machines/storage/storage';
import type {
    Clearable,
    ClearKey,
    DiskReport,
} from '@/components/machines/storage/storage';
import type { Picked } from '@/components/machines/storage/useDiskScan';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';

const { report, machineName, online, busy, cleaning, kept } = defineProps<{
    report: DiskReport;
    machineName: string;
    online: boolean;
    /** A scan or a clean-up is running, so what's listed may be about to change. */
    busy: boolean;
    cleaning: boolean;
    kept: string[];
}>();

const emit = defineEmits<{ clean: [picked: Picked] }>();

const NAMES = 6;

const picked = ref<ClearKey[]>([]);
const confirming = ref(false);

// Another scan is another list: only what's safe starts ticked.
watch(
    () => report,
    (next) => {
        picked.value = next.clear
            .filter((row) => row.safe)
            .map((row) => row.key);
        confirming.value = false;
    },
    { immediate: true },
);

const chosen = computed(() =>
    report.clear.filter((row) => picked.value.includes(row.key)),
);
const size = computed(() =>
    bytesLabel(chosen.value.reduce((sum, row) => sum + row.bytes, 0)),
);

function toggle(key: ClearKey): void {
    picked.value = picked.value.includes(key)
        ? picked.value.filter((other) => other !== key)
        : [...picked.value, key];
}

function names(row: Clearable): string {
    const shown = row.names.slice(0, NAMES).join(', ');
    const more = row.names.length - NAMES;

    return more > 0
        ? trans(':names and :count more', { names: shown, count: String(more) })
        : shown;
}

function clean(): void {
    confirming.value = false;
    const has = (key: ClearKey) => picked.value.includes(key);
    emit('clean', {
        what: chosen.value
            .map((row) => row.key)
            .filter((key) => key !== 'images' && key !== 'build_cache'),
        images: has('images')
            ? (report.clear.find((row) => row.key === 'images')?.ids ?? [])
            : [],
        build_cache: has('build_cache'),
    });
}
</script>

<template>
    <div>
        <p
            v-if="!report.clear.length"
            class="px-[18px] py-4 text-[13px]/5 text-pretty text-fg-tertiary"
        >
            {{
                $t(
                    'Nothing to clear. Everything big on this disk is in use. If it’s nearly full, look at what takes the space below, or get a bigger disk.',
                )
            }}
        </p>
        <template v-else>
            <ul>
                <li
                    v-for="row in report.clear"
                    :key="row.key"
                    class="border-b-[0.5px] border-edge-row"
                >
                    <label
                        class="group/row flex cursor-pointer items-start gap-3 px-[18px] py-3 transition-colors duration-150 hover:bg-surface-hover"
                    >
                        <span class="flex h-5 items-center">
                            <DashCheckbox
                                :model-value="picked.includes(row.key)"
                                :label="clearLabel(row)"
                                @update:model-value="toggle(row.key)"
                            />
                        </span>
                        <span class="flex min-w-0 flex-1 flex-col">
                            <span class="text-[13px]/5 text-fg-primary">{{
                                clearLabel(row)
                            }}</span>
                            <span
                                class="text-[13px]/5 text-pretty text-fg-tertiary"
                                >{{ clearDetail(row.key) }}</span
                            >
                            <span
                                v-if="row.names.length"
                                class="mt-0.5 truncate font-ui-mono text-[12px]/5 text-fg-muted"
                                :title="row.names.join(', ')"
                                >{{ names(row) }}</span
                            >
                        </span>
                        <span
                            class="shrink-0 text-[13px]/5 text-fg-primary tabular-nums"
                            >{{ bytesLabel(row.bytes) }}</span
                        >
                    </label>
                </li>
            </ul>
            <div
                class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 px-[18px] py-3"
            >
                <p class="text-[13px]/5 text-pretty text-fg-tertiary">
                    {{
                        $t(
                            'Your apps, their data and your backups are never touched.',
                        )
                    }}
                </p>
                <DashButton
                    variant="primary"
                    class="max-sm:w-full"
                    :label="
                        cleaning
                            ? $t('Clearing…')
                            : chosen.length
                              ? $t('Free up :size', { size })
                              : $t('Free up space')
                    "
                    :loading="cleaning"
                    :disabled="busy || !online || !chosen.length"
                    :title="online ? undefined : $t('The machine is offline.')"
                    @click="confirming = true"
                />
            </div>
        </template>
        <p
            v-if="report.keepsDocker || kept.length"
            class="border-t-[0.5px] border-edge-row px-[18px] py-3 text-[13px]/5 text-pretty text-fg-tertiary"
        >
            <template v-if="kept.length">
                {{ $t('Some of it was kept: :why.', { why: kept.join(', ') }) }}
            </template>
            <template v-if="report.keepsDocker">
                {{
                    $t(
                        'This machine’s policy keeps its Docker images and build cache, so they aren’t listed here.',
                    )
                }}
            </template>
        </p>

        <Dialog v-model:open="confirming">
            <DialogContent
                class="workspace-panel ds-modal gap-0 p-0 font-ui text-fg-primary sm:max-w-md"
            >
                <form class="flex flex-col gap-4 p-5" @submit.prevent="clean">
                    <div class="flex flex-col gap-1 pr-6">
                        <DialogTitle
                            class="text-[15px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                            >{{
                                $t('Free up :size on :machine?', {
                                    size,
                                    machine: machineName,
                                })
                            }}</DialogTitle
                        >
                        <DialogDescription
                            class="text-[13px]/5 text-pretty text-fg-tertiary"
                        >
                            {{
                                $t(
                                    'This can’t be undone. Your apps keep running, and their data stays.',
                                )
                            }}
                        </DialogDescription>
                    </div>
                    <ul
                        class="max-h-[40vh] overflow-y-auto rounded-[8px] border-[0.5px] border-edge-card"
                    >
                        <li
                            v-for="row in chosen"
                            :key="row.key"
                            class="flex items-start justify-between gap-4 border-t-[0.5px] border-edge-row px-3 py-2 text-[13px]/5 first:border-t-0"
                        >
                            <span class="flex min-w-0 flex-col">
                                <span class="text-fg-primary">{{
                                    clearLabel(row)
                                }}</span>
                                <span
                                    v-if="row.names.length"
                                    class="font-ui-mono text-[12px]/5 wrap-anywhere text-fg-muted"
                                    >{{ names(row) }}</span
                                >
                            </span>
                            <span
                                class="shrink-0 text-fg-secondary tabular-nums"
                                >{{ bytesLabel(row.bytes) }}</span
                            >
                        </li>
                    </ul>
                    <div class="flex justify-end gap-2">
                        <DashButton
                            :label="$t('Cancel')"
                            @click="confirming = false"
                        />
                        <DashButton
                            variant="primary"
                            type="submit"
                            :label="$t('Free up :size', { size })"
                        />
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
