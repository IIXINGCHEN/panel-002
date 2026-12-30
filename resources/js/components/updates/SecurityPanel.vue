<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { workspacePath } from '@/lib/workspaceRoute';
import { machineOnline, severityLabel } from './updates';
import type { SecurityFocus, UpdatesMachine } from './updates';

/** One package's known vulnerabilities, where "Needs attention" links to: what they are, who has them and the fix. */
const { focus, machines, canManage, installable } = defineProps<{
    focus: SecurityFocus;
    machines: UpdatesMachine[];
    canManage: boolean;
    /** An update that fixes it is waiting on at least one machine. */
    installable: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });
defineEmits<{ install: []; all: [] }>();

const byId = computed(() => new Map(machines.map((m) => [m.id, m])));
const affected = computed(() =>
    focus.machines.flatMap((row) => {
        const machine = byId.value.get(row.id);

        return machine
            ? [{ ...row, machine, online: machineOnline(machine) }]
            : [];
    }),
);

const title = computed(() =>
    focus.fixes.count === 1
        ? trans('1 security problem in :package', { package: focus.package })
        : trans(':count security problems in :package', {
              count: String(focus.fixes.count),
              package: focus.package,
          }),
);

const line = computed(() =>
    focus.fixes.count === 1
        ? trans('Updating :package fixes it.', { package: focus.package })
        : trans('Updating :package fixes them.', {
              package: focus.package,
          }),
);

const installLabel = computed(() =>
    affected.value.length === 1
        ? trans('Update :package on :machine', {
              package: focus.package,
              machine: affected.value[0].machine.name,
          })
        : trans('Update :package on :count machines', {
              package: focus.package,
              count: String(affected.value.length),
          }),
);
</script>

<template>
    <Sheet v-model:open="open">
        <SheetContent
            side="right"
            class="workspace-panel ds-modal inset-y-2 right-2 flex h-auto w-[calc(100%-1rem)] flex-col gap-0 overflow-hidden rounded-[14px] p-0 font-ui text-fg-primary sm:max-w-[520px]"
        >
            <header class="pt-5 pr-12 pb-5 pl-5">
                <SheetTitle
                    class="text-[17px]/6 font-semibold tracking-[-0.015em] text-pretty"
                    >{{ title }}</SheetTitle
                >
                <SheetDescription class="mt-0.5 text-[13.5px]/5 text-fg-muted">
                    {{ line }}
                </SheetDescription>
            </header>

            <div class="min-h-0 flex-1 overflow-y-auto border-t border-edge">
                <section class="px-5 py-4">
                    <h3 class="text-[13px]/5 font-medium text-fg-muted">
                        {{ $t('What’s wrong') }}
                    </h3>
                    <ul class="divide-y divide-edge">
                        <li
                            v-for="cve in focus.fixes.cves"
                            :key="cve.cve"
                            class="py-3 last:pb-0"
                        >
                            <p class="text-[13.5px]/5 text-pretty">
                                {{ cve.title ?? cve.cve }}
                            </p>
                            <p
                                class="mt-1 flex flex-wrap items-center gap-x-2 text-[12.5px]/5 text-fg-muted"
                            >
                                <span
                                    :class="
                                        cve.severity === 'critical'
                                            ? 'text-status-down'
                                            : cve.severity === 'high'
                                              ? 'text-status-pending'
                                              : ''
                                    "
                                    >{{ severityLabel(cve.severity)
                                    }}{{
                                        cve.cvss
                                            ? ` ${cve.cvss.toFixed(1)}`
                                            : ''
                                    }}</span
                                >
                                <span
                                    v-if="cve.exploited"
                                    class="text-status-down"
                                    >{{ $t('Being used in attacks') }}</span
                                >
                                <a
                                    :href="cve.url"
                                    target="_blank"
                                    rel="noopener"
                                    class="underline decoration-edge-control underline-offset-3 hover:text-fg-primary"
                                    >{{ cve.cve }}</a
                                >
                            </p>
                        </li>
                    </ul>
                    <p
                        v-if="focus.fixes.count > focus.fixes.cves.length"
                        class="pt-3 text-[12.5px]/5 text-fg-muted"
                    >
                        {{
                            $t('And :count more.', {
                                count: String(
                                    focus.fixes.count - focus.fixes.cves.length,
                                ),
                            })
                        }}
                    </p>
                </section>

                <section class="border-t border-edge px-5 py-4">
                    <h3 class="text-[13px]/5 font-medium text-fg-muted">
                        {{ $t('Machines that have it') }}
                    </h3>
                    <ul class="divide-y divide-edge">
                        <li
                            v-for="row in affected"
                            :key="row.id"
                            class="flex items-center gap-3 py-3 last:pb-0"
                        >
                            <BrandLogo
                                :name="row.machine.provider"
                                :size="16"
                            />
                            <div class="min-w-0 flex-1">
                                <p class="flex items-baseline gap-2">
                                    <Link
                                        :href="
                                            workspacePath(
                                                `/machines/${row.id}/system-updates`,
                                            )
                                        "
                                        class="truncate text-[13.5px]/5 font-medium hover:underline hover:underline-offset-3"
                                        >{{ row.machine.name }}</Link
                                    >
                                    <span
                                        v-if="!row.online"
                                        class="shrink-0 text-[12.5px]/5 text-fg-muted"
                                        >{{ $t('Offline') }}</span
                                    >
                                </p>
                                <p
                                    v-if="row.installed || row.fixedBy"
                                    class="flex min-w-0 flex-wrap items-center gap-x-1.5 font-ui-mono text-[12px]/5 text-fg-muted"
                                >
                                    <span v-if="row.installed">{{
                                        row.installed
                                    }}</span>
                                    <ArrowRight
                                        v-if="row.installed && row.fixedBy"
                                        class="size-3"
                                        :aria-label="$t('to')"
                                    />
                                    <span
                                        v-if="row.fixedBy"
                                        class="text-fg-secondary"
                                        >{{ row.fixedBy }}</span
                                    >
                                </p>
                            </div>
                        </li>
                    </ul>
                </section>
            </div>

            <footer
                class="flex flex-wrap items-center gap-2 border-t border-edge px-5 py-4"
            >
                <DashButton
                    v-if="canManage && installable"
                    variant="primary"
                    :label="installLabel"
                    @click="$emit('install')"
                />
                <DashButton
                    :label="$t('See all security updates')"
                    @click="$emit('all')"
                />
            </footer>
        </SheetContent>
    </Sheet>
</template>
