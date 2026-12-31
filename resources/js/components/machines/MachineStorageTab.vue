<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref } from 'vue';
import BoxSection from '@/components/dash/BoxSection.vue';
import DashButton from '@/components/dash/DashButton.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import DiskUsagePanel from '@/components/machines/DiskUsagePanel.vue';
import DockerPanel from '@/components/machines/DockerPanel.vue';
import { bytesLabel, sizePair } from '@/components/machines/machineFormat';
import AutoCleanRow from '@/components/machines/storage/AutoCleanRow.vue';
import DiskSummary from '@/components/machines/storage/DiskSummary.vue';
import FreeSpace from '@/components/machines/storage/FreeSpace.vue';
import SpaceByApp from '@/components/machines/storage/SpaceByApp.vue';
import SpaceByFolder from '@/components/machines/storage/SpaceByFolder.vue';
import { useDiskScan } from '@/components/machines/storage/useDiskScan';
import { timeAgo } from '@/lib/timeAgo';

const props = defineProps<{
    machineId: number;
    machineName: string;
    workspaceSlug: string;
    settingsUrl: string;
    disks: { mount: string; used: number; total: number }[];
    /** Whether its daemon can say what each app and folder takes, or could once it's updated. */
    diskReport: { ready: boolean; update: boolean };
    hasDocker: boolean;
    dockerCleanup: boolean;
    canManage: boolean;
    online: boolean;
}>();

const {
    path,
    scan,
    growth,
    auto,
    loading,
    scanning,
    cleaning,
    problem,
    kept,
    open,
    start,
    clean,
    schedule,
} = useDiskScan(props.machineId, () => props.online);

const by = ref<'app' | 'folder'>('app');

const report = computed(() => scan.value?.report ?? null);
const disk = computed(
    () => props.disks.find((entry) => entry.mount === path.value) ?? null,
);
const picks = computed(() =>
    props.disks.map((entry) => ({
        value: entry.mount,
        label: entry.mount === '/' ? trans('Main disk') : entry.mount,
    })),
);

// The scan's own numbers go with its parts. Until there is one, what the machine reports.
const sizes = computed(() => {
    const from = report.value ? scan.value : null;
    if (from?.total && from.used !== null) {
        return {
            total: from.total,
            used: from.used,
            available: from.available ?? from.total - from.used,
        };
    }

    return disk.value
        ? {
              total: disk.value.total,
              used: disk.value.used,
              available: disk.value.total - disk.value.used,
          }
        : null;
});

const clearable = computed(() =>
    (report.value?.clear ?? []).reduce((sum, row) => sum + row.bytes, 0),
);

function pick(mount: string): void {
    if (mount !== path.value) void open(mount);
}

onMounted(() => {
    if (props.canManage && props.diskReport.ready)
        void open(
            props.disks.some((entry) => entry.mount === '/')
                ? '/'
                : (props.disks[0]?.mount ?? '/'),
        );
});
</script>

