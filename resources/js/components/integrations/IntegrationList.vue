<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import IntegrationItem from '@/components/integrations/IntegrationItem.vue';
import type {
    Integration,
    IntegrationCategory,
    IntegrationConnection,
} from '@/components/integrations/integrations';

/**
 * The new dashboard's integrations: the light, and under it one window with every tool in an even grid.
 * Yours come first; the tabs narrow it down.
 */
const { categories, integrations, connections, canAlert, apiHref, mcpHref } =
    defineProps<{
        categories: IntegrationCategory[];
        integrations: Integration[];
        connections: IntegrationConnection[];
        /** The person can change where alerts go, which a connected chat opens. */
        canAlert: boolean;
        apiHref: string;
        mcpHref: string;
    }>();

const emit = defineEmits<{ act: [integration: Integration]; alerts: [] }>();

const tab = ref('all');
const search = ref('');
const query = computed(() => search.value.trim().toLowerCase());
const field = useTemplateRef<HTMLInputElement>('field');

const tabs = computed(() => [
    { key: 'all', label: trans('All'), count: integrations.length },
    ...categories.map((category) => ({
        key: category.key,
        label: category.tab,
        count: integrations.filter((item) => item.category === category.key)
            .length,
    })),
    {
        key: 'connected',
        label: trans('Connected'),
        count: connections.length,
    },
]);

const has = (...texts: string[]): boolean =>
    texts.some((text) => text.toLowerCase().includes(query.value));

const tools = computed(() =>
    integrations
        .filter(
            (item) =>
                (tab.value === 'all' || item.category === tab.value) &&
                has(item.name, item.line, item.description, ...item.tags),
        )
        .sort((a, b) => Number(b.connected) - Number(a.connected)),
);
const yours = computed(() =>
    connections.filter((item) => has(item.name, item.detail)),
);
const nothing = computed(() =>
    tab.value === 'connected' ? !yours.value.length : !tools.value.length,
);

function onKeydown(event: KeyboardEvent): void {
    if (event.key !== '/' || event.metaKey || event.ctrlKey || event.altKey)
        return;
    if (
        (event.target as HTMLElement).closest(
            'input, textarea, select, [contenteditable], [role=dialog]',
        )
    )
        return;
    event.preventDefault();
    field.value?.focus();
}
onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <div class="tools">
        <header class="tools-hero">
            <h1>{{ $t('Connect the tools you already use') }}</h1>
        </header>

        <div class="tools-stage">
            <img
                class="tools-light"
                src="/images/dash/market-light.webp"
                width="2400"
                height="1590"
                alt=""
                decoding="async"
            />
            <div class="tools-window">
                <div class="tools-bar">
                    <div
                        class="tools-tabs"
                        role="group"
                        :aria-label="$t('Category')"
                    >
                        <button
                            v-for="item in tabs"
                            :key="item.key"
                            type="button"
                            :aria-pressed="tab === item.key"
                            @click="tab = item.key"
                        >
                            {{ item.label }}
                            <span>{{ item.count }}</span>
                        </button>
                    </div>
                    <label class="tools-search">
                        <ReIcon name="search-outline" :size="16" />
                        <input
                            ref="field"
                            v-model="search"
                            type="search"
                            :placeholder="$t('Search integrations')"
                            :aria-label="$t('Search integrations')"
                            autocomplete="off"
                            spellcheck="false"
                        />
                    </label>
                </div>

                <div class="tools-panel">
                    <div v-if="nothing" class="tools-none">
                        <EmptyArt v-if="!query" kind="drop" />
                        <h2>
                            {{
                                query
                                    ? $t('No integrations match')
                                    : $t('Nothing connected yet')
                            }}
                        </h2>
                        <p v-if="!query">
                            {{
                                $t(
                                    'Connect one from the list and it shows up here.',
                                )
                            }}
                        </p>
                    </div>

                    <ul v-else-if="tab === 'connected'" class="tools-grid">
                        <IntegrationItem
                            v-for="connection in yours"
                            :key="connection.key"
                            :name="connection.name"
                            :line="connection.detail"
                            :logo="connection.logo"
                            :failing="connection.failing"
                            :href="connection.target?.href"
                            :pressable="!!connection.target?.alerts && canAlert"
                            @act="emit('alerts')"
                        />
                    </ul>

                    <ul v-else class="tools-grid">
                        <IntegrationItem
                            v-for="item in tools"
                            :key="item.key"
                            :name="item.name"
                            :line="item.line"
                            :logo="item.logo"
                            :initials="item.initials"
                            :integration="item"
                            @act="emit('act', item)"
                        />
                    </ul>
                </div>
            </div>

            <p class="tools-own">
                {{ $t('Something else?') }}
                <Link :href="apiHref">{{ $t('Use the API') }}</Link>
                <Link :href="mcpHref">{{ $t('Connect an AI app') }}</Link>
            </p>
        </div>
    </div>
</template>

