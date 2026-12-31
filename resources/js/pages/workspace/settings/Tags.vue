<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Check, Ellipsis, Plus, Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import TagChip from '@/components/tags/TagChip.vue';
import { colorLabel, scopeOf, tagColorVar } from '@/components/tags/tags';
import type { Tag, TagColor } from '@/components/tags/tags';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { SelectMenu } from '@/components/ui/select';
import AppButton from '@/components/workspace/AppButton.vue';
import DangerButton from '@/components/workspace/DangerButton.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import Tile from '@/components/workspace/Tile.vue';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import tagRoutes from '@/routes/workspace/tags';
import type { Workspace } from '@/types';

type Row = Tag & { machines: number; projects: number };

const props = defineProps<{
    workspace: Workspace;
    canManage: boolean;
    colors: string[];
    tags: Row[];
}>();

const query = ref('');
const shown = computed(() => {
    const needle = query.value.trim().toLowerCase();
    if (!needle) return props.tags;

    return props.tags.filter((tag) =>
        [tag.name, tag.description ?? '']
            .join(' ')
            .toLowerCase()
            .includes(needle),
    );
});

/* New and edit share one dialog. */
const open = ref(false);
const editing = ref<Row | null>(null);
const name = ref('');
const color = ref('gray');
const description = ref('');
const saving = ref(false);
const errors = ref<Record<string, string>>({});

function newTag(): void {
    editing.value = null;
    name.value = '';
    color.value = props.colors[0] ?? 'gray';
    description.value = '';
    errors.value = {};
    open.value = true;
}

function edit(tag: Row): void {
    editing.value = tag;
    name.value = tag.name;
    color.value = tag.color;
    description.value = tag.description ?? '';
    errors.value = {};
    open.value = true;
}

const typedScope = computed(() => scopeOf(name.value));

function save(): void {
    const payload = {
        name: name.value.trim(),
        color: color.value,
        description: description.value.trim() || null,
    };
    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (saving.value = true),
        onFinish: () => (saving.value = false),
        onError: (bag: Record<string, string>) => (errors.value = bag),
        onSuccess: () => (open.value = false),
    };
    if (editing.value) {
        router.patch(
            onWorkspace(
                tagRoutes.update({
                    workspace: props.workspace.slug,
                    tag: editing.value.id,
                }),
            ).url,
            payload,
            options,
        );
    } else {
        router.post(
            onWorkspace(tagRoutes.store(props.workspace.slug)).url,
            payload,
            options,
        );
    }
}

/* Merge one tag into another. */
const merging = ref<Row | null>(null);
const mergeInto = ref<number | null>(null);
const mergeBusy = ref(false);
const mergeError = ref<string | undefined>();

const mergeOptions = computed(() =>
    props.tags
        .filter((tag) => tag.id !== merging.value?.id)
        .map((tag) => ({ value: tag.id, label: tag.name })),
);
const mergeTarget = computed(
    () => props.tags.find((tag) => tag.id === mergeInto.value) ?? null,
);

function startMerge(tag: Row): void {
    merging.value = tag;
    mergeInto.value = null;
    mergeError.value = undefined;
}

function merge(): void {
    if (!merging.value || mergeInto.value === null) return;
    router.post(
        onWorkspace(
            tagRoutes.merge({
                workspace: props.workspace.slug,
                tag: merging.value.id,
            }),
        ).url,
        { into: mergeInto.value },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (mergeBusy.value = true),
            onFinish: () => (mergeBusy.value = false),
            onError: (bag) =>
                (mergeError.value =
                    bag.into ??
                    Object.values(bag)[0] ??
                    trans('That didn’t work.')),
            onSuccess: () => (merging.value = null),
        },
    );
}

/* Delete. */
const removing = ref<Row | null>(null);
const removeBusy = ref(false);

function remove(): void {
    if (!removing.value) return;
    router.delete(
        onWorkspace(
            tagRoutes.destroy({
                workspace: props.workspace.slug,
                tag: removing.value.id,
            }),
        ).url,
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (removeBusy.value = true),
            onFinish: () => (removeBusy.value = false),
            onError: (bag) =>
                toast.error(
                    Object.values(bag)[0] ?? trans('That didn’t work.'),
                ),
            onSuccess: () => (removing.value = null),
        },
    );
}

