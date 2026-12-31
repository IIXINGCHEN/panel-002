<script setup lang="ts">
import { Check, Search } from '@lucide/vue';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, nextTick, ref, useId, useTemplateRef, watch } from 'vue';

export type PickOption = {
    value: string;
    label: string;
    hint?: string;
    /** Options with the same one are listed together under it. */
    group?: string;
};

/** A menu to find one thing in a long list: type, arrow keys, enter. */
const {
    options,
    chosen = [],
    placeholder = '',
    label,
    several = false,
    typed = false,
    loading = false,
    mono = false,
    wide = false,
} = defineProps<{
    options: PickOption[];
    chosen?: string[];
    placeholder?: string;
    label: string;
    /** Stays open so more than one can be picked. */
    several?: boolean;
    /** Whatever is typed can be picked too. */
    typed?: boolean;
    loading?: boolean;
    mono?: boolean;
    wide?: boolean;
}>();

const emit = defineEmits<{ pick: [value: string]; search: [text: string] }>();
const open = defineModel<boolean>('open', { default: false });
defineSlots<{ trigger: () => unknown }>();

const search = ref('');
const at = ref(0);
const input = useTemplateRef<HTMLInputElement>('input');
const list = useTemplateRef<HTMLElement>('list');
const listId = useId();

const found = computed(() => {
    const words = search.value.trim().toLowerCase().split(/\s+/);
    const matches = options.filter((one) => {
        const text =
            `${one.label} ${one.value} ${one.group ?? ''}`.toLowerCase();

        return words.every((word) => text.includes(word));
    });
    const own = search.value.trim();

    return typed &&
        own !== '' &&
        !matches.some((one) => one.value.toLowerCase() === own.toLowerCase())
        ? [{ value: own, label: own, own: true }, ...matches]
        : matches;
});

const shown = computed(() => found.value.slice(0, 200));

watch(open, (is) => {
    if (!is) return;
    search.value = '';
    at.value = Math.max(
        0,
        options.findIndex((one) => chosen.includes(one.value)),
    );
    emit('search', '');
    void nextTick(() => input.value?.focus());
});
watch(search, (text) => {
    at.value = 0;
    emit('search', text.trim());
});

function move(by: number): void {
    if (shown.value.length === 0) return;
    at.value = (at.value + by + shown.value.length) % shown.value.length;
    void nextTick(() =>
        list.value
            ?.querySelector('[data-at="true"]')
            ?.scrollIntoView({ block: 'nearest' }),
    );
}

function pick(value: string | undefined): void {
    if (value === undefined) return;
    emit('pick', value);
    if (!several) open.value = false;
}
</script>

<template>
    <PopoverRoot v-model:open="open">
        <PopoverTrigger as-child>
            <slot name="trigger" />
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                align="start"
                :side-offset="5"
                :collision-padding="12"
                class="z-50 flex max-h-[min(23rem,var(--reka-popover-content-available-height))] flex-col overflow-hidden rounded-[12px] bg-(--ds-menu) font-ui text-(--ds-text) shadow-(--ds-menu-shadow) outline-none data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-[0.98]"
                :class="
                    wide
                        ? 'w-[min(25rem,calc(100vw-1.5rem))]'
                        : 'w-[min(17.5rem,calc(100vw-1.5rem))]'
                "
                :aria-label="label"
            >
                <label
                    class="flex h-10 shrink-0 items-center gap-2 border-b border-(--ds-menu-rule) px-3"
                >
                    <Search
                        class="size-3.5 shrink-0 text-(--ds-menu-icon)"
                        :stroke-width="1.75"
                    />
                    <span class="sr-only">{{ label }}</span>
                    <input
                        ref="input"
                        v-model="search"
                        type="text"
                        role="combobox"
                        :aria-expanded="true"
                        :aria-controls="listId"
                        :aria-activedescendant="`${listId}-${at}`"
                        class="min-w-0 grow bg-transparent text-[13px]/5 outline-none placeholder:text-(--ds-text-faint)"
                        :placeholder="placeholder || label"
                        spellcheck="false"
                        autocomplete="off"
                        @keydown.down.prevent="move(1)"
                        @keydown.up.prevent="move(-1)"
                        @keydown.enter.prevent="pick(shown[at]?.value)"
                    />
                </label>
                <div
                    :id="listId"
                    ref="list"
                    role="listbox"
                    :aria-label="label"
                    class="min-h-0 flex-1 overflow-y-auto p-1"
                >
                    <template
                        v-for="(one, i) in shown"
                        :key="`${one.value}:${i}`"
                    >
                        <p
                            v-if="
                                'group' in one &&
                                one.group &&
                                one.group !==
                                    (shown[i - 1] as PickOption | undefined)
                                        ?.group
                            "
                            class="px-2 pt-2 pb-1 text-[11.5px]/4 font-medium text-(--ds-text-faint)"
                        >
                            {{ one.group }}
                        </p>
                        <button
                            :id="`${listId}-${i}`"
                            type="button"
                            role="option"
                            tabindex="-1"
                            :aria-selected="chosen.includes(one.value)"
                            :data-at="i === at"
                            class="flex min-h-8 w-full cursor-pointer items-center gap-2 rounded-[8px] px-2 py-1 text-left text-[13px]/[18px]"
                            :class="i === at ? 'bg-(--ds-menu-hover)' : ''"
                            @pointermove="at = i"
                            @click="pick(one.value)"
                        >
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span
                                    class="truncate"
                                    :class="
                                        mono && !('own' in one)
                                            ? 'font-ui-mono text-[12.5px]'
                                            : ''
                                    "
                                    >{{
                                        'own' in one
                                            ? $t('Use “:text”', {
                                                  text: one.label,
                                              })
                                            : one.label
                                    }}</span
                                >
                                <span
                                    v-if="'hint' in one && one.hint"
                                    class="text-[12px]/4 text-pretty text-(--ds-text-muted)"
                                    >{{ one.hint }}</span
                                >
                            </span>
                            <Check
                                v-if="chosen.includes(one.value)"
                                class="size-3.5 shrink-0 text-(--ds-menu-icon)"
                                :stroke-width="2"
                            />
                        </button>
                    </template>
                    <p
                        v-if="!shown.length"
                        class="px-2 py-3 text-[12.5px]/5 text-(--ds-text-muted)"
                    >
                        {{ loading ? $t('Looking…') : $t('Nothing found.') }}
                    </p>
                </div>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
