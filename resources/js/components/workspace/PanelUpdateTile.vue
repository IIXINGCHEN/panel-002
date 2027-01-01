<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { SelectMenu } from '@/components/ui/select';
import AppButton from '@/components/workspace/AppButton.vue';
import ReleaseNotesList from '@/components/workspace/ReleaseNotesList.vue';
import ShellCommand from '@/components/workspace/ShellCommand.vue';
import Tile from '@/components/workspace/Tile.vue';
import { suspectRestart, watchForRestart } from '@/composables/usePanelRestart';
import { appButtonClasses } from '@/lib/appButton';
import WhenPicker from '@/components/workspace/WhenPicker.vue';
import { localInput, tomorrowEarly } from '@/lib/localInput';
import { compareVersions } from '@/lib/releaseNotes';
import type { ReleaseNote } from '@/lib/releaseNotes';
import { isAwayStatus } from '@/lib/panelHealth';
import { SolarCopy as Copy, SolarDownload as Download } from '@/lib/solarIcons';
import { timeAgo } from '@/lib/timeAgo';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import panelUpdateRoutes from '@/routes/workspace/panel-update';

export type PanelUpdateState = {
    current: string;
    docker: boolean;
    latest: {
        version: string;
        url: string | null;
        publishedAt: string | null;
    } | null;
    /** The release it runs and every newer one. Older panels don't send it. */
    notes?: ReleaseNote[];
    available: boolean;
    upgrades: string[];
    rollback: string | null;
    checkedAt: string | null;
    reached: boolean;
    updater: boolean;
    update: {
        id: number;
        version: string;
        from: string;
        status: 'requested' | 'running' | 'done' | 'failed' | 'cancelled';
        error: string | null;
        by: string | null;
        runAt: string | null;
        requestedAt: string;
        finishedAt: string | null;
    } | null;
};

const props = defineProps<{ state: PanelUpdateState }>();

const page = usePage<{ workspace: { slug: string } }>();

const state = ref<PanelUpdateState>(props.state);
const error = ref<string | null>(null);
const busy = ref(false);

watch(
    () => props.state,
    (next) => (state.value = next),
);

const pending = computed(
    () =>
        state.value.update?.status === 'requested' ||
        state.value.update?.status === 'running',
);

const scheduled = computed(() =>
    state.value.update?.status === 'requested' && state.value.update.runAt
        ? state.value.update
        : null,
);
const later = ref(false);
const runAt = ref('');

function chooseLater(): void {
    later.value = true;
    runAt.value ||= tomorrowEarly();
}

const selected = ref<string | null>(null);
const versions = computed(() => {
    const { upgrades, rollback } = state.value;
    const options = upgrades.map((version) => ({
        value: version,
        label: version,
    }));
    if (rollback) {
        options.push({
            value: rollback,
            label: `${trans('Roll back')} · ${rollback}`,
        });
    }

    return options;
});
const target = computed(() => selected.value ?? state.value.upgrades[0]);
const rollingBack = computed(
    () => !!target.value && target.value === state.value.rollback,
);

watch(versions, (options) => {
    if (!options.some(({ value }) => value === selected.value)) {
        selected.value = null;
    }
});

// Every release on the way to the chosen one, or the one a step back undoes.
const notes = computed<ReleaseNote[]>(() => {
    const { current, update } = state.value;
    const all = state.value.notes ?? [];
    const to = pending.value ? update?.version : target.value;
    if (!to) return [];
    if (compareVersions(to, current) < 0) {
        return all.filter((note) => note.version === current);
    }

    return all.filter(
        (note) =>
            compareVersions(note.version, current) > 0 &&
            compareVersions(note.version, to) <= 0,
    );
});
const undoing = computed(() => notes.value[0]?.version === state.value.current);

const canUpdate = computed(
    () =>
        versions.value.length > 0 &&
        state.value.docker &&
        state.value.updater &&
        !pending.value,
);

// The updater runs from the server's cron. An install upgraded from before
// 1.4.0 gets it after its nightly backup, or straight away with this.
// `latest`, since an update from the panel pins the version it installed.
const UPDATE_COMMAND =
    'serveros-panel upgrade latest && serveros-panel schedule';

const needsUpdater = computed(
    () =>
        state.value.upgrades.length > 0 &&
        state.value.docker &&
        !state.value.updater &&
        !pending.value,
);

async function copyCommand(): Promise<void> {
    try {
        await navigator.clipboard.writeText(UPDATE_COMMAND);
        toast.success(trans('Command copied'));
    } catch {
        toast.error(
            trans('Could not copy. Select the command and copy it manually.'),
        );
    }
}

const headline = computed(() => {
    const { current, latest, update } = state.value;
    if (scheduled.value) {
        return trans('ServerOS :version', { version: scheduled.value.version });
    }
    if (pending.value && update) {
        return trans('Updating to :version', { version: update.version });
    }
    if (state.value.available && latest) {
        return trans('ServerOS :version is out', { version: latest.version });
    }

    return current === 'dev'
        ? trans('A development build')
        : trans('ServerOS :version', { version: current });
});

