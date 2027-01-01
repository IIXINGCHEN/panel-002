<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import BoxSection from '@/components/dash/BoxSection.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { MachineOverviewData } from '@/components/machines/MachineOverview.vue';
import UpdateRestartsNote from '@/components/machines/UpdateRestartsNote.vue';
import { sendJson } from '@/components/updates/updates';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { errorMessage } from '@/lib/errors';
import { timeAgo } from '@/lib/timeAgo';
import { toast } from '@/lib/toast';
import { listUnits } from '@/lib/updateRestarts';
import type { ScheduledInstall } from '@/lib/updateRestarts';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';
import updatesRoutes from '@/routes/workspace/updates';

const props = defineProps<{
    updates: MachineOverviewData['updates'];
    canManage: boolean;
    connected: boolean;
    machineId: number;
}>();

const emit = defineEmits<{ review: []; scan: [] }>();
const page = usePage<{ workspace: { slug: string } }>();

const and = computed(() => trans('and'));
const scheduled = computed(() => props.updates.scheduled ?? []);
const heldBack = computed(() => props.updates.heldBack ?? []);
const protectedUnits = computed(() => props.updates.protected ?? []);
const known = computed(() => props.updates.restartsKnown ?? false);
const restartsFor = (name: string) =>
    (props.updates.packages.find((p) => p.name === name)?.services ?? []).map(
        (s) => s.unit,
    );

const cancelling = ref<number | null>(null);
async function cancel(install: ScheduledInstall): Promise<void> {
    if (cancelling.value !== null) return;
    cancelling.value = install.id;
    try {
        await sendJson(
            'DELETE',
            onWorkspace(
                updatesRoutes.rollouts.cancel({
                    workspace: page.props.workspace.slug,
                    rollout: install.id,
                }),
            ).url,
        );
        toast.success(trans('Install cancelled.'));
        router.reload({ only: ['overview'] });
    } catch (cause) {
        toast.error(errorMessage(cause));
    } finally {
        cancelling.value = null;
    }
}

const editing = ref(false);
const draft = ref('');
const saving = ref(false);
function edit(): void {
    draft.value = protectedUnits.value.join(', ');
    editing.value = true;
}
async function saveProtected(): Promise<void> {
    if (saving.value) return;
    saving.value = true;
    try {
        await sendJson(
            'PUT',
            onWorkspace(
                machinesRoutes.updates.protect({
                    workspace: page.props.workspace.slug,
                    machine: props.machineId,
                }),
            ).url,
            {
                services: draft.value
                    .split(/[\s,]+/)
                    .map((u) => u.trim())
                    .filter(Boolean),
            },
        );
        editing.value = false;
        router.reload({ only: ['overview'] });
    } catch (cause) {
        toast.error(errorMessage(cause));
    } finally {
        saving.value = false;
    }
}

const { isNew } = useDashboardDesign();
const heading = computed(() => {
    const { count } = props.updates;
    if (count === 0) return trans('Up to date');

    return count === 1
        ? trans('1 update waiting')
        : trans(':count updates waiting', { count: String(count) });
});
const checkedLine = computed(() =>
    [
        props.updates.security
            ? trans(':count for security', {
                  count: String(props.updates.security),
              })
            : null,
        props.updates.checkedAt
            ? trans('Checked :ago', { ago: timeAgo(props.updates.checkedAt) })
            : trans('Not checked yet'),
    ]
        .filter(Boolean)
        .join(' · '),
);
</script>

