<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref, useId, useTemplateRef } from 'vue';
import type { SourceInfo } from '@/components/explore/explore';
import { fieldName, figureName, valuesOf } from '@/components/explore/explore';

/** The same query, written out. It colours what it knows and offers what can come next. */
const {
    sources,
    error = null,
    at = null,
} = defineProps<{
    sources: SourceInfo[];
    error?: string | null;
    /** How far into the text it went wrong. */
    at?: number | null;
}>();
const text = defineModel<string>({ required: true });
const emit = defineEmits<{ run: [] }>();

type Option = { put: string; label: string; back?: number };

const STEPS = ['where', 'show', 'top', 'bottom', 'last'];
const WORDS = new Set([...STEPS, 'by', 'and', 'in', 'contains', 'summarize']);

const area = useTemplateRef<HTMLTextAreaElement>('area');
const caretMark = useTemplateRef<HTMLElement>('caretMark');
const caret = ref(0);
const open = ref(false);
const chosen = ref(0);
const place = ref({ left: 0, top: 0 });
const values = ref<{ key: string; list: string[] }>({ key: '', list: [] });
const listId = useId();

const source = computed(() => {
    const first = /^\s*(?:\/\/[^\n]*\n\s*)*([\w]+)/.exec(text.value)?.[1];

    return sources.find((one) => one.key === first);
});

/** The text in pieces, each with the colour it gets. */
const pieces = computed(() => {
    const list: { text: string; look: string }[] = [];
    const pattern =
        /(\/\/[^\n]*)|("(?:[^"\\]|\\.)*"?|'(?:[^'\\]|\\.)*'?)|(-?\b\d+(?:\.\d+)?[mhd]?\b)|(!?[A-Za-z_][\w.\-/]*)(\()?|(\|)|([\s\S])/g;
    for (const match of text.value.matchAll(pattern)) {
        const [all, note, string, number, word, call, pipe] = match;
        const look = note
            ? 'text-fg-muted'
            : string
              ? 'explore-code-string'
              : number
                ? 'explore-code-number'
                : pipe
                  ? 'text-fg-muted'
                  : word
                    ? call && !WORDS.has(word)
                        ? 'explore-code-figure'
                        : WORDS.has(word.replace(/^!/, ''))
                          ? 'explore-code-step'
                          : 'text-fg-primary'
                    : 'text-fg-secondary';
        list.push({ text: all, look });
    }

    return list;
});

