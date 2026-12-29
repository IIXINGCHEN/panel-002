<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashRobot from '@/components/dash/DashRobot.vue';
import SupportReportDialog from '@/components/workspace/settings/SupportReportDialog.vue';
import { onWorkspace, workspacePath } from '@/lib/workspaceRoute';
import { supportReport } from '@/routes/workspace';

const { ticketPath = null } = defineProps<{
    /** Where a ticket is written with the report on it; null when this install has no tickets. */
    ticketPath?: string | null;
}>();

const page = usePage<{ workspace: { slug: string } }>();
const reading = ref(false);

const download = computed(
    () => onWorkspace(supportReport(page.props.workspace.slug)).url,
);
const ticket = computed(() => (ticketPath ? workspacePath(ticketPath) : null));
</script>

<template>
    <div
        id="support-report"
        class="support-report relative isolate mt-4 flex scroll-mt-6 flex-col overflow-hidden rounded-[12px] p-5 text-white sm:min-h-[172px] sm:pr-52"
    >
        <h2 class="text-[17px]/6 font-medium tracking-[-0.02em]">
            {{
                ticket
                    ? $t('Send a support report')
                    : $t('Download a support report')
            }}
        </h2>
        <p class="mt-1 max-w-[54ch] text-[13px]/5 text-pretty text-[#dfe4ff]">
            {{
                $t(
                    'One file with your machines, what failed lately and which monitors are down. Passwords, keys and IP addresses are taken out.',
                )
            }}
        </p>

        <div class="mt-5 flex flex-wrap items-center gap-2 sm:mt-auto sm:pt-5">
            <DashButton
                v-if="ticket"
                :href="ticket"
                class="support-report-main"
                :label="$t('Send to support')"
            />
            <DashButton
                :href="download"
                download
                :class="ticket ? 'support-report-other' : 'support-report-main'"
                :label="$t('Download')"
            />
            <button
                type="button"
                class="h-8 cursor-pointer rounded-[8px] text-[13px]/5 font-medium text-white underline decoration-white/40 underline-offset-4 hover:decoration-white focus-visible:outline-2 focus-visible:outline-white sm:ml-2"
                @click="reading = true"
            >
                {{ $t('See what’s in it') }}
            </button>
        </div>

        <DashRobot
            name="headphones"
            :size="148"
            class="absolute right-7 -bottom-3 -z-10 max-sm:hidden"
        />
    </div>

    <SupportReportDialog v-model:open="reading">
        <template #actions>
            <DashButton :href="download" download :label="$t('Download')" />
            <DashButton
                v-if="ticket"
                :href="ticket"
                variant="primary"
                :label="$t('Send to support')"
            />
        </template>
    </SupportReportDialog>
</template>

<style scoped>
/* The light from the foot of the sidebar, at full strength: the one blue card in settings. */
.support-report {
    background: radial-gradient(
        110% 190% at 8% 120%,
        #5d6ff0 0%,
        #4c5ee6 38%,
        #2f3eb8 72%,
        #1c2678 100%
    );
    box-shadow: inset 0 1px 0 rgb(255 255 255 / 0.16);
}

.support-report :deep(.dash-button.support-report-main) {
    background: #fff;
    color: #090915;
    box-shadow: none;
}

.support-report :deep(.dash-button.support-report-main:hover) {
    background: #eceefb;
}

.support-report :deep(.dash-button.support-report-other) {
    background: rgb(255 255 255 / 0.16);
    color: #fff;
    box-shadow: none;
}

.support-report :deep(.dash-button.support-report-other:hover) {
    background: rgb(255 255 255 / 0.24);
}

.support-report :deep(.dash-button:focus-visible) {
    outline: 2px solid #fff;
    outline-offset: 2px;
}
</style>
