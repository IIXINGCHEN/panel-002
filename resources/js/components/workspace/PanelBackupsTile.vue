<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import DashButton from '@/components/dash/DashButton.vue';
import { SelectMenu } from '@/components/ui/select';
import type { SelectMenuOption } from '@/components/ui/select';
import SettingsSection from '@/components/workspace/settings/SettingsSection.vue';
import { onWorkspace } from '@/lib/workspaceRoute';
import panelBackupRoutes from '@/routes/workspace/panel-backups';

export type PanelBackupsState = {
    frequency: 'daily' | 'weekly';
    time: string;
    weekday: number;
    keep: number;
    updater: boolean;
};

const props = defineProps<{ state: PanelBackupsState }>();

const page = usePage<{ workspace: { slug: string } }>();

const form = useForm({
    frequency: props.state.frequency,
    time: props.state.time,
    weekday: props.state.weekday,
    keep: props.state.keep,
});

watch(
    () => props.state,
    (next) => {
        form.defaults({
            frequency: next.frequency,
            time: next.time,
            weekday: next.weekday,
            keep: next.keep,
        });
        form.reset();
    },
);

const frequencies = computed<SelectMenuOption<'daily' | 'weekly'>[]>(() => [
    { value: 'daily', label: trans('Every day') },
    { value: 'weekly', label: trans('Every week') },
]);

// Cron counts Sunday as 0; the list starts on Monday.
const weekdays = computed<SelectMenuOption<number>[]>(() => [
    { value: 1, label: trans('Monday') },
    { value: 2, label: trans('Tuesday') },
    { value: 3, label: trans('Wednesday') },
    { value: 4, label: trans('Thursday') },
    { value: 5, label: trans('Friday') },
    { value: 6, label: trans('Saturday') },
    { value: 0, label: trans('Sunday') },
]);

const hint = computed(() =>
    [
        trans(
            'In the server’s time zone. Each backup has the database, storage and .env.',
        ),
        props.state.updater
            ? trans('The server picks up a change within a minute.')
            : trans(
                  'The server picks up a change after its next backup, or right away with serveros-panel schedule.',
              ),
    ].join(' '),
);

function save(): void {
    form.put(
        onWorkspace(panelBackupRoutes.update(page.props.workspace.slug)).url,
        { preserveScroll: true, only: ['panelBackups'] },
    );
}

const fieldLabel =
    'text-[13px]/5 font-medium tracking-[-0.01em] text-fg-primary';
const select =
    'h-[34px] w-full rounded-[7px] border-[0.5px] border-edge-row bg-surface-field px-2.5 text-[13px]/5 text-fg-primary shadow-[inset_0_1px_2px_rgb(0_0_0/0.4)] transition-colors hover:border-edge-strong';
</script>

<template>
    <SettingsSection
        id="backups"
        icon="zip-fill"
        :title="$t('Backups')"
        guide="/guides/self-hosting#backups"
        :guide-label="$t('What does this back up?')"
        :description="
            $t('When the server backs up ServerOS, and how many it keeps.')
        "
        :padded="false"
    >
        <form
            id="panel-backups-form"
            class="dash-card-row"
            @submit.prevent="save"
        >
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-2">
                    <label for="panel-backups-frequency" :class="fieldLabel">{{
                        $t('How often')
                    }}</label>
                    <SelectMenu
                        id="panel-backups-frequency"
                        v-model="form.frequency"
                        :options="frequencies"
                        :class="select"
                    />
                    <InputError :message="form.errors.frequency" />
                </div>
                <div
                    v-if="form.frequency === 'weekly'"
                    class="flex flex-col gap-2"
                >
                    <label for="panel-backups-weekday" :class="fieldLabel">{{
                        $t('Day')
                    }}</label>
                    <SelectMenu
                        id="panel-backups-weekday"
                        v-model="form.weekday"
                        :options="weekdays"
                        :class="select"
                    />
                    <InputError :message="form.errors.weekday" />
                </div>
                <div class="flex flex-col gap-2">
                    <label for="panel-backups-time" :class="fieldLabel">{{
                        $t('At')
                    }}</label>
                    <div class="dash-field">
                        <input
                            id="panel-backups-time"
                            v-model="form.time"
                            type="time"
                            name="time"
                            required
                        />
                    </div>
                    <InputError :message="form.errors.time" />
                </div>
                <div class="flex flex-col gap-2">
                    <label for="panel-backups-keep" :class="fieldLabel">{{
                        $t('Backups to keep')
                    }}</label>
                    <div class="dash-field">
                        <input
                            id="panel-backups-keep"
                            v-model.number="form.keep"
                            type="number"
                            name="keep"
                            min="1"
                            max="365"
                            required
                        />
                    </div>
                    <InputError :message="form.errors.keep" />
                </div>
            </div>
            <p
                class="text-[12.5px]/[18px] tracking-[-0.005em] text-fg-tertiary"
            >
                {{ hint }}
            </p>
        </form>

        <template #footer>
            <DashButton
                variant="primary"
                type="submit"
                form="panel-backups-form"
                :label="$t('Save')"
                :loading="form.processing"
            />
        </template>
    </SettingsSection>
</template>
