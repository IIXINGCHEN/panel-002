<script setup lang="ts">
import { onBeforeUnmount, onMounted, useTemplateRef } from 'vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import type { ReiconName } from '@/components/icons/reicons';
import AppTile from '@/components/marketplace/AppTile.vue';

type RingTile = { slug: string; name: string; icon: string };
export type MarketPlace = {
    key: string;
    label: string;
    icon: ReiconName;
    count: number;
    /** Starts a second group, under a rule. */
    apart?: boolean;
};

/*
 * The new dashboard's marketplace, as serveros.com/apps draws it: two rings of apps
 * turning round the headline, and under them one window with search along its top and the categories
 * down its side.
 */
const { title, line, rings, places, current, placeholder } = defineProps<{
    title: string;
    line: string;
    /** The inner ring, then the outer one. */
    rings: RingTile[][];
    places: MarketPlace[];
    current: string;
    placeholder: string;
}>();

const search = defineModel<string>('search', { required: true });
const emit = defineEmits<{ pick: [key: string]; open: [slug: string] }>();
defineSlots<{ default?: () => unknown }>();

const field = useTemplateRef<HTMLInputElement>('field');
const win = useTemplateRef<HTMLElement>('win');

/** Back to the top of the window when it has been scrolled past. */
function top(): void {
    if ((win.value?.getBoundingClientRect().top ?? 0) < 0)
        win.value?.scrollIntoView({ block: 'start' });
}

function pick(key: string): void {
    emit('pick', key);
    top();
}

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
    top();
    field.value?.focus();
}
onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));

defineExpose({ top });
</script>