const details = computed(() => {
    const { current, latest, update, checkedAt, reached, docker } = state.value;
    if (scheduled.value?.runAt) {
        return [scheduledTime(new Date(scheduled.value.runAt))];
    }
    if (pending.value) {
        return [
            update?.status === 'running'
                ? trans(
                      'Backing up, then restarting on the new version. This page may stop answering for a minute or two, then picks up again by itself.',
                  )
                : trans(
                      'The server starts it within a minute. It backs up first, then the panel restarts.',
                  ),
        ];
    }

    const lines: string[] = [];
    if (current === 'dev') {
        lines.push(trans('This build isn’t updated from here.'));
    } else if (state.value.available) {
        lines.push(trans('This install runs :version.', { version: current }));
    } else if (latest) {
        lines.push(trans('Up to date.'));
    }

    if (checkedAt) {
        lines.push(
            reached
                ? trans('Checked :time.', { time: timeAgo(checkedAt) })
                : trans(
                      'Couldn’t reach GitHub to check :time, so this may be out of date.',
                      { time: timeAgo(checkedAt) },
                  ),
        );
    } else if (current !== 'dev') {
        lines.push(trans('Not checked yet.'));
    }

    if (state.value.available && !docker) {
        lines.push(
            trans(
                'Update it the way it was installed, as in Upgrading in the self-hosting guide.',
            ),
        );
    } else if (needsUpdater.value) {
        lines.push(
            trans(
                'To update now, run this on the server as root. It also turns on the Update button here, which otherwise turns on by itself after the nightly backup.',
            ),
        );
    } else if (state.value.available) {
        lines.push(
            trans(
                'Updating backs up first, then the panel restarts, so it’s unavailable for a minute or two. Your machines get the newest daemon once it’s back.',
            ),
        );
    }

    if (update?.status === 'done' && update.finishedAt) {
        lines.push(
            trans('Updated from :from :time.', {
                from: update.from,
                time: timeAgo(update.finishedAt),
            }),
        );
    } else if (update?.status === 'failed') {
        lines.push(
            trans('The update to :version failed :time: :error', {
                version: update.version,
                time: timeAgo(update.finishedAt ?? update.requestedAt),
                error: update.error ?? '',
            }),
        );
    }

    return lines;
});

async function poll(): Promise<void> {
    const response = await fetch(
        onWorkspace(panelUpdateRoutes.show(page.props.workspace.slug)).url,
        {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        },
    ).catch(() => null);
    // The panel restarting is what this poll is waiting for: no answer, or a
    // proxy's, says it may have gone.
    if (!response || isAwayStatus(response.status)) suspectRestart();
    if (
        response?.ok &&
        response.headers.get('content-type')?.includes('application/json')
    ) {
        const next = (await response.json()) as PanelUpdateState;
        // A rollback can bring back a panel from before the version picker.
        if (!next.upgrades) {
            window.location.reload();

            return;
        }
        if (!busy.value && pending.value) {
            state.value = next;
        }
    }
}

function post(
    url: string,
    data: Record<string, string | boolean> = {},
    restarts = false,
): void {
    router.post(url, data, {
        preserveScroll: true,
        only: ['panelUpdate'],
        onStart: () => {
            busy.value = true;
            error.value = null;
        },
        onError: (errors) =>
            (error.value =
                errors.update ??
                errors.run_at ??
                errors.version ??
                errors.confirm_rollback ??
                null),
        onSuccess: () => {
            // An update that starts now takes the panel down for a minute or two.
            if (restarts) watchForRestart();
            selected.value = null;
            later.value = false;
            runAt.value = '';
        },
        onFinish: () => (busy.value = false),
    });
}

function scheduledTime(date: Date): string {
    return trans('Scheduled for :time.', {
        time: date.toLocaleString(undefined, {
            dateStyle: 'medium',
            timeStyle: 'short',
        }),
    });
}

function cancel(): void {
    if (scheduled.value) {
        post(
            onWorkspace(
                panelUpdateRoutes.cancel([
                    page.props.workspace.slug,
                    scheduled.value.id,
                ]),
            ).url,
        );
    }
}

function update(): void {
    const version = target.value;
    if (!version) {
        return;
    }
    const date = later.value ? new Date(runAt.value) : null;
    if (
        date &&
        (!Number.isFinite(date.getTime()) || localInput(date) !== runAt.value)
    ) {
        error.value = trans('Choose a valid local time.');

        return;
    }
    const message = rollingBack.value
        ? trans(
              'Roll back to :version? Database migrations stay in place and the panel may stop working. Restoring a backup manually overwrites the database and storage.',
              { version },
          )
        : trans(
              'Update ServerOS to :version? It backs up first, and the panel is unavailable for a minute or two while it restarts.',
              { version },
          );
    if (window.confirm(date ? message + ' ' + scheduledTime(date) : message)) {
        post(
            onWorkspace(panelUpdateRoutes.store(page.props.workspace.slug)).url,
            {
                version,
                confirm_rollback: rollingBack.value,
                ...(date && { run_at: date.toISOString() }),
            },
            date === null,
        );
    }
}