function count(n: number, one: string, many: string): string {
    return n === 1 ? trans(one) : trans(many, { count: String(n) });
}

const th = 'px-3 py-2.5 text-left text-[12px]/4 font-medium max-sm:px-2';
const labelClass = 'text-[13px]/5 font-medium text-(--ds-text-muted)';
</script>

<template>
    <Head :title="$t('Tags')" />

    <div class="flex flex-col">
        <Tile
            :title="$t('Tags')"
            guide="/guides/tags"
            :guide-label="$t('What are tags for?')"
            :description="
                $t(
                    'Label machines and projects, then filter by them. Policies and status pages can follow a tag.',
                )
            "
            icon="tag-fill"
            :padded="false"
        >
            <template v-if="canManage" #actions>
                <AppButton size="sm" @click="newTag">
                    <Plus class="size-3.5" :stroke-width="2" />
                    {{ $t('New tag') }}
                </AppButton>
            </template>

            <div
                v-if="!tags.length"
                class="flex flex-col items-center gap-1 px-5 py-10 text-center"
            >
                <p class="text-[13.5px]/5 font-medium">
                    {{ $t('No tags yet') }}
                </p>
                <p class="max-w-sm text-[13px]/5 text-(--ds-text-muted)">
                    {{
                        canManage
                            ? $t(
                                  'Make one here, or add one to a machine or project. Something like client-acme or team:infra.',
                              )
                            : $t(
                                  'Someone who manages machines can make them here.',
                              )
                    }}
                </p>
                <AppButton
                    v-if="canManage"
                    size="sm"
                    class="mt-3"
                    @click="newTag"
                >
                    <Plus class="size-3.5" :stroke-width="2" />
                    {{ $t('New tag') }}
                </AppButton>
            </div>

            <template v-else>
                <div
                    v-if="tags.length > 8"
                    class="border-b border-(--ds-divider) px-5 py-2.5"
                >
                    <label
                        class="flex h-8 max-w-xs items-center gap-2 rounded-[8px] border border-(--ds-border-strong) bg-(--ds-field) px-2.5"
                    >
                        <Search
                            class="size-3.5 shrink-0 text-(--ds-text-muted)"
                            :stroke-width="1.6"
                        />
                        <span class="sr-only">{{ $t('Search tags') }}</span>
                        <input
                            v-model="query"
                            class="min-w-0 grow bg-transparent text-[13px]/4 outline-none placeholder:text-(--ds-text-faint)"
                            :placeholder="$t('Search tags')"
                            spellcheck="false"
                            autocomplete="off"
                        />
                    </label>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-[13px]/5 sm:min-w-[560px]">
                        <thead>
                            <tr class="text-(--ds-text-muted)">
                                <th :class="[th, 'pl-5 max-sm:pl-4']">
                                    {{ $t('Tag') }}
                                </th>
                                <th :class="[th, 'max-sm:hidden']">
                                    {{ $t('Description') }}
                                </th>
                                <th :class="[th, 'text-right']">
                                    {{ $t('Machines') }}
                                </th>
                                <th :class="[th, 'text-right']">
                                    {{ $t('Projects') }}
                                </th>
                                <th :class="[th, 'w-10 pr-5 max-sm:pr-2']">
                                    <span class="sr-only">{{
                                        $t('Actions')
                                    }}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="tag in shown"
                                :key="tag.id"
                                class="border-t border-(--ds-divider)"
                            >
                                <td
                                    class="px-3 py-2.5 pl-5 max-sm:px-2 max-sm:pl-4"
                                >
                                    <TagChip
                                        :name="tag.name"
                                        :color="tag.color"
                                    />
                                </td>
                                <td
                                    class="max-w-72 truncate px-3 py-2.5 text-(--ds-text-secondary) max-sm:hidden"
                                    :title="tag.description ?? undefined"
                                >
                                    <span v-if="tag.description">{{
                                        tag.description
                                    }}</span>
                                    <span v-else class="text-(--ds-text-faint)"
                                        >–</span
                                    >
                                </td>
                                <td
                                    class="px-3 py-2.5 text-right text-(--ds-text-secondary) tabular-nums max-sm:px-2"
                                >
                                    {{ tag.machines }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-right text-(--ds-text-secondary) tabular-nums max-sm:px-2"
                                >
                                    {{ tag.projects }}
                                </td>
                                <td
                                    class="px-3 py-1.5 pr-5 text-right max-sm:px-1 max-sm:pr-2"
                                >
                                    <DropdownMenu v-if="canManage">
                                        <DropdownMenuTrigger as-child>
                                            <AppButton
                                                size="sm"
                                                variant="quiet"
                                                :aria-label="
                                                    $t('Actions for :name', {
                                                        name: tag.name,
                                                    })
                                                "
                                            >
                                                <Ellipsis class="size-4" />
                                            </AppButton>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            class="ds-modal min-w-44 font-ui"
                                            align="end"
                                        >
                                            <DropdownMenuItem
                                                @select="edit(tag)"
                                            >
                                                {{ $t('Edit') }}
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                :disabled="tags.length < 2"
                                                @select="startMerge(tag)"
                                            >
                                                {{ $t('Merge into…') }}
                                            </DropdownMenuItem>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                variant="destructive"
                                                @select="removing = tag"
                                            >
                                                {{ $t('Delete') }}
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </td>
                            </tr>
                            <tr v-if="!shown.length">
                                <td
                                    colspan="5"
                                    class="px-5 py-8 text-center text-(--ds-text-muted)"
                                >
                                    {{ $t('No tags match.') }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>

            <p
                class="border-t border-(--ds-divider) px-5 py-3 text-[12.5px]/4.5 text-(--ds-text-muted)"
            >
                {{
                    $t(
                        'A name like team:infra is scoped: something has one team tag at most, so adding team:web takes its place.',
                    )
                }}
            </p>
        </Tile>
    </div>

    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 overflow-hidden p-0 font-ui text-foreground sm:max-w-md"
        >
            <form class="flex min-w-0 flex-col" @submit.prevent="save">
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">
                        {{ editing ? $t('Edit tag') : $t('New tag') }}
                    </DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            editing && editing.machines + editing.projects > 0
                                ? $t(
                                      'Changes show on the :machines and :projects that have it.',
                                      {
                                          machines: count(
                                              editing.machines,
                                              '1 machine',
                                              ':count machines',
                                          ),
                                          projects: count(
                                              editing.projects,
                                              '1 project',
                                              ':count projects',
                                          ),
                                      },
                                  )
                                : $t(
                                      'Add it to machines and projects from their pages or lists.',
                                  )
                        }}
                    </DialogDescription>
                </div>

                <div class="flex flex-col gap-4 p-5">
                    <div class="flex flex-col gap-1.5">
                        <label for="tag-name" :class="labelClass">
                            {{ $t('Name') }}
                        </label>
                        <Input
                            id="tag-name"
                            v-model="name"
                            maxlength="100"
                            :placeholder="$t('client-acme')"
                            autocomplete="off"
                            spellcheck="false"
                            required
                        />
                        <p
                            v-if="typedScope"
                            class="text-[12px]/4 text-(--ds-text-muted)"
                        >
                            {{
                                $t(
                                    'Scoped: something can have one :scope tag at most.',
                                    { scope: typedScope },
                                )
                            }}
                        </p>
                        <InputError :message="errors.name" />
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <span id="tag-color-label" :class="labelClass">{{
                            $t('Color')
                        }}</span>
                        <div
                            role="radiogroup"
                            aria-labelledby="tag-color-label"
                            class="flex flex-wrap gap-1.5"
                        >
                            <button
                                v-for="option in colors"
                                :key="option"
                                type="button"
                                role="radio"
                                :aria-checked="color === option"
                                :aria-label="colorLabel(option as TagColor)"
                                :title="colorLabel(option as TagColor)"
                                class="flex size-7 cursor-pointer items-center justify-center rounded-full border-2 transition-colors focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                                :class="
                                    color === option
                                        ? 'border-(--ds-text)'
                                        : 'border-transparent hover:border-(--ds-border-hover)'
                                "
                                @click="color = option"
                            >
                                <span
                                    class="flex size-5 items-center justify-center rounded-full text-white"
                                    :style="{
                                        background: tagColorVar(option),
                                    }"
                                >
                                    <Check
                                        v-if="color === option"
                                        class="size-3"
                                        :stroke-width="3"
                                    />
                                </span>
                            </button>
                        </div>
                        <InputError :message="errors.color" />
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <label for="tag-description" :class="labelClass">
                            {{ $t('Description') }}
                            <span class="font-normal text-(--ds-text-faint)">{{
                                $t('(optional)')
                            }}</span>
                        </label>
                        <Input
                            id="tag-description"
                            v-model="description"
                            maxlength="200"
                            :placeholder="$t('Servers we run for Acme')"
                            autocomplete="off"
                        />
                        <InputError :message="errors.description" />
                    </div>

                    <div class="flex items-center gap-2">
                        <span class="text-[12px]/4 text-(--ds-text-muted)">{{
                            $t('Preview')
                        }}</span>
                        <TagChip
                            :name="name.trim() || $t('client-acme')"
                            :color="color"
                        />
                    </div>
                </div>

                <div
                    class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
                >
                    <AppButton size="sm" variant="quiet" @click="open = false">
                        {{ $t('Cancel') }}
                    </AppButton>
                    <SubmitButton
                        :label="editing ? $t('Save') : $t('Create tag')"
                        :busy-label="$t('Saving…')"
                        :processing="saving"
                        :disabled="name.trim() === ''"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="merging !== null"
        @update:open="(value) => !value && (merging = null)"
    >
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <form class="flex flex-col" @submit.prevent="merge">
                <div class="flex flex-col gap-1 p-5 pb-4">
                    <DialogTitle class="text-base/6 font-semibold">
                        {{
                            $t('Merge :name into…', {
                                name: merging?.name ?? '',
                            })
                        }}
                    </DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'Everything tagged :name gets the tag you pick instead, then :name is deleted.',
                                { name: merging?.name ?? '' },
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex flex-col gap-1.5 px-5 pb-5">
                    <label for="tag-merge-into" :class="labelClass">{{
                        $t('Merge into')
                    }}</label>
                    <SelectMenu
                        id="tag-merge-into"
                        v-model="mergeInto"
                        :options="mergeOptions"
                        :placeholder="$t('Pick a tag')"
                        class="ds-raised-button h-8 w-full text-[13px]"
                    />
                    <p
                        v-if="
                            mergeTarget &&
                            merging &&
                            mergeTarget.scope &&
                            mergeTarget.scope !== merging.scope
                        "
                        class="text-[12px]/4 text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'Where something already has a :scope tag, :name takes its place.',
                                {
                                    scope: mergeTarget.scope,
                                    name: mergeTarget.name,
                                },
                            )
                        }}
                    </p>
                    <InputError :message="mergeError" />
                </div>
                <div
                    class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
                >
                    <AppButton
                        size="sm"
                        variant="quiet"
                        @click="merging = null"
                    >
                        {{ $t('Cancel') }}
                    </AppButton>
                    <SubmitButton
                        :label="$t('Merge')"
                        :busy-label="$t('Merging…')"
                        :processing="mergeBusy"
                        :disabled="mergeInto === null"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="removing !== null"
        @update:open="(value) => !value && (removing = null)"
    >
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-1 p-5">
                <DialogTitle class="text-base/6 font-semibold">
                    {{ $t('Delete :name?', { name: removing?.name ?? '' }) }}
                </DialogTitle>
                <DialogDescription class="text-[13px]/5 text-(--ds-text-muted)">
                    {{
                        $t(
                            'It comes off :machines and :projects. Policies and status pages that follow it stop following it.',
                            {
                                machines: count(
                                    removing?.machines ?? 0,
                                    '1 machine',
                                    ':count machines',
                                ),
                                projects: count(
                                    removing?.projects ?? 0,
                                    '1 project',
                                    ':count projects',
                                ),
                            },
                        )
                    }}
                </DialogDescription>
            </div>
            <div
                class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
            >
                <AppButton size="sm" variant="quiet" @click="removing = null">{{
                    $t('Cancel')
                }}</AppButton>
                <form @submit.prevent="remove">
                    <DangerButton
                        :label="$t('Delete')"
                        :busy-label="$t('Deleting…')"
                        :processing="removeBusy"
                    />
                </form>
            </div>
        </DialogContent>
    </Dialog>
</template>