<template>
    <div class="market">
        <div class="market-hero">
            <div class="market-wheel" aria-hidden="true">
                <div
                    v-for="(ring, r) in rings"
                    :key="r"
                    class="market-ring"
                    :style="{ '--r': `var(--r${r + 1})` }"
                >
                    <i class="market-glint" />
                    <ul>
                        <li
                            v-for="(app, i) in ring"
                            :key="app.slug"
                            :style="{
                                '--a': `${((i + 0.5) / ring.length) * 360}deg`,
                            }"
                        >
                            <button
                                type="button"
                                tabindex="-1"
                                :title="app.name"
                                @click="emit('open', app.slug)"
                            >
                                <AppTile :icon="app.icon" :size="46" />
                            </button>
                        </li>
                    </ul>
                </div>
            </div>
            <div class="market-title">
                <h1>{{ title }}</h1>
                <p>{{ line }}</p>
            </div>
        </div>

        <div class="market-stage">
            <img
                class="market-light"
                src="/images/dash/market-light.webp"
                width="2400"
                height="1590"
                alt=""
                decoding="async"
            />
            <div ref="win" class="market-window">
                <label class="market-search">
                    <ReIcon name="search-outline" :size="18" />
                    <input
                        ref="field"
                        v-model="search"
                        type="search"
                        :placeholder="placeholder"
                        :aria-label="placeholder"
                        autocomplete="off"
                        spellcheck="false"
                    />
                    <kbd aria-hidden="true">/</kbd>
                </label>
                <div class="market-body">
                    <div
                        class="market-side"
                        role="group"
                        :aria-label="$t('Category')"
                    >
                        <button
                            v-for="place in places"
                            :key="place.key"
                            type="button"
                            :aria-pressed="current === place.key"
                            :class="{ apart: place.apart }"
                            @click="pick(place.key)"
                        >
                            <ReIcon :name="place.icon" :size="17" />
                            <b>{{ place.label }}</b>
                            <span>{{ place.count }}</span>
                        </button>
                    </div>
                    <div class="market-main">
                        <slot />
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.market {
    --line: rgb(76 94 230 / 0.28);
    --glint: #4c5ee6;
    --frame: linear-gradient(#fff, #eceefb 260px);
    --frame-edge:
        0 0 0 1px rgb(20 24 70 / 0.12), 0 2px 10px rgb(20 24 70 / 0.08);
    --panel: #fff;
    --panel-edge: rgb(20 24 70 / 0.1);
    --rule: rgb(20 24 70 / 0.09);
    --quiet: #5a5f7c;

    position: relative;
    isolation: isolate;
    container-type: inline-size;
    overflow-x: clip;
    padding: 0 24px 40px;
}

:global(.dark .market) {
    --line: rgb(176 188 255 / 0.38);
    --glint: #fff;
    --frame: linear-gradient(#313448, #151523 300px);
    --frame-edge:
        inset 0 1px 0 rgb(255 255 255 / 0.3),
        inset 0 0 0 1px rgb(255 255 255 / 0.05), 0 0 0 1px rgb(0 0 0 / 0.55),
        0 2px 10px rgb(0 0 0 / 0.4);
    --panel: #10111d;
    --panel-edge: rgb(0 0 0 / 0.5);
    --rule: rgb(255 255 255 / 0.07);
    --quiet: #a3b0e5;
}

/* The rings share a middle a little below the window's top edge, and the headline sits in them. */
.market-hero {
    --r1: 310px;
    --r2: 434px;
    --drop: 84px;
    --tall: 376px;

    position: relative;
    height: var(--tall);
}

.market-wheel {
    position: absolute;
    inset: 0 -24px;
    overflow: hidden;
    animation: market-in 700ms cubic-bezier(0.23, 1, 0.32, 1) both;
}

@keyframes market-in {
    from {
        opacity: 0;
        transform: translateY(28px);
    }
}

.market-ring {
    position: absolute;
    top: calc(var(--tall) + var(--drop) - var(--r));
    left: calc(50% - var(--r));
    width: calc(var(--r) * 2);
    height: calc(var(--r) * 2);
    border: 1px solid var(--line);
    border-radius: 50%;
    background: linear-gradient(
        rgb(110 126 255 / 0.05),
        rgb(110 126 255 / 0.1) 50%
    );
}

/* Two bright stretches of the line, travelling round it. */
.market-glint {
    position: absolute;
    inset: -1.5px;
    border-radius: 50%;
    background: conic-gradient(
        from -78deg,
        transparent,
        var(--glint) 24deg,
        transparent 50deg 106deg,
        var(--glint) 132deg,
        transparent 156deg 180deg,
        transparent,
        var(--glint) 204deg,
        transparent 230deg 286deg,
        var(--glint) 312deg,
        transparent 336deg
    );
    mask-image: radial-gradient(
        closest-side,
        transparent calc(100% - 2.5px),
        #000 calc(100% - 1.75px),
        #000 calc(100% - 0.75px),
        transparent
    );
    animation: market-turn 60s linear infinite;
}

.market-ring ul {
    position: absolute;
    inset: 0;
    animation: market-turn 150s linear infinite;
}

.market-ring li {
    position: absolute;
    top: 50%;
    left: 50%;
    width: 46px;
    height: 46px;
    margin: -23px;
    transform: rotate(var(--a)) translateY(calc(var(--r) * -1))
        rotate(calc(var(--a) * -1));
}

/* Each tile turns back as its ring turns, so it stays upright. */
.market-ring button {
    display: block;
    cursor: pointer;
    animation: market-turn 150s linear infinite reverse;
}

.market-ring:last-child {
    & .market-glint {
        animation-duration: 80s;
        animation-direction: reverse;
    }

    & ul {
        animation-duration: 210s;
        animation-direction: reverse;
    }

    & button {
        animation-duration: 210s;
        animation-direction: normal;
    }
}

@keyframes market-turn {
    to {
        rotate: 360deg;
    }
}

.market-wheel:has(button:hover) :is(ul, button) {
    animation-play-state: paused;
}

.market-title {
    position: relative;
    display: flex;
    height: 100%;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    padding-bottom: 46px;
    text-align: center;
    pointer-events: none;

    & h1 {
        max-width: 9em;
        font-size: 40px;
        font-weight: 540;
        line-height: 1.04;
        letter-spacing: -0.04em;
        text-wrap: balance;
        color: var(--color-fg-primary);
    }

    & p {
        margin-top: 14px;
        font-size: 15px;
        line-height: 22px;
        color: var(--color-fg-secondary);
    }
}

/* The light lands on the window's top edge, 56.7% of the way down the picture. */
.market-stage {
    position: relative;
}

.market-light {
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

:global(.dark:not(:has(> head > #workspace-theme)) .market-light) {
    display: block;
}

.market-window {
    max-width: 1300px;
    margin-inline: auto;
    padding: 6px;
    border-radius: 16px;
    background: var(--frame);
    box-shadow: var(--frame-edge);
}

.market-search {
    display: flex;
    height: 50px;
    align-items: center;
    gap: 12px;
    padding-inline: 14px;
    color: var(--quiet);
    cursor: text;

    & input {
        flex: 1;
        min-width: 0;
        height: 100%;
        border: 0;
        outline: 0;
        background: none;
        font-size: 16px;
        letter-spacing: -0.01em;
        color: var(--color-fg-primary);
    }

    & input::placeholder {
        color: var(--quiet);
        opacity: 1;
    }

    & input::-webkit-search-cancel-button {
        filter: grayscale(1);
    }

    & kbd {
        display: grid;
        width: 24px;
        height: 24px;
        place-items: center;
        border-radius: 6px;
        background: rgb(127 135 180 / 0.16);
        font-family: inherit;
        font-size: 13px;
    }

    &:focus-within kbd {
        visibility: hidden;
    }
}

.market-body {
    display: grid;
    grid-template-columns: 212px minmax(0, 1fr);
    border-radius: 11px;
    background: var(--panel);
    box-shadow: 0 0 0 1px var(--panel-edge);
}

.market-side {
    position: sticky;
    top: 0;
    align-self: start;
    padding: 14px 10px;

    & button {
        position: relative;
        display: flex;
        width: 100%;
        height: 34px;
        align-items: center;
        gap: 10px;
        padding-inline: 10px;
        border-radius: 8px;
        font-size: 13.5px;
        color: var(--color-fg-secondary);
        cursor: pointer;
    }

    & button:hover {
        background: rgb(127 135 180 / 0.1);
        color: var(--color-fg-primary);
    }

    & button:focus-visible {
        outline: 2px solid var(--ds-ring);
        outline-offset: 2px;
    }

    & button.apart {
        margin-top: 21px;
    }

    & button.apart::before {
        position: absolute;
        top: -11px;
        right: 0;
        left: 0;
        height: 1px;
        background: var(--rule);
        content: '';
    }

    & b {
        font-weight: 500;
        white-space: nowrap;
    }

    & button > span:last-child {
        margin-left: auto;
        font-size: 12.5px;
        font-variant-numeric: tabular-nums;
        color: var(--quiet);
    }

    & button[aria-pressed='true'] {
        background: #4c5ee6;
        box-shadow: inset 0 1px 0 rgb(255 255 255 / 0.24);
        color: #fff;
    }

    & button[aria-pressed='true'] > span:last-child {
        color: #e3e6fa;
    }
}

.market-main {
    container-type: inline-size;
    display: flex;
    min-width: 0;
    min-height: 520px;
    flex-direction: column;
    gap: 28px;
    padding: 26px 26px 32px;
    border-left: 1px solid var(--rule);
}

@container (width < 820px) {
    .market-body {
        grid-template-columns: minmax(0, 1fr);
    }

    .market-side {
        position: static;
        display: flex;
        overflow-x: auto;
        padding: 8px;
        border-bottom: 1px solid var(--rule);
        scrollbar-width: none;

        & button {
            width: auto;
            flex: none;
        }

        & button.apart {
            margin-top: 0;
        }

        & button.apart::before {
            display: none;
        }
    }

    .market-main {
        padding: 22px 16px 26px;
        border-left: 0;
    }
}

@container (width < 560px) {
    .market-hero {
        --r1: 242px;
        --r2: 338px;
        --drop: 60px;
        --tall: 314px;
    }

    .market-title {
        padding-bottom: 34px;

        & h1 {
            font-size: 31px;
        }

        & p {
            margin-top: 10px;
            font-size: 14px;
        }
    }
}

@media (width < 40rem) {
    .market {
        padding-inline: 12px;
    }

    .market-wheel {
        inset-inline: -12px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .market-wheel,
    .market-glint,
    .market-ring :is(ul, button) {
        animation: none;
    }
}
</style>