<template>
    <div class="flex flex-col gap-3 px-6 py-4">
        <BoxSection icon="update-fill" :title="heading" :meta="checkedLine">
            <template v-if="canManage" #actions>
                <DashButton
                    icon="lock-fill"
                    :label="$t('Security scan')"
                    @click="emit('scan')"
                />
                <DashButton
                    icon="update-fill"
                    :label="
                        updates.count
                            ? $t('Review and install')
                            : $t('Check for updates')
                    "
                    :disabled="!connected"
                    @click="emit('review')"
                />
            </template>
            <div
                v-if="updates.count && (updates.mayRestart ?? []).length"
                class="border-t-[0.5px] border-edge-row px-[18px] py-3"
            >
                <UpdateRestartsNote :restarts="updates.mayRestart ?? []" />
            </div>
            <div
                v-if="heldBack.length"
                class="flex flex-col gap-1 border-t-[0.5px] border-edge-row px-[18px] py-2.5 text-[13px]/5"
            >
                <p
                    v-for="held in heldBack"
                    :key="held.name"
                    class="text-status-pending"
                >
                    {{
                        $t('Held back: :name, because it may restart :units', {
                            name: held.name,
                            units: listUnits(held.units, and),
                        })
                    }}
                    <span v-if="held.security" class="text-fg-muted">
                        · {{ $t('security fix, still waiting') }}</span
                    >
                </p>
                <p class="text-[12px]/4 text-fg-muted">
                    {{
                        $t(
                            'Scheduled installs and rollouts leave these out. Install them by hand from Review and install.',
                        )
                    }}
                </p>
            </div>
            <p
                v-if="updates.rebootRequired"
                class="border-t-[0.5px] border-edge-row px-[18px] py-2.5 text-[13px]/5 text-status-pending"
            >
                {{
                    $t(
                        'An installed update waits for a restart. Restart from Review and install when it suits you.',
                    )
                }}
            </p>
            <DashTable
                v-if="updates.packages.length"
                class="border-t-[0.5px] border-edge-row"
            >
                <template #head>
                    <DashTh icon="package-fill" :width="260" first>{{
                        $t('Package')
                    }}</DashTh>
                    <DashTh :drops="1" icon="history" :width="220">{{
                        $t('Installed')
                    }}</DashTh>
                    <DashTh icon="update-fill" :width="220">{{
                        $t('New')
                    }}</DashTh>
                    <DashTh
                        icon="lock-fill"
                        :width="known ? 140 : undefined"
                        :fill="!known"
                        :class="{ 'border-r-0!': !known }"
                        >{{ $t('Kind') }}</DashTh
                    >
                    <DashTh
                        v-if="known"
                        icon="activity-fill"
                        fill
                        class="border-r-0!"
                        >{{ $t('May restart') }}</DashTh
                    >
                </template>
                <DashTr v-for="update in updates.packages" :key="update.name">
                    <DashTd first>
                        <span
                            class="font-medium tracking-[-0.01em] text-fg-primary"
                            >{{ update.name }}</span
                        >
                        <span
                            v-if="(update.archs?.length ?? 0) > 1"
                            class="ml-2 hidden font-ui-mono text-[11px] text-fg-muted sm:inline"
                            >{{ update.archs!.join(', ') }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <span
                            class="max-w-[200px] truncate font-ui-mono text-[12px] text-fg-muted"
                            >{{ update.from ?? '–' }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <span
                            class="max-w-[200px] truncate font-ui-mono text-[12px] text-fg-secondary"
                            >{{ update.to ?? '–' }}</span
                        >
                    </DashTd>
                    <DashTd :class="{ 'border-r-0!': !known }">
                        <StatusBadge
                            v-if="update.security"
                            status="pending"
                            :label="$t('Security')"
                        />
                        <span v-else class="text-fg-muted">{{
                            $t('Regular')
                        }}</span>
                    </DashTd>
                    <DashTd v-if="known" class="border-r-0!">
                        <span
                            class="truncate font-ui-mono text-[12px]"
                            :class="
                                restartsFor(update.name).length
                                    ? 'text-fg-secondary'
                                    : 'text-fg-muted'
                            "
                            >{{
                                restartsFor(update.name).join(', ') || '–'
                            }}</span
                        >
                    </DashTd>
                </DashTr>
            </DashTable>
            <p
                v-if="updates.packages.length < updates.count"
                class="border-t-[0.5px] border-edge-row px-[18px] py-2.5 text-[12px]/4 text-fg-muted"
            >
                {{
                    $t(
                        'Showing :shown of :count. Review and install lists them all.',
                        {
                            shown: String(updates.packages.length),
                            count: String(updates.count),
                        },
                    )
                }}
            </p>
        </BoxSection>

        <BoxSection
            v-if="scheduled.length"
            icon="history"
            :title="$t('Planned installs')"
        >
            <DashTable class="border-t-[0.5px] border-edge-row">
                <template #head>
                    <DashTh icon="history" :width="220" first>{{
                        $t('When')
                    }}</DashTh>
                    <DashTh shrinks icon="package-fill" fill>{{
                        $t('What')
                    }}</DashTh>
                    <DashTh v-if="canManage" :width="120" class="border-r-0!" />
                </template>
                <DashTr v-for="install in scheduled" :key="install.id">
                    <DashTd first>
                        <span class="text-fg-primary tabular-nums">{{
                            install.scheduledFor
                                ? new Date(
                                      install.scheduledFor,
                                  ).toLocaleString()
                                : '–'
                        }}</span>
                    </DashTd>
                    <DashTd>
                        <span class="truncate text-fg-secondary">{{
                            install.everything
                                ? $t('Every waiting update')
                                : install.packages === 1
                                  ? $t('1 update')
                                  : $t(':count updates', {
                                        count: String(install.packages),
                                    })
                        }}</span>
                        <span
                            v-if="install.machines > 1"
                            class="ml-2 text-fg-muted"
                            >{{
                                $t('part of a rollout on :count machines', {
                                    count: String(install.machines),
                                })
                            }}</span
                        >
                    </DashTd>
                    <DashTd v-if="canManage" class="border-r-0!">
                        <DashButton
                            v-if="install.machines === 1"
                            size="sm"
                            :label="$t('Cancel')"
                            :loading="cancelling === install.id"
                            @click="cancel(install)"
                        />
                    </DashTd>
                </DashTr>
            </DashTable>
        </BoxSection>

        <BoxSection
            icon="layers-fill"
            :title="$t('Protected services')"
            guide="/guides/os-updates#protected-services"
            :guide-label="$t('What does protecting do?')"
        >
            <template v-if="canManage && !editing" #actions>
                <DashButton size="sm" :label="$t('Edit')" @click="edit" />
            </template>
            <div
                class="flex flex-col px-[18px] pb-3"
                :class="isNew ? 'pt-3' : '-mt-2.5'"
            >
                <p v-if="!editing" class="text-[13px]/5 text-fg-tertiary">
                    {{
                        protectedUnits.length
                            ? protectedUnits.join(', ')
                            : $t(
                                  'None. Name services that scheduled installs and rollouts mustn’t restart, like postgresql.service.',
                              )
                    }}
                </p>
                <form
                    v-else
                    class="flex flex-wrap items-center gap-2"
                    @submit.prevent="saveProtected"
                >
                    <input
                        v-model="draft"
                        type="text"
                        :aria-label="$t('Protected services')"
                        placeholder="postgresql.service, docker.service"
                        class="h-8 min-w-0 flex-1 rounded-[8px] border border-(--ds-border) bg-(--ds-field) px-2 font-ui-mono text-[12px] outline-none focus-visible:border-(--ds-border-hover)"
                    />
                    <DashButton
                        size="sm"
                        variant="primary"
                        type="submit"
                        :label="$t('Save')"
                        :loading="saving"
                    />
                    <DashButton
                        size="sm"
                        :label="$t('Cancel')"
                        @click="editing = false"
                    />
                </form>
                <p
                    v-if="
                        !editing &&
                        protectedUnits.length &&
                        !known &&
                        updates.count
                    "
                    class="text-[12px]/4 text-fg-muted"
                >
                    {{
                        $t(
                            'This machine’s daemon doesn’t say what updates restart, so nothing is held back. Update it with “sudo serverosd update”.',
                        )
                    }}
                </p>
            </div>
        </BoxSection>
    </div>
</template>