<template>
    <div class="flex flex-col gap-3 px-6 py-4 max-sm:px-4">
        <p
            v-if="!canManage"
            class="dash-card px-[18px] py-3 text-[13px]/5 text-fg-muted"
        >
            {{
                $t(
                    'Seeing what’s on the disk needs permission to manage machines.',
                )
            }}
        </p>

        <template v-else-if="diskReport.ready">
            <BoxSection
                icon="database-fill"
                :title="$t('Disk')"
                :meta="
                    report && scan?.scannedAt
                        ? $t('Scanned :when', { when: timeAgo(scan.scannedAt) })
                        : null
                "
                guide="/guides/machines#whats-using-the-disk"
                :guide-label="$t('How to free up space')"
            >
                <template #actions>
                    <FilterPills
                        v-if="picks.length > 1"
                        :model-value="path"
                        :options="picks"
                        :label="$t('Disk')"
                        @update:model-value="pick"
                    />
                    <DashButton
                        icon="history"
                        :label="
                            scanning
                                ? $t('Scanning')
                                : report
                                  ? $t('Scan again')
                                  : $t('Scan the disk')
                        "
                        :loading="scanning"
                        :disabled="!online || cleaning || loading"
                        :title="
                            online ? undefined : $t('The machine is offline.')
                        "
                        @click="start"
                    />
                </template>
                <DiskSummary
                    v-if="sizes"
                    :total="sizes.total"
                    :used="sizes.used"
                    :available="sizes.available"
                    :report="report"
                    :growth="growth"
                    :partial="scan?.partial ?? false"
                    :scanning="scanning || loading"
                />
                <p v-else class="px-[18px] py-4 text-[13px]/5 text-fg-tertiary">
                    {{
                        $t(
                            'No disk to show yet. It appears once the machine reports in.',
                        )
                    }}
                </p>
                <p
                    v-if="problem"
                    class="border-t-[0.5px] border-edge-row px-[18px] py-3 text-[13px]/5 text-pretty text-(--dash-down)"
                    role="alert"
                >
                    {{ problem }}
                </p>
            </BoxSection>

            <template v-if="report && sizes">
                <BoxSection
                    icon="sparkle-fill"
                    :title="$t('Free up space')"
                    :meta="
                        clearable
                            ? $t('Up to :size', { size: bytesLabel(clearable) })
                            : null
                    "
                >
                    <FreeSpace
                        :report="report"
                        :machine-name="machineName"
                        :online="online"
                        :busy="scanning || cleaning"
                        :cleaning="cleaning"
                        :kept="kept"
                        @clean="clean"
                    />
                    <AutoCleanRow
                        v-if="auto"
                        :auto="auto"
                        :keeps-docker="report.keepsDocker"
                        @pick="schedule"
                    />
                </BoxSection>

                <BoxSection
                    icon="layers-fill"
                    :title="$t('What’s taking the space')"
                >
                    <template #actions>
                        <FilterPills
                            v-model="by"
                            :options="[
                                { value: 'app', label: $t('By app') },
                                { value: 'folder', label: $t('By folder') },
                            ]"
                            :label="$t('Show')"
                        />
                    </template>
                    <SpaceByApp
                        v-if="by === 'app'"
                        :apps="report.apps"
                        :workspace-slug="workspaceSlug"
                        :machine-id="machineId"
                    />
                    <SpaceByFolder
                        v-else
                        :key="path"
                        :tree="report.tree"
                        :root="path"
                        :used="sizes.used"
                        :closed="report.closed"
                        :machine-name="machineName"
                    />
                </BoxSection>

                <BoxSection
                    v-if="report.docker"
                    icon="package-fill"
                    :title="$t('Docker images and volumes')"
                    panel-class="px-[18px] pt-3 pb-3.5"
                    classic-class="dash-card flex flex-col gap-3 px-[18px] py-3.5"
                    classic-head="flex"
                >
                    <DockerPanel
                        :key="scan?.jobId"
                        :machine-id="machineId"
                        :can-manage="canManage"
                        :online="online"
                        :cleanup="dockerCleanup"
                        :found="report.docker"
                        @removed="start"
                    />
                </BoxSection>
            </template>
        </template>

        <template v-else>
            <p
                v-if="diskReport.update"
                class="dash-card flex flex-wrap items-center justify-between gap-3 px-[18px] py-3 text-[13px]/5 text-pretty text-fg-secondary"
            >
                {{
                    $t(
                        'Update the ServerOS daemon on this machine to see what each app and folder takes, and to free up space from here.',
                    )
                }}
                <DashButton :label="$t('Update it')" :href="settingsUrl" />
            </p>
            <BoxSection
                icon="database-fill"
                :title="$t('Disk')"
                :meta="
                    sizes
                        ? $t(
                              ':used of :total used',
                              sizePair(sizes.used, sizes.total),
                          )
                        : null
                "
                guide="/guides/machines#whats-using-the-disk"
                :guide-label="$t('How to free up space')"
                panel-class="px-[18px] pt-3 pb-3.5"
                classic-class="dash-card flex flex-col gap-3 px-[18px] py-3.5"
                classic-head="flex"
            >
                <DiskUsagePanel
                    :machine-id="machineId"
                    :can-manage="canManage"
                    :online="online"
                />
            </BoxSection>
            <BoxSection
                v-if="hasDocker"
                icon="package-fill"
                :title="$t('Docker images and volumes')"
                panel-class="px-[18px] pt-3 pb-3.5"
                classic-class="dash-card flex flex-col gap-3 px-[18px] py-3.5"
                classic-head="flex"
            >
                <DockerPanel
                    :machine-id="machineId"
                    :can-manage="canManage"
                    :online="online"
                    :cleanup="dockerCleanup"
                />
            </BoxSection>
        </template>
    </div>
</template>
