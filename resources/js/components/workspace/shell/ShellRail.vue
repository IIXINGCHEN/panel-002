<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import { useAssistant } from '@/composables/useAssistant';
import { useShellRail } from '@/composables/useShellRail';
import { useWhatsNew } from '@/composables/useWhatsNew';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';

// The new dashboard's side rail: Ask AI, What's new and the docs, then every machine in the
// workspace as one small square in its status colour, so what's down shows from any page.

type RailState = 'online' | 'offline' | 'restart' | 'waiting';
type RailMachine = { id: number; name: string; state: RailState };

const page = usePage<{
    workspace?: { slug: string };
    docsUrl: string;
    rail?: { machines: RailMachine[]; more: number } | null;
}>();
const assistant = useAssistant();
const whatsNew = useWhatsNew();
const { toggle: hide } = useShellRail();

const STATES: Record<RailState, { label: string; tone: string }> = {
    online: { label: trans('Online'), tone: 'bg-status-live' },
    restart: { label: trans('Restart needed'), tone: 'bg-status-pending' },
    offline: { label: trans('Offline'), tone: 'bg-status-down' },
    waiting: { label: trans('Not connected yet'), tone: 'bg-fg-faint/60' },
};

const slug = computed(() => page.props.workspace?.slug ?? '');
const machines = computed(() => page.props.rail?.machines ?? []);
const more = computed(() => page.props.rail?.more ?? 0);
const online = computed(
    () =>
        machines.value.filter(
            (machine) =>
                machine.state === 'online' || machine.state === 'restart',
        ).length,
);
const total = computed(() => machines.value.length + more.value);
const machinesHref = computed(
    () => onWorkspace(machinesRoutes.index(slug.value)).url,
);

function machineHref(id: number): string {
    return onWorkspace(
        machinesRoutes.show({ workspace: slug.value, machine: id }),
    ).url;
}

const button =
    'relative flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] bg-surface-main text-fg-tertiary shadow-panel ring-[0.5px] ring-edge-panel transition-[color,background-color,box-shadow] hover:bg-[color-mix(in_srgb,var(--color-surface-main)_93%,var(--color-fg-primary))] hover:text-fg-primary hover:ring-edge-strong focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <aside
        class="flex h-full w-11 shrink-0 flex-col items-center gap-2 pt-1 pl-2"
        :aria-label="$t('Side bar')"
    >
        <IconTip :label="$t('Ask AI')" hint="⌘J" side="left">
            <button
                type="button"
                :class="[button, assistant.open.value && 'text-fg-primary!']"
                :aria-label="$t('Ask AI')"
                :aria-pressed="assistant.open.value"
                data-test="rail-ask-ai"
                @click="assistant.toggle()"
            >
                <ReIcon name="sparkle" :size="16" />
            </button>
        </IconTip>
        <IconTip :label="$t('What’s new')" side="left">
            <button
                type="button"
                :class="button"
                :aria-label="
                    whatsNew.unread.value
                        ? $t('Something new in What’s new')
                        : $t('What’s new')
                "
                @click="whatsNew.show()"
            >
                <ReIcon name="gift" :size="16" />
                <span
                    v-if="whatsNew.unread.value"
                    class="absolute -top-0.5 -right-0.5 size-2 rounded-full bg-dash-blue ring-2 ring-surface-ground"
                    aria-hidden="true"
                />
            </button>
        </IconTip>
        <IconTip :label="$t('Docs')" side="left">
            <a
                :href="page.props.docsUrl"
                target="_blank"
                rel="noopener"
                :class="button"
                :aria-label="$t('Docs')"
            >
                <ReIcon name="book-open" :size="16" />
            </a>
        </IconTip>

        <div
            v-if="total > 0"
            class="mt-2 flex w-8 flex-col items-center gap-1.5 rounded-[9px] bg-surface-main py-2 shadow-panel ring-[0.5px] ring-edge-panel"
        >
            <Link
                :href="machinesHref"
                class="flex flex-col items-center rounded-[4px] text-fg-muted transition-colors hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                :title="
                    $t(':online of :total online', {
                        online: String(online),
                        total: String(total),
                    })
                "
            >
                <ReIcon name="server" :size="14" />
                <span
                    class="mt-1 text-[10.5px]/3 font-medium tracking-[-0.01em] tabular-nums"
                    >{{ online }}/{{ total }}</span
                >
            </Link>
            <ul class="grid grid-cols-2 gap-[3px]">
                <li v-for="machine in machines" :key="machine.id">
                    <Link
                        :href="machineHref(machine.id)"
                        class="block size-2.5 rounded-[2px] transition-transform duration-150 hover:scale-125 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                        :class="STATES[machine.state].tone"
                        :title="`${machine.name} · ${STATES[machine.state].label}`"
                        :aria-label="`${machine.name}, ${STATES[machine.state].label}`"
                    />
                </li>
            </ul>
            <span
                v-if="more > 0"
                class="text-[10px]/3 text-fg-muted tabular-nums"
                >{{ $t('+:count more', { count: String(more) }) }}</span
            >
        </div>

        <IconTip :label="$t('Hide the side bar')" side="left">
            <button
                type="button"
                class="mt-auto mb-1 flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] text-fg-muted transition-colors hover:bg-surface-ground-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                :aria-label="$t('Hide the side bar')"
                @click="hide()"
            >
                <ReIcon name="sidebar-right" :size="16" />
            </button>
        </IconTip>
    </aside>
</template>
