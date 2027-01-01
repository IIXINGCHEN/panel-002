<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { Sparkles } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import { useAssistant } from '@/composables/useAssistant';
import { issueHref } from '@/components/home/home';
import type { HealthIssue } from '@/lib/healthIssues';
import { onWorkspace, workspacePath } from '@/lib/workspaceRoute';
import issueRoutes from '@/routes/workspace/issues';

const { issues, canDismiss } = defineProps<{
    issues: HealthIssue[];
    canDismiss: boolean;
}>();

const page = usePage<{
    workspace: { slug: string; url: string };
    workspaceBase?: string | null;
}>();
const assistant = useAssistant();

const SHOWN = 4;
const expanded = ref(false);
const shown = computed(() =>
    expanded.value ? issues : issues.slice(0, SHOWN),
);
const dismissing = ref<string[]>([]);

function href(path: string): string {
    if (/^https?:\/\//.test(path)) {
        return issueHref(path, page.props.workspace.url);
    }
    const base = page.props.workspaceBase ?? '';
    if (base && path.startsWith(`${base}/`)) {
        return path;
    }

    return workspacePath(path);
}

function dismiss(ids: string[]): void {
    dismissing.value = ids;
    router.post(
        onWorkspace(issueRoutes.dismiss(page.props.workspace.slug)).url,
        { ids },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['issues'],
            onFinish: () => (dismissing.value = []),
        },
    );
}

const tone: Record<HealthIssue['severity'], string> = {
    critical: 'bg-status-down',
    warning: 'bg-status-pending',
    notice: 'bg-fg-faint',
};

function since(iso: string | null): string | null {
    if (!iso) return null;
    const seconds = Math.max(
        0,
        Math.round((Date.now() - new Date(iso).getTime()) / 1000),
    );
    if (seconds < 60) return trans('just now');
    if (seconds < 3600) return `${Math.floor(seconds / 60)} min`;
    if (seconds < 86400) return `${Math.floor(seconds / 3600)} h`;

    return `${Math.floor(seconds / 86400)} d`;
}
</script>

<template>
    <DashTray icon="info-fill" :title="$t('Needs attention')">
        <template #meta>{{ issues.length }}</template>
        <template v-if="canDismiss && issues.length > 1" #actions>
            <button
                type="button"
                class="cursor-pointer rounded-md text-[13px]/5 tracking-[-0.005em] text-fg-muted transition-colors hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring) disabled:opacity-50"
                :disabled="dismissing.length > 0"
                @click="dismiss(issues.map((issue) => issue.id))"
            >
                {{ $t('Mark all as read') }}
            </button>
        </template>
        <ul class="divide-y divide-edge">
            <li
                v-for="issue in shown"
                :key="issue.id"
                class="relative flex items-center gap-3 px-4 py-3 transition-colors hover:bg-surface-hover max-sm:flex-wrap max-sm:items-start max-sm:gap-y-2.5"
            >
                <span
                    class="flex size-5 shrink-0 items-center justify-center"
                    :aria-label="issue.severity"
                >
                    <span
                        class="size-2 rounded-full"
                        :class="tone[issue.severity]"
                    />
                </span>
                <Link
                    :href="href(issue.href)"
                    class="flex min-w-0 flex-1 flex-col items-start text-left after:absolute after:inset-0 focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-(--ds-ring)"
                >
                    <span
                        class="max-w-full text-[13px]/5 font-medium wrap-anywhere text-fg-primary sm:truncate"
                    >
                        {{ issue.title }}
                        <span
                            v-if="since(issue.since)"
                            class="ml-1 font-normal text-fg-muted tabular-nums"
                            >{{ since(issue.since) }}</span
                        >
                    </span>
                    <span
                        class="max-w-full text-[12px]/4 text-pretty wrap-anywhere text-fg-tertiary"
                    >
                        {{ issue.detail }}
                    </span>
                </Link>
                <!-- On a phone the buttons go under the words, which need the whole row. -->
                <div
                    class="relative flex shrink-0 items-center gap-1.5 max-sm:w-full max-sm:pl-8"
                >
                    <DashButton
                        v-if="issue.ask"
                        size="sm"
                        :icon="Sparkles"
                        :label="$t('Fix with Ask AI')"
                        :disabled="assistant.streaming.value"
                        class="max-md:hidden!"
                        @click="assistant.askAbout(issue.ask)"
                    />
                    <DashButton
                        size="sm"
                        :href="href(issue.href)"
                        :label="issue.action"
                    />
                    <DashButton
                        v-if="canDismiss"
                        size="sm"
                        icon="check"
                        :disabled="dismissing.includes(issue.id)"
                        :title="$t('Mark as read')"
                        :aria-label="
                            $t('Mark as read: :title', {
                                title: String(issue.title),
                            })
                        "
                        @click="dismiss([issue.id])"
                    />
                </div>
            </li>
        </ul>
        <button
            v-if="issues.length > SHOWN"
            type="button"
            class="w-full cursor-pointer border-t-[0.5px] border-edge px-4 py-2.5 text-left text-[12px]/4 font-medium text-fg-tertiary transition-colors hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            @click="expanded = !expanded"
        >
            {{
                expanded
                    ? $t('Show fewer')
                    : $t('Show :value more', {
                          value: String(issues.length - SHOWN),
                      })
            }}
        </button>
    </DashTray>
</template>