<style scoped>
.tools {
    --frame: linear-gradient(#fff, #eceefb 260px);
    --frame-edge:
        0 0 0 1px rgb(20 24 70 / 0.12), 0 2px 10px rgb(20 24 70 / 0.08);
    --panel: #fff;
    --panel-edge: rgb(20 24 70 / 0.1);
    --rule: rgb(20 24 70 / 0.09);
    --quiet: #5a5f7c;
    --press: #f5f6fd;

    position: relative;
    isolation: isolate;
    container-type: inline-size;
    overflow-x: clip;
    padding: 0 24px 40px;
}

:global(.dark .tools) {
    --frame: linear-gradient(#313448, #151523 300px);
    --frame-edge:
        inset 0 1px 0 rgb(255 255 255 / 0.3),
        inset 0 0 0 1px rgb(255 255 255 / 0.05), 0 0 0 1px rgb(0 0 0 / 0.55),
        0 2px 10px rgb(0 0 0 / 0.4);
    --panel: #10111d;
    --panel-edge: rgb(0 0 0 / 0.5);
    --rule: rgb(255 255 255 / 0.07);
    --quiet: #a3b0e5;
    --press: #171827;
}

.tools-hero {
    padding: 76px 0 72px;
    text-align: center;

    & h1 {
        font-size: 40px;
        font-weight: 540;
        line-height: 1.06;
        letter-spacing: -0.04em;
        text-wrap: balance;
        color: var(--color-fg-primary);
    }
}

/* The light lands on the window's top edge, 56.7% of the way down the picture. */
.tools-stage {
    position: relative;
}

.tools-light {
    --h: 1050px;

    position: absolute;
    z-index: -1;
    top: calc(var(--h) * -0.567);
    left: 50%;
    display: none;
    width: max(1500px, 135cqw);
    max-width: none;
    height: var(--h);
    translate: -50%;
    pointer-events: none;
    filter: saturate(1.12);
    mask-image: linear-gradient(
        transparent 24%,
        rgb(0 0 0 / 0.2) 33%,
        rgb(0 0 0 / 0.6) 42%,
        #000 52%,
        #000 58%,
        transparent 82%
    );
}

:global(.dark:not(:has(> head > #workspace-theme)) .tools-light) {
    display: block;
}

.tools-window {
    max-width: 1300px;
    margin-inline: auto;
    padding: 6px;
    border-radius: 16px;
    background: var(--frame);
    box-shadow: var(--frame-edge);
}

.tools-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 4px 6px 10px 4px;
}

.tools-tabs {
    display: flex;
    min-width: 0;
    gap: 2px;
    overflow-x: auto;
    scrollbar-width: none;

    & button {
        flex: none;
        height: 32px;
        padding-inline: 12px;
        border-radius: 8px;
        font-size: 13.5px;
        font-weight: 500;
        white-space: nowrap;
        color: var(--color-fg-secondary);
        cursor: pointer;
    }

    & button:hover {
        color: var(--color-fg-primary);
    }

    & button:focus-visible {
        outline: 2px solid var(--ds-ring);
        outline-offset: -2px;
    }

    & button[aria-pressed='true'] {
        background: #4c5ee6;
        box-shadow: inset 0 1px 0 rgb(255 255 255 / 0.24);
        color: #fff;
    }

    & span {
        margin-left: 3px;
        font-weight: 400;
        font-variant-numeric: tabular-nums;
        color: var(--quiet);
    }

    & [aria-pressed='true'] span {
        color: #e3e6fa;
    }
}

.tools-search {
    display: flex;
    width: 210px;
    flex: none;
    align-items: center;
    gap: 9px;
    color: var(--quiet);
    cursor: text;

    & input {
        width: 100%;
        height: 32px;
        border: 0;
        outline: 0;
        background: none;
        font-size: 14px;
        color: var(--color-fg-primary);
    }

    & input::placeholder {
        color: var(--quiet);
        opacity: 1;
    }
}

.tools-panel {
    overflow: hidden;
    border-radius: 11px;
    background: var(--panel);
    box-shadow: 0 0 0 1px var(--panel-edge);
}

/* Each cell draws the rule to its right and below; the panel hides the outside ones. */
.tools-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    margin: 0 -1px -1px 0;
}

.tools-none {
    display: flex;
    min-height: 420px;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 24px;
    text-align: center;

    & h2 {
        margin-top: 20px;
        font-size: 15px;
        font-weight: 500;
        line-height: 24px;
        color: var(--color-fg-primary);
    }

    & p {
        margin-top: 2px;
        font-size: 13px;
        line-height: 20px;
        color: var(--color-fg-tertiary);
    }
}

.tools-own {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 4px 18px;
    margin-top: 26px;
    font-size: 14px;
    line-height: 22px;
    color: var(--color-fg-secondary);

    & a {
        font-weight: 500;
        color: var(--color-fg-primary);
        text-decoration: underline;
        text-decoration-color: rgb(127 135 180 / 0.6);
        text-underline-offset: 4px;
    }
}

@container (width < 1000px) {
    .tools-bar {
        flex-direction: column-reverse;
        align-items: stretch;
        gap: 6px;
    }

    .tools-search {
        width: auto;
        padding-inline: 10px;
    }

    .tools-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@container (width < 640px) {
    .tools-hero {
        padding: 48px 0 44px;

        & h1 {
            font-size: 30px;
        }
    }

    .tools-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (width < 40rem) {
    .tools {
        padding-inline: 12px;
    }

    .tools-search input {
        font-size: 16px;
    }
}
</style>
