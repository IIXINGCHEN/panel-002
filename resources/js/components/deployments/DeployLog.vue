<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { readLog } from '@/components/deployments/deployLog';

/** A deploy's log, coloured, without Docker's bookkeeping unless it's asked for. */
const props = defineProps<{ lines: string[] }>();

const every = ref(false);
const copied = ref(false);
const box = useTemplateRef<HTMLElement>('box');
let following = true;

const read = computed(() =>
    readLog(props.lines, every.value, (count) =>
        trans('and :count more', { count: String(count) }),
    ),
);

function onScroll(): void {
    const el = box.value;
    if (el) following = el.scrollHeight - el.scrollTop - el.clientHeight < 24;
}
watch(
    () => props.lines.length,
    () => {
        if (!following) return;
        void nextTick(() => {
            if (box.value) box.value.scrollTop = box.value.scrollHeight;
        });
    },
    { immediate: true },
);

/** All of it, as the machine sent it. */
function copy(): void {
    void navigator.clipboard.writeText(props.lines.join('\n')).then(() => {
        copied.value = true;
        window.setTimeout(() => (copied.value = false), 1500);
    });
}
</script>

<template>
    <section class="deploy-log">
        <div class="deploy-log-head">
            <h3>{{ $t('Log') }}</h3>
            <button
                v-if="read.folded > 0"
                type="button"
                :aria-pressed="every"
                @click="every = !every"
            >
                {{ every ? $t('Show less') : $t('Show every line') }}
            </button>
            <button type="button" @click="copy">
                {{ copied ? $t('Copied') : $t('Copy') }}
            </button>
        </div>
        <div
            ref="box"
            class="deploy-log-lines"
            role="log"
            tabindex="0"
            :aria-label="$t('Log')"
            @scroll="onScroll"
        >
            <div>
                <p
                    v-for="(line, index) in read.lines"
                    :key="index"
                    :class="line.kind"
                >
                    <span
                        v-for="(token, t) in line.tokens"
                        :key="t"
                        :class="token.tone"
                        >{{ token.text }}</span
                    >
                </p>
            </div>
        </div>
    </section>
</template>

<style scoped>
.deploy-log {
    --log-bg: #f7f8fe;
    --log-text: #3f4358;
    --log-quiet: #7b8099;
    --log-keyword: #3a4bd0;
    --log-value: #6a3fc0;
    --log-good: #12805c;
    --log-warn: #946000;
    --log-bad: #c92f2f;

    display: flex;
    min-height: 0;
    flex: 1;
    flex-direction: column;
    background: var(--log-bg);
}

:global(.dark .deploy-log) {
    --log-bg: #080814;
    --log-text: #c3c7da;
    --log-quiet: #757a94;
    --log-keyword: #8f9dff;
    --log-value: #a9d3ff;
    --log-good: #5fd6a2;
    --log-warn: #f0c063;
    --log-bad: #ff8078;
}

.deploy-log-head {
    display: flex;
    align-items: center;
    gap: 18px;
    padding: 14px 20px 10px;
    font-size: 13px;
    line-height: 20px;

    & h3 {
        margin-right: auto;
        font-weight: 500;
        color: var(--color-fg-primary);
    }

    & button {
        border-radius: 4px;
        color: var(--color-fg-tertiary);
        cursor: pointer;
    }

    & button:hover {
        color: var(--color-fg-primary);
    }

    & button:focus-visible {
        outline: 2px solid var(--ds-ring);
        outline-offset: 2px;
    }
}

.deploy-log-lines {
    min-height: 0;
    flex: 1;
    overflow: auto;
    container-type: inline-size;
    outline: none;
    font-family: var(--font-ui-mono);
    font-size: 12.5px;
    line-height: 21px;
    color: var(--log-text);
    scrollbar-width: thin;
    scrollbar-color: var(--ds-scrollbar) transparent;

    /* As wide as its longest line, so the space at the right holds too. */
    & > div {
        width: max-content;
        min-width: 100%;
        padding: 0 20px 18px;
    }

    & p {
        min-height: 21px;
        white-space: pre;
    }

    & p.wrap {
        width: calc(100cqw - 40px);
        overflow-wrap: anywhere;
        white-space: pre-wrap;
    }

    & p.step {
        margin-top: 12px;
        color: var(--color-fg-primary);
    }

    & p.step:first-child {
        margin-top: 0;
    }

    & .quiet {
        color: var(--log-quiet);
    }

    & .keyword {
        color: var(--log-keyword);
    }

    & .value {
        color: var(--log-value);
    }

    & .good {
        color: var(--log-good);
    }

    & .warn {
        color: var(--log-warn);
    }

    & .bad {
        color: var(--log-bad);
    }
}
</style>
