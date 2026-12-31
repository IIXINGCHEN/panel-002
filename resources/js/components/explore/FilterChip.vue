<script setup lang="ts">
import { X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import type {
    Condition,
    Op,
    SourceInfo,
    Value,
} from '@/components/explore/explore';
import {
    fieldName,
    opName,
    opsOf,
    valuesOf,
} from '@/components/explore/explore';
import type { PickOption } from '@/components/explore/PickMenu.vue';
import PickMenu from '@/components/explore/PickMenu.vue';
import QueryChip from '@/components/explore/QueryChip.vue';

/** One filter: a field, how it compares, and what with. Each part is picked on its own. */
const {
    condition,
    source,
    fresh = false,
} = defineProps<{
    condition: Condition;
    source: SourceInfo;
    /** Just added: straight on to picking the value. */
    fresh?: boolean;
}>();

const emit = defineEmits<{ change: [condition: Condition]; remove: [] }>();

const picking = ref(false);
const known = ref<string[]>([]);
const loading = ref(false);

const field = computed(() =>
    source.fields.find((one) => one.key === condition.field),
);
const several = computed(
    () =>
        field.value?.kind !== 'flag' &&
        (condition.op === '==' || condition.op === '!='),
);
/** Nothing picked yet, which isn't the same as picking the rows without a value. */
const empty = computed(
    () => Array.isArray(condition.value) && condition.value.length === 0,
);
const values = computed(() =>
    (Array.isArray(condition.value) ? condition.value : [condition.value]).map(
        String,
    ),
);

const valueText = computed(() => {
    if (empty.value) return trans('pick a value');
    if (field.value?.kind === 'flag') {
        return condition.value === true || condition.value === 'true'
            ? trans('yes')
            : trans('no');
    }
    const [first, ...rest] = values.value;
    const text = first === '' ? trans('(none)') : first;

    return rest.length === 0
        ? text
        : rest.length === 1
          ? trans(':one or :two', { one: text, two: rest[0] })
          : trans(':one or :count others', {
                one: text,
                count: String(rest.length),
            });
});

const fields = computed<PickOption[]>(() =>
    source.fields.map((one) => ({
        value: one.key,
        label: fieldName(source, one.key),
    })),
);
const ops = computed<PickOption[]>(() =>
    opsOf(field.value).map((one) => ({ value: one, label: opName(one) })),
);
const options = computed<PickOption[]>(() => {
    if (field.value?.kind === 'flag') {
        return [
            { value: 'true', label: trans('yes') },
            { value: 'false', label: trans('no') },
        ];
    }

    return [
        ...known.value.map((one) => ({ value: one, label: one })),
        ...(several.value && field.value?.kind === 'text'
            ? [{ value: '', label: trans('(none)') }]
            : []),
    ];
});

let typing: ReturnType<typeof setTimeout> | undefined;
let asking: AbortController | undefined;

function search(text: string): void {
    clearTimeout(typing);
    asking?.abort();
    if (field.value?.filterOnly || field.value?.kind === 'flag') return;
    loading.value = true;
    typing = setTimeout(
        async () => {
            asking = new AbortController();
            try {
                known.value = await valuesOf(
                    source.key,
                    condition.field,
                    text,
                    asking.signal,
                );
                loading.value = false;
            } catch {
                // They can still type it.
                if (!asking.signal.aborted) loading.value = false;
            }
        },
        text === '' ? 0 : 200,
    );
}

function typedAs(value: string): string | number | boolean {
    if (field.value?.kind === 'number' && value.trim() !== '') {
        return Number.isFinite(Number(value)) ? Number(value) : value;
    }

    return field.value?.kind === 'flag' ? value === 'true' : value;
}

function pick(value: string): void {
    if (!several.value) {
        emit('change', { ...condition, value: typedAs(value) as Value });
        picking.value = false;

        return;
    }
    const next = empty.value
        ? [value]
        : values.value.includes(value)
          ? values.value.filter((one) => one !== value)
          : [...values.value, value];
    const kept = next.map((one) => typedAs(one)) as (string | number)[];
    emit('change', { ...condition, value: kept.length === 1 ? kept[0] : kept });
}

function setField(key: string): void {
    if (key === condition.field) return;
    const next = source.fields.find((one) => one.key === key);
    emit('change', {
        field: key,
        op: opsOf(next)[0],
        value: next?.kind === 'flag' ? true : [],
    });
}

function setOp(op: string): void {
    const one = Array.isArray(condition.value)
        ? (condition.value[0] ?? '')
        : condition.value;
    emit('change', {
        ...condition,
        op: op as Op,
        value: op === '==' || op === '!=' ? condition.value : one,
    });
}

onMounted(() => {
    if (fresh && empty.value) picking.value = true;
});
onBeforeUnmount(() => {
    clearTimeout(typing);
    asking?.abort();
});
</script>

<template>
    <span
        class="flex h-7 max-w-full min-w-0 items-center rounded-[7px] border-[0.5px] border-edge-control bg-surface-control pl-0.5"
    >
        <PickMenu
            :options="fields"
            :chosen="[condition.field]"
            :label="$t('Field')"
            @pick="setField"
        >
            <template #trigger>
                <QueryChip plain :text="fieldName(source, condition.field)" />
            </template>
        </PickMenu>
        <PickMenu
            v-if="ops.length > 1"
            :options="ops"
            :chosen="[condition.op]"
            :label="$t('Compare')"
            @pick="setOp"
        >
            <template #trigger>
                <QueryChip plain quiet :text="opName(condition.op)" />
            </template>
        </PickMenu>
        <span v-else class="px-1 text-[13px]/5 text-fg-tertiary">{{
            opName(condition.op)
        }}</span>
        <PickMenu
            v-model:open="picking"
            :options="options"
            :chosen="empty ? [] : values"
            :label="$t('Value')"
            :placeholder="
                field?.filterOnly || field?.kind === 'number'
                    ? $t('Type a value')
                    : $t('Find or type a value')
            "
            :several="several"
            :typed="field?.kind !== 'flag'"
            :loading="loading"
            wide
            @search="search"
            @pick="pick"
        >
            <template #trigger>
                <QueryChip plain :quiet="empty" :text="valueText" />
            </template>
        </PickMenu>
        <button
            type="button"
            class="mr-0.5 flex size-[22px] shrink-0 cursor-pointer items-center justify-center rounded-[5px] text-fg-muted hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            :aria-label="$t('Remove this filter')"
            @click="emit('remove')"
        >
            <X class="size-3" :stroke-width="2" />
        </button>
    </span>
</template>