const before = computed(() => text.value.slice(0, caret.value));
/** The word being typed. */
const word = computed(() => /[\w.\-/"!(]*$/.exec(before.value)?.[0] ?? '');

const asksValue = computed(() => {
    const match =
        /(?:^|[\s(])([\w.\-/]+)\s*(?:==|!=|=|contains|!contains|!?in\s*\((?:[^)]*,)?)\s*("?[^"|\n]*)$/.exec(
            before.value,
        );
    if (!match || !/\|\s*where\b[^|]*$/.test(before.value)) return null;
    const field = source.value?.fields.find((one) => one.key === match[1]);

    return field && !field.filterOnly && !/\s(and|or)\s/.test(match[2])
        ? { field, typed: match[2] }
        : null;
});

const options = computed<Option[]>(() => {
    const said = before.value;
    const typed = word.value.toLowerCase();
    const starts = (list: Option[]): Option[] =>
        list
            .filter(
                (one) =>
                    one.put.toLowerCase() !== typed &&
                    (one.put.toLowerCase().includes(typed) ||
                        one.label.toLowerCase().includes(typed)),
            )
            .slice(0, 40);
    const last = said.slice(said.lastIndexOf('|') + 1);
    if (!said.includes('|')) {
        return starts(
            sources.map((one) => ({ put: one.key, label: trans(one.label) })),
        );
    }
    const step = /^\s*(\w+)\s/.exec(last)?.[1];
    if (!step) {
        return starts([
            { put: 'where', label: trans('Only some rows') },
            { put: 'show', label: trans('Which figures, and split by what') },
            { put: 'top', label: trans('Only the highest') },
            { put: 'bottom', label: trans('Only the lowest') },
            { put: 'last', label: trans('How far back') },
        ]);
    }
    const from = source.value;
    if (!from) return [];
    const fields = from.fields.map((one) => ({
        put: one.key,
        label: fieldName(from, one.key),
    }));
    if (step === 'last') {
        return starts(
            ['15m', '1h', '6h', '24h', '7d', '30d'].map((one) => ({
                put: one,
                label: '',
            })),
        );
    }
    if (step === 'where') {
        const value = asksValue.value;
        if (value) {
            const quote = value.field.kind === 'text' ? '"' : '';
            const part = value.typed.replace(/^"/, '').toLowerCase();

            return (
                value.field.kind === 'flag'
                    ? ['true', 'false']
                    : values.value.key === `${from.key}:${value.field.key}`
                      ? values.value.list
                      : []
            )
                .filter((one) => one.toLowerCase().includes(part))
                .slice(0, 40)
                .map((one) => ({
                    put: `${quote}${one.replace(/["\\]/g, '\\$&')}${quote}`,
                    label: '',
                    back: value.typed.length,
                }));
        }

        return /(where|and)\s+[\w.\-/]*$/.test(last) ? starts(fields) : [];
    }
    if (step === 'show' || step === 'summarize') {
        return /\bby\s[^|]*$/.test(last)
            ? starts(
                  fields.filter(
                      (one) =>
                          !from.fields.find((each) => each.key === one.put)
                              ?.filterOnly,
                  ),
              )
            : /(show|summarize|,)\s+[\w(]*$/.test(last)
              ? starts(
                    from.figures.map((one) => ({
                        put: one.key,
                        label: figureName(one),
                    })),
                )
              : starts([{ put: 'by', label: trans('Split by') }]);
    }

    return [];
});

const marked = computed(() =>
    at === null || error === null ? null : Math.min(at, text.value.length),
);

let asking: AbortController | undefined;
async function look(): Promise<void> {
    const field = asksValue.value?.field;
    const from = source.value;
    if (!field || !from || field.kind === 'flag') return;
    const key = `${from.key}:${field.key}`;
    if (values.value.key === key) return;
    asking?.abort();
    asking = new AbortController();
    try {
        const list = await valuesOf(from.key, field.key, '', asking.signal);
        values.value = { key, list };
    } catch {
        // They can still type it.
    }
}

function follow(): void {
    caret.value = area.value?.selectionStart ?? 0;
    void look();
    void nextTick(() => {
        const mark = caretMark.value;
        if (mark) {
            place.value = { left: mark.offsetLeft, top: mark.offsetTop + 22 };
        }
    });
}

function typedIn(): void {
    chosen.value = 0;
    open.value = true;
    follow();
}

function put(one: Option | undefined): void {
    if (!one) return;
    const back = one.back ?? word.value.length;
    const start = caret.value - back;
    text.value =
        text.value.slice(0, start) + one.put + text.value.slice(caret.value);
    open.value = false;
    void nextTick(() => {
        const to = start + one.put.length;
        area.value?.focus();
        area.value?.setSelectionRange(to, to);
        follow();
    });
}

function key(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
        event.preventDefault();
        open.value = false;
        emit('run');

        return;
    }
    if (!open.value || options.value.length === 0) return;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const by = event.key === 'ArrowDown' ? 1 : -1;
        chosen.value =
            (chosen.value + by + options.value.length) % options.value.length;
        void nextTick(() =>
            document
                .getElementById(`${listId}-${chosen.value}`)
                ?.scrollIntoView({ block: 'nearest' }),
        );
    } else if (event.key === 'Tab' || event.key === 'Enter') {
        event.preventDefault();
        put(options.value[chosen.value]);
    } else if (event.key === 'Escape') {
        event.stopPropagation();
        open.value = false;
    }
}
</script>

<template>
    <div class="flex min-w-0 flex-col gap-1.5">
        <div
            class="relative rounded-[9px] border-[0.5px] border-edge-field bg-surface-well focus-within:border-edge-checkbox-hover"
        >
            <pre
                class="explore-code pointer-events-none min-h-[108px]"
                aria-hidden="true"
            ><span v-for="(piece, i) in pieces" :key="i" :class="piece.look">{{ piece.text }}</span>{{ '\n' }}</pre>
            <pre
                class="explore-code pointer-events-none invisible absolute inset-0"
                aria-hidden="true">{{ before }}<span ref="caretMark" /></pre>
            <pre
                v-if="marked !== null"
                class="explore-code pointer-events-none absolute inset-0 text-transparent"
                aria-hidden="true">{{ text.slice(0, marked) }}<span class="explore-code-wrong">{{ /^\S*/.exec(text.slice(marked))?.[0] || ' ' }}</span></pre>
            <textarea
                ref="area"
                v-model="text"
                class="explore-code absolute inset-0 h-full w-full resize-none overflow-hidden bg-transparent text-transparent caret-(--dash-fg-primary) outline-none"
                :aria-label="$t('Query')"
                :aria-invalid="error !== null"
                role="combobox"
                aria-autocomplete="list"
                :aria-expanded="open && options.length > 0"
                :aria-controls="listId"
                spellcheck="false"
                autocomplete="off"
                autocapitalize="off"
                @input="typedIn"
                @keydown="key"
                @keyup="follow"
                @click="follow"
                @focus="follow"
                @blur="open = false"
            />
            <ul
                v-if="open && options.length"
                :id="listId"
                role="listbox"
                class="absolute z-30 max-h-56 w-72 max-w-[calc(100%-16px)] overflow-y-auto rounded-[10px] bg-(--ds-menu) p-1 shadow-(--ds-menu-shadow)"
                :style="{
                    left: `${place.left}px`,
                    top: `${place.top}px`,
                }"
            >
                <li
                    v-for="(one, i) in options"
                    :id="`${listId}-${i}`"
                    :key="one.put"
                    role="option"
                    :aria-selected="i === chosen"
                    class="flex h-7 cursor-pointer items-center gap-2 rounded-[7px] px-2 text-[12.5px]/4"
                    :class="i === chosen ? 'bg-(--ds-menu-hover)' : ''"
                    @pointermove="chosen = i"
                    @mousedown.prevent="put(one)"
                >
                    <span
                        class="truncate font-ui-mono text-(--ds-text)"
                        :class="one.label ? 'shrink-0' : ''"
                        >{{ one.put }}</span
                    >
                    <span
                        class="ml-auto min-w-0 truncate text-(--ds-text-muted)"
                        >{{ one.label }}</span
                    >
                </li>
            </ul>
        </div>
        <p
            v-if="error"
            class="text-[12.5px]/5 text-pretty text-status-down"
            role="alert"
        >
            {{ error }}
        </p>
    </div>
</template>
