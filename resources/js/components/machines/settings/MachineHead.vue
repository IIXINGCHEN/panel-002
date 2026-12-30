<script setup lang="ts">
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashTab from '@/components/dash/DashTab.vue';
import DashTabs from '@/components/dash/DashTabs.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import MachineTabCount from '@/components/machines/MachineTabCount.vue';
import { machineChips } from '@/components/machines/machineFormat';
import { machineStatus, machineTabs } from '@/components/machines/machineTabs';
import type { Machine } from '@/components/machines/machines';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';

const props = defineProps<{
    machine: Machine;
    workspaceSlug: string;
    settingsUrl: string;
    updatesWaiting?: number;
}>();

const machineBase = computed(
    () =>
        onWorkspace(
            machinesRoutes.show({
                workspace: props.workspaceSlug,
                machine: props.machine.id!,
            }),
        ).url,
);

const tabs = computed(() =>
    machineTabs(
        (props.machine.inventory?.services ?? []).filter(
            (service) => !service.hidden,
        ).length,
        props.updatesWaiting ?? 0,
    ),
);
const status = computed(() => machineStatus(props.machine));

// The new dashboard's header has the name and status, so they aren't repeated here.
const { isNew } = useDashboardDesign();
</script>

<template>
    <template v-if="isNew">
        <h1 class="sr-only">{{ machine.name }}</h1>
        <StatusBadge
            class="self-start px-4 pt-4 pb-3 sm:px-6 md:hidden"
            :status="status.status"
            :label="status.label"
        />
    </template>
    <div v-else class="flex flex-wrap items-center gap-3 px-6 pt-5 pb-4">
        <img
            v-if="machine.iconUrl"
            :src="machine.iconUrl"
            alt=""
            class="size-7 shrink-0 rounded-[7px] border-[0.5px] border-edge-card object-cover"
        />
        <h1
            class="min-w-0 truncate text-[20px]/7 font-medium tracking-[-0.02em] text-fg-primary"
        >
            {{ machine.name }}
        </h1>
        <StatusBadge :status="status.status" :label="status.label" />
        <span class="grow" />
        <span
            v-for="chip in machineChips(machine)"
            :key="chip.key"
            class="flex h-[26px] items-center gap-1.5 rounded-full border-[0.5px] border-(color:--light-dc) bg-(color:--light-f4) px-2.5 text-[12px]/4 font-medium tracking-[-0.005em] whitespace-nowrap text-fg-secondary dark:border-(color:--dark-30) dark:bg-(color:--dark-20)"
        >
            <BrandLogo v-if="chip.logo" :name="chip.logo" :size="12" />
            {{ chip.label }}
        </span>
    </div>

    <DashTabs data-machine-tabs>
        <DashTab
            v-for="item in tabs"
            :key="item.key"
            :label="item.label"
            :icon="item.icon"
            :href="`${machineBase}/${item.key}`"
        >
            <template v-if="item.count" #suffix>
                <MachineTabCount :tab="item" />
            </template>
        </DashTab>
        <DashTab
            :label="$t('Settings')"
            icon="settings-fill"
            :href="settingsUrl"
            active
        />
    </DashTabs>
</template>
