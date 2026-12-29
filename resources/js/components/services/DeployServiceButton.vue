<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import IconTip from '@/components/workspace/IconTip.vue';
import type { WorkspaceAccess } from '@/types';

/** Deploys to the one machine that is online, or asks which of them. */
const { machines, deployEnabled } = defineProps<{
    machines: { id: number; name: string; connection: string }[];
    deployEnabled: boolean;
}>();

const emit = defineEmits<{ deploy: [machineId: number] }>();

const page = usePage<{ workspaceAccess: WorkspaceAccess | null }>();
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);
const targets = computed(() =>
    canManage.value && deployEnabled
        ? machines.filter((machine) =>
              ['online', 'degraded'].includes(machine.connection),
          )
        : [],
);

// Why it's off, so hovering it says what to do instead of nothing.
const blocked = computed<{ label: string; hint: string } | null>(() => {
    if (targets.value.length) return null;
    if (!canManage.value) {
        return {
            label: trans('Your role can’t deploy here'),
            hint: trans('Ask an owner or admin of the workspace.'),
        };
    }
    if (!deployEnabled) {
        return {
            label: trans('Deploying isn’t set up on this panel yet'),
            hint: trans('The panel needs its daemon gateway to send commands.'),
        };
    }

    if (!machines.every((machine) => machine.connection === 'offline')) {
        return {
            label: trans('Deploying needs a machine that is online'),
            hint: '',
        };
    }

    return machines.length === 1
        ? {
              label: trans(':name is offline', { name: machines[0].name }),
              hint: trans('Bring it back online to deploy.'),
          }
        : {
              label: trans('All :count machines are offline', {
                  count: String(machines.length),
              }),
              hint: trans('Bring one back online to deploy.'),
          };
});
</script>

<template>
    <DropdownMenu v-if="targets.length > 1">
        <DropdownMenuTrigger as-child>
            <DashButton
                variant="primary"
                :icon="Plus"
                :label="$t('Deploy service')"
            />
        </DropdownMenuTrigger>
        <DropdownMenuContent class="ds-modal min-w-48 font-ui" align="end">
            <DropdownMenuLabel
                class="text-[11.5px]/4 font-medium text-fg-muted"
            >
                {{ $t('Deploy to') }}
            </DropdownMenuLabel>
            <DropdownMenuItem
                v-for="machine in targets"
                :key="machine.id"
                @select="emit('deploy', machine.id)"
            >
                <span class="truncate">{{ machine.name }}</span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
    <IconTip
        v-else-if="blocked"
        :label="blocked.label"
        :hint="blocked.hint"
        align="end"
        stays
    >
        <span
            tabindex="0"
            class="inline-flex cursor-not-allowed rounded-[8px] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
            :aria-label="`${$t('Deploy service')}: ${blocked.label}`"
        >
            <DashButton
                variant="primary"
                :icon="Plus"
                :label="$t('Deploy service')"
                class="pointer-events-none"
                disabled
                tabindex="-1"
            />
        </span>
    </IconTip>
    <DashButton
        v-else
        variant="primary"
        :icon="Plus"
        :label="$t('Deploy service')"
        @click="emit('deploy', targets[0].id)"
    />
</template>
