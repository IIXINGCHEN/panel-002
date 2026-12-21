<script setup lang="ts">
import { Check, ChevronDown, Search } from '@lucide/vue';
import {
    ListboxContent,
    ListboxFilter,
    ListboxItem,
    ListboxRoot,
    ListboxVirtualizer,
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import {
    computed,
    nextTick,
    ref,
    useAttrs,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import { SEARCH_FROM, countModels, filterModelGroups } from '@/lib/modelSearch';
import type { ModelGroup } from '@/lib/modelSearch';
import { cn } from '@/lib/utils';

export type ModelChoice = {
    value: string;
    label: string;
    /** The provider's id for the model, found by the search as well. */
    id?: string;
    /** Shown after the name: the id, or a word like "default". */
    hint?: string;
};

defineOptions({ inheritAttrs: false });

const props = defineProps<{
    modelValue: string;
    groups: ModelGroup<ModelChoice>[];
    label: string;
    disabled?: boolean;
    align?: 'start' | 'center' | 'end';
    side?: 'top' | 'bottom';
    /** Its width, when the default is too wide for where it sits. */
    width?: string;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: string] }>();
const attrs = useAttrs();

const open = ref(false);
const query = ref('');
const listId = useId();
const list = useTemplateRef<{
    highlightSelected: () => Promise<void>;
    highlightFirstItem: () => void;
}>('list');
const field = useTemplateRef<{ $el: HTMLInputElement }>('field');

const searchable = computed(() => countModels(props.groups) >= SEARCH_FROM);
const shown = computed(() =>
    searchable.value
        ? filterModelGroups(props.groups, query.value)
        : props.groups,
);
const found = computed(() => countModels(shown.value));

type Row = {
    height: number;
    text: string;
    group?: string;
    first?: boolean;
    option?: ModelChoice;
    /** The provider the model belongs to, for a screen reader. */
    of?: string;
};

/**
 * The list as one row after another: a provider's name, then its models.
 * Each row is keyed by its model's value, so a name can't be mistaken for
 * one (a model's value never holds a control character).
 */
const rows = computed<Row[]>(() =>
    shown.value.flatMap((group, g) => [
        ...(group.label
            ? [
                  {
                      height: g === 0 ? 28 : 36,
                      text: '',
                      group: group.label,
                      first: g === 0,
                  },
              ]
            : []),
        ...group.options.map((option) => ({
            height: 32,
            text: option.label.toLowerCase(),
            option,
            of: group.name ?? group.label ?? undefined,
        })),
    ]),
);
const keys = computed(() =>
    rows.value.map((row, i) => row.option?.value ?? `\u0000${i}`),
);
const byKey = computed(
    () => new Map(keys.value.map((key, i) => [key, rows.value[i]])),
);
const rowOf = (key: string): Row => byKey.value.get(key) ?? rows.value[0];
const totalHeight = computed(() =>
    rows.value.reduce((sum, row) => sum + row.height, 0),
);
// Heights are only measured again when the number of rows changes, so a new
// layout with as many rows (the provider names elsewhere) needs a fresh list.
const layout = computed(() =>
    rows.value.flatMap((row, i) => (row.group ? [i] : [])).join(','),
);

function accessibleName(row: Row): string {
    const option = row.option;
    if (!option) return '';
    const extra = option.hint && option.hint !== option.id ? option.hint : '';

    return [option.label, extra, row.of].filter(Boolean).join(', ');
}

// Reka picks the first row before the virtual list has drawn any, so after a
// search that found nothing, the first row of the next one is picked here.
watch(found, (now, before) => {
    if (before === 0 && now > 0) {
        requestAnimationFrame(() =>
            requestAnimationFrame(() => list.value?.highlightFirstItem()),
        );
    }
});

// A space in the middle of typing a name is part of the name, not a pick:
// it is passed on to the type-ahead as if it came from the list itself.
let typedAt = 0;
function onKeydown(event: KeyboardEvent): void {
    if (searchable.value || event.ctrlKey || event.metaKey || event.altKey) {
        return;
    }
    if (event.key !== ' ' && event.key.length === 1) {
        typedAt = Date.now();
    } else if (
        event.key === ' ' &&
        event.target !== event.currentTarget &&
        Date.now() - typedAt < 1000
    ) {
        event.stopPropagation();
        event.preventDefault();
        typedAt = Date.now();
        event.currentTarget?.dispatchEvent(
            new KeyboardEvent('keydown', {
                key: ' ',
                bubbles: true,
                cancelable: true,
            }),
        );
    }
}

const chosen = computed(() =>
    props.groups
        .flatMap((group) => group.options)
        .find((option) => option.value === props.modelValue),
);

// The rows are drawn once the list is on the page: until then the virtual
// list doesn't know its height and would draw every row.
const drawn = ref(false);

watch(open, (now) => {
    if (now) query.value = '';
    else drawn.value = false;
});

function onOpen(event: Event): void {
    // Reka would focus the first thing it finds: the search, or the chosen model.
    event.preventDefault();
    drawn.value = true;
    nextTick(() => {
        if (searchable.value) field.value?.$el.focus();
        list.value?.highlightSelected();
    });
}

function pick(value: unknown): void {
    if (typeof value === 'string' && value !== props.modelValue) {
        emit('update:modelValue', value);
    }
    open.value = false;
}

const triggerClass = computed(() =>
    cn(
        'group inline-flex min-w-0 cursor-pointer items-center gap-2 text-left outline-none disabled:cursor-not-allowed disabled:opacity-60',
        attrs.class
            ? null
            : 'h-9 w-full rounded-[8px] border border-(--ds-border) bg-(--ds-field) px-3 text-[13px]/5 text-(--ds-text) transition-colors hover:border-(--ds-border-hover) focus-visible:border-(--ds-ring) data-[state=open]:border-(--ds-border-hover)',
        attrs.class as string,
    ),
);
</script>

<template>
    <PopoverRoot v-model:open="open">
        <PopoverTrigger as-child :disabled="disabled">
            <slot name="trigger" :controls="open ? listId : undefined">
                <button
                    type="button"
                    v-bind="{ ...attrs, class: undefined }"
                    :class="triggerClass"
                    :disabled="disabled"
                    :aria-label="label"
                    role="combobox"
                    aria-haspopup="listbox"
                    :aria-controls="open ? listId : undefined"
                    data-slot="select-menu-trigger"
                >
                    <span class="min-w-0 flex-1 truncate">{{
                        chosen?.label ?? modelValue
                    }}</span>
                    <ChevronDown
                        class="mi-drop size-3.5 shrink-0 text-(--ds-text-faint) group-data-[state=open]:rotate-180"
                        :stroke-width="1.75"
                    />
                </button>
            </slot>
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                :side="side ?? 'bottom'"
                :align="align ?? 'start'"
                :side-offset="4"
                :collision-padding="8"
                data-slot="select-content"
                class="z-50 flex max-h-[min(22rem,var(--reka-popover-content-available-height,22rem))] max-w-[calc(100vw-1rem)] flex-col overflow-hidden font-ui outline-none data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-[0.98]"
                :class="
                    width ??
                    (searchable
                        ? 'w-[26rem]'
                        : 'w-(--reka-popover-trigger-width) min-w-60')
                "
                @open-auto-focus="onOpen"
            >
                <ListboxRoot
                    ref="list"
                    :model-value="modelValue"
                    class="flex min-h-0 flex-1 flex-col"
                    @update:model-value="pick"
                >
                    <label
                        v-if="searchable"
                        class="mx-1 mt-1 mb-1.5 flex h-9 shrink-0 items-center gap-2 rounded-[8px] border border-(--ds-border-strong) bg-(--ds-field) px-2.5"
                    >
                        <Search
                            class="size-3.5 shrink-0 text-(--ds-text-muted)"
                            :stroke-width="1.6"
                        />
                        <ListboxFilter
                            ref="field"
                            v-model="query"
                            role="combobox"
                            aria-expanded="true"
                            :aria-controls="listId"
                            :aria-label="$t('Search models')"
                            :placeholder="$t('Search models')"
                            spellcheck="false"
                            autocomplete="off"
                            class="min-w-0 grow bg-transparent text-[16px]/5 outline-none placeholder:text-(--ds-text-faint) sm:text-[13px]/5"
                        />
                    </label>
                    <ListboxContent
                        :id="listId"
                        class="min-h-0 flex-1 overflow-y-auto overscroll-contain outline-none"
                        :aria-label="label"
                        @keydown.capture="onKeydown"
                    >
                        <!-- Only the rows in view are drawn: a list of 500 models is slow to open otherwise. -->
                        <ListboxVirtualizer
                            v-if="drawn"
                            :key="layout"
                            v-slot="{ option: key }"
                            :options="keys"
                            :estimate-size="(i: number) => rows[i].height"
                            :text-content="
                                (key: string) =>
                                    rows[keys.indexOf(key)]?.text ?? ''
                            "
                        >
                            <div
                                v-if="rowOf(key).group"
                                role="presentation"
                                data-slot="select-label"
                                class="flex w-full items-end border-(--ds-menu-rule) pb-1.5"
                                :class="
                                    rowOf(key).first ? 'h-7' : 'h-9 border-t'
                                "
                            >
                                {{ rowOf(key).group }}
                            </div>
                            <ListboxItem
                                v-else
                                :value="key"
                                data-slot="select-item"
                                :aria-label="accessibleName(rowOf(key))"
                                :title="
                                    [
                                        rowOf(key).option?.label,
                                        rowOf(key).option?.id,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')
                                "
                                class="relative flex h-8 w-full cursor-pointer items-center pr-7 pl-2 outline-none select-none"
                            >
                                <span class="min-w-0 truncate">{{
                                    rowOf(key).option?.label
                                }}</span>
                                <span
                                    v-if="rowOf(key).option?.hint"
                                    class="ml-auto max-w-[45%] shrink-0 truncate pl-3 text-[12px] text-(--ds-text-faint)"
                                    >{{ rowOf(key).option?.hint }}</span
                                >
                                <Check
                                    v-if="key === modelValue"
                                    class="absolute right-2 size-3.5 text-(--ds-text)"
                                    :stroke-width="2"
                                />
                            </ListboxItem>
                        </ListboxVirtualizer>
                        <!-- Until the rows are drawn, the list takes the room they will, so the popup is placed (above or below) for its real size. -->
                        <div v-else :style="{ height: `${totalHeight}px` }" />
                    </ListboxContent>
                    <div role="status">
                        <p
                            v-if="searchable && found === 0"
                            class="px-2.5 py-4 text-center text-[13px]/5 text-(--ds-text-muted)"
                        >
                            {{
                                $t('No models match “:search”.', {
                                    search: query.trim(),
                                })
                            }}
                        </p>
                    </div>
                </ListboxRoot>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
