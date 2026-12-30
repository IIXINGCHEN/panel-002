<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ChevronDown, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';
import { destinationKind, machineNames } from './backups';
import type { BackupMachine, Destination } from './backups';

/** The machines that hold data and have no schedule, with one press to back them all up. */
const { machines, destinations } = defineProps<{
    machines: BackupMachine[];
    destinations: Destination[];
}>();

const emit = defineEmits<{ addDestination: [] }>();

const turningOn = ref(false);

const line = computed(() =>
    machines.length === 1
        ? trans(':name holds data and isn’t backed up.', {
              name: machines[0].name,
          })
        : trans(':names hold data and aren’t backed up.', {
              names: machineNames(machines.map((machine) => machine.name)),
          }),
);

const usable = computed(() =>
    destinations.filter(
        (destination) =>
            destination.status !== 'failed' &&
            // A machine can't keep its own backups.
            machines.some((machine) => machine.id !== destination.machineId),
    ),
);

function turnOn(destination: Destination): void {
    router.post(
        workspacePath(`/backup-destinations/${destination.id}/machines`),
        { machines: machines.map((machine) => machine.id) },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['machines', 'destinations', 'summary'],
            onStart: () => (turningOn.value = true),
            onFinish: () => (turningOn.value = false),
            onError: (bag) =>
                toast.error(
                    Object.values(bag)[0] ?? trans('That didn’t save.'),
                ),
        },
    );
}
</script>

<template>
    <div
        class="mx-5 mt-2.5 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-[8px] border-[0.5px] border-edge bg-surface-badge py-2 pr-2 pl-3.5"
    >
        <FilledIcon
            name="upload-fill"
            :size="14"
            class="shrink-0 text-[#b7791f] dark:text-[#f5a833]"
        />
        <p class="min-w-0 grow basis-60 text-[13px]/5 text-fg-primary">
            {{ line }}
        </p>
        <DashButton
            v-if="!usable.length"
            size="sm"
            :icon="Plus"
            :label="$t('Choose where they go')"
            @click="emit('addDestination')"
        />
        <DashButton
            v-else-if="usable.length === 1"
            size="sm"
            :label="
                $t('Back up daily to :name', {
                    name: usable[0].name,
                })
            "
            :loading="turningOn"
            @click="turnOn(usable[0])"
        />
        <DropdownMenu v-else>
            <DropdownMenuTrigger as-child>
                <DashButton size="sm" :loading="turningOn">
                    {{ $t('Back up daily to') }}
                    <ChevronDown class="size-3.5" :stroke-width="2" />
                </DashButton>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" class="min-w-52 font-ui">
                <DropdownMenuItem
                    v-for="destination in usable"
                    :key="destination.id"
                    @select="turnOn(destination)"
                >
                    <BrandLogo
                        v-if="destinationKind(destination).logo"
                        :name="destinationKind(destination).logo"
                        :size="14"
                    />
                    <FilledIcon
                        v-else
                        name="database-fill"
                        :size="14"
                        class="text-fg-muted"
                    />
                    <span class="flex-1 truncate">{{ destination.name }}</span>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    </div>
</template>