function checkNow(): void {
    post(onWorkspace(panelUpdateRoutes.check(page.props.workspace.slug)).url);
}

let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    let lastPoll = 0;
    timer = setInterval(() => {
        if (!pending.value || busy.value || document.hidden) return;

        // Check once a minute while waiting, then follow the restart closely.
        const due = scheduled.value?.runAt;
        const now = Date.now();
        if (due && Date.parse(due) > now && now - lastPoll < 60_000) return;

        lastPoll = now;
        void poll();
    }, 5_000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <Tile
        id="updates"
        :title="$t('Updates')"
        :description="
            $t('This install of ServerOS, and the daemon on your machines.')
        "
        :icon="Download"
    >
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="flex max-w-xl flex-col gap-1">
                <h3 class="text-[13px]/5 font-medium">{{ headline }}</h3>
                <p class="text-[13px]/5 text-(--ds-text-muted)">
                    {{ details.join(' ') }}
                </p>
            </div>
            <AppButton
                v-if="scheduled"
                size="sm"
                :disabled="busy"
                @click="cancel"
            >
                {{ $t('Cancel') }}
            </AppButton>
            <div v-else-if="!pending" class="flex flex-wrap items-center gap-1">
                <a
                    v-if="
                        !notes.length &&
                        state.available &&
                        state.latest?.url &&
                        (!canUpdate || target === state.latest.version)
                    "
                    :href="state.latest.url"
                    target="_blank"
                    rel="noopener"
                    :class="appButtonClasses('quiet', 'sm')"
                >
                    {{ $t('What’s new') }}
                </a>
                <SelectMenu
                    v-if="canUpdate && (versions.length > 1 || state.rollback)"
                    :model-value="target"
                    :options="versions"
                    :aria-label="$t('Version')"
                    :placeholder="$t('Version')"
                    :disabled="busy"
                    :class="appButtonClasses('secondary', 'sm')"
                    @update:model-value="selected = $event"
                />
                <template v-if="canUpdate && target">
                    <div
                        class="ds-segments"
                        role="group"
                        :aria-label="$t('When')"
                    >
                        <button
                            type="button"
                            class="cursor-pointer"
                            :disabled="busy"
                            :aria-pressed="!later"
                            @click="later = false"
                        >
                            {{ $t('Now') }}
                        </button>
                        <button
                            type="button"
                            class="cursor-pointer"
                            :disabled="busy"
                            :aria-pressed="later"
                            @click="chooseLater"
                        >
                            {{ $t('Later') }}
                        </button>
                    </div>
                    <WhenPicker
                        v-if="later"
                        v-model="runAt"
                        :label="$t('Starts')"
                        :min="localInput(new Date(Date.now() + 60000))"
                        :max="localInput(new Date(Date.now() + 30 * 86400000))"
                        :disabled="busy"
                    />
                </template>
                <AppButton
                    v-if="canUpdate && target"
                    size="sm"
                    :variant="rollingBack ? 'danger' : 'primary'"
                    :disabled="busy"
                    @click="update"
                >
                    {{ rollingBack ? $t('Roll back') : $t('Update') }}
                </AppButton>
                <AppButton
                    v-else-if="needsUpdater"
                    size="sm"
                    variant="primary"
                    @click="copyCommand"
                >
                    <Copy class="size-3.5" />
                    {{ $t('Copy command') }}
                </AppButton>
                <AppButton
                    v-if="
                        (!state.available || !state.reached) &&
                        state.current !== 'dev'
                    "
                    size="sm"
                    :disabled="busy"
                    @click="checkNow"
                >
                    {{ $t('Check now') }}
                </AppButton>
            </div>
        </div>
        <div
            v-if="needsUpdater"
            class="mt-3 rounded-[10px] border border-(--ds-border) bg-(--ds-code) px-4 py-3"
        >
            <ShellCommand :command="UPDATE_COMMAND" />
        </div>
        <InputError :message="error ?? undefined" class="mt-3" />
        <div
            v-if="notes.length"
            class="mt-4 flex flex-col gap-3 border-t border-(--ds-divider) pt-4"
        >
            <h3 class="text-[13px]/5 font-medium">
                {{
                    undoing
                        ? $t('What you’d lose by rolling back')
                        : $t('What’s in this update')
                }}
            </h3>
            <ReleaseNotesList :notes="notes" :limit="8" />
        </div>
    </Tile>
</template>
