<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import ServerosLogo from '@/components/dash/ServerosLogo.vue';

const props = defineProps<{
    status: number;
    home: { href: string; label: string };
    /** The address of the workspace they were in, when they can open it. */
    workspace: string | null;
    site: string;
    support: string;
}>();

const copy: Record<number, { title: string; body: string }> = {
    403: {
        title: trans('You can’t open this'),
        body: trans(
            'Your role doesn’t include this page. Ask an owner or admin of the workspace if you need it.',
        ),
    },
    404: {
        title: trans('This page doesn’t exist'),
        body: trans('It may have moved, or the link has a typo in it.'),
    },
    419: {
        title: trans('This page expired'),
        body: trans(
            'It was open for a while, so it needs a refresh before you carry on.',
        ),
    },
    429: {
        title: trans('Slow down a little'),
        body: trans(
            'That was a lot of requests in a short time. Wait a minute, then try again.',
        ),
    },
    500: {
        title: trans('Something broke on our side'),
        body: trans(
            'It’s not you. We’ve been told about it. Try again in a minute, and if it keeps happening, email :address.',
            { address: props.support },
        ),
    },
    503: {
        title: trans('Back in a moment'),
        body: trans(
            'We’re updating ServerOS right now. Your machines and apps keep running. Try again in a minute.',
        ),
    },
};

const message = computed(() => copy[props.status] ?? copy[500]);
const retry = computed(() => [419, 429, 500, 503].includes(props.status));

const pages = computed(() =>
    props.workspace !== null && props.status === 404
        ? [
              { label: trans('Machines'), page: 'machines' },
              { label: trans('Services'), page: 'services' },
              { label: trans('Updates'), page: 'updates' },
              { label: trans('Backups'), page: 'backups' },
              { label: trans('Monitors'), page: 'monitors' },
              { label: trans('Help'), page: 'help' },
          ].map(({ label, page }) => ({
              label,
              href: `${props.workspace}/${page}`,
          }))
        : [],
);

function reload(): void {
    window.location.reload();
}

function back(): void {
    if (window.history.length > 1) window.history.back();
    else window.location.href = props.home.href;
}
</script>

<template>
    <Head :title="message.title" />

    <!-- The same page as serveros.com's 404: the robot looks around for what isn't there. It's
         dark in every theme, and needs nothing from the dashboard, which may be what broke. -->
    <div class="error-page ds-root dark">
        <header>
            <a :href="site" :aria-label="$t('ServerOS home')">
                <ServerosLogo class="h-[21px]! w-[138px]!" />
            </a>
        </header>

        <main>
            <h1>{{ message.title }}</h1>
            <p>{{ message.body }}</p>
            <div class="go">
                <button v-if="retry" type="button" @click="reload">
                    {{ status === 419 ? $t('Refresh') : $t('Try again') }}
                </button>
                <a v-else :href="home.href">{{ $t(home.label) }}</a>
                <button type="button" class="alt" @click="back">
                    {{ $t('Go back') }}
                </button>
            </div>

            <div class="stage" aria-hidden="true">
                <img
                    class="light"
                    src="/images/errors/light.webp"
                    width="2400"
                    height="1590"
                    alt=""
                />
                <div class="robot">
                    <img
                        src="/images/errors/robot.webp"
                        srcset="
                            /images/errors/robot-560.webp 560w,
                            /images/errors/robot.webp     960w
                        "
                        sizes="(max-width: 639px) 340px, 520px"
                        width="960"
                        height="960"
                        alt=""
                        draggable="false"
                    />
                    <svg viewBox="0 0 1000 1000">
                        <g
                            transform="matrix(.979 .204 -.097 .995 391.5 524)"
                            fill="#aec8fa"
                        >
                            <g class="eyes">
                                <rect
                                    x="-134"
                                    y="-56"
                                    width="68"
                                    height="112"
                                    rx="6"
                                />
                                <rect
                                    x="66"
                                    y="-2"
                                    width="68"
                                    height="44"
                                    rx="6"
                                />
                            </g>
                        </g>
                    </svg>
                </div>
            </div>

            <nav v-if="pages.length" :aria-label="$t('Pages')">
                <a v-for="page in pages" :key="page.href" :href="page.href">{{
                    page.label
                }}</a>
            </nav>
        </main>

        <footer>
            <span v-if="status !== 404">{{
                $t('Error :status', { status: String(status) })
            }}</span>
            <span v-if="$page.props.brand?.company">{{
                `© ${new Date().getFullYear()} ${$page.props.brand.company}`
            }}</span>
        </footer>
    </div>
</template>

<style scoped>
.error-page {
    --font-ui: 'Spline Sans', ui-sans-serif, system-ui, sans-serif;

    position: relative;
    isolation: isolate;
    display: flex;
    flex-direction: column;
    min-height: 100svh;
    overflow: clip;
    background: #090915;
    font-family: var(--font-ui);
    color: #ffffff;
    color-scheme: dark;
    -webkit-font-smoothing: antialiased;
}

header {
    display: flex;
    padding: 24px 32px 0;
}

main {
    display: flex;
    flex: 1;
    flex-direction: column;
    align-items: center;
    padding: clamp(28px, 7svh, 84px) 16px 0;
    text-align: center;
}

h1 {
    margin: 0;
    font-family: 'Mona Sans', var(--font-ui);
    font-size: clamp(38px, 4.6vw, 64px);
    font-weight: 500;
    line-height: 1.02;
    letter-spacing: -0.045em;
    text-wrap: balance;
}

main > p {
    max-width: 520px;
    margin: 20px 0 0;
    font-size: 17px;
    line-height: 26px;
    letter-spacing: -0.01em;
    color: #e3e6fa;
    text-wrap: balance;
}

.go {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 10px;
    margin-top: 28px;
}

.go > * {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 164px;
    height: 36px;
    padding-inline: 20px;
    border-radius: 8px;
    background: #4c5ee6;
    box-shadow:
        inset 0 1px 0 rgb(255 255 255 / 0.24),
        0 1px 3px rgb(4 6 20 / 0.5);
    font-size: 14px;
    font-weight: 500;
    letter-spacing: -0.01em;
    color: #ffffff;
    white-space: nowrap;
    cursor: pointer;
}

.go > :hover {
    background: #5a6bea;
}

.go > .alt {
    background: linear-gradient(#ffffff, #e3e8ff);
    box-shadow: 0 1px 3px rgb(4 6 20 / 0.5);
    color: #090915;
}

.go > .alt:hover {
    background: #ffffff;
}

:is(a, button):focus-visible {
    border-radius: 8px;
    outline: 2px solid #a3b0e5;
    outline-offset: 4px;
}

.stage {
    position: relative;
    width: 100%;
    height: 400px;
}

.light {
    --h: 1300px;

    position: absolute;
    top: calc(250px - 0.607 * var(--h));
    left: 50%;
    z-index: -1;
    width: max(2050px, 142vw);
    max-width: none;
    height: var(--h);
    translate: -50%;
    pointer-events: none;
    filter: saturate(1.12);
    mask-image: linear-gradient(
        transparent 22%,
        rgb(0 0 0 / 0.05) 26%,
        rgb(0 0 0 / 0.2) 31%,
        rgb(0 0 0 / 0.5) 38%,
        rgb(0 0 0 / 0.82) 45%,
        #000 52%,
        #000 58%,
        transparent 82%
    );
}

.robot {
    position: absolute;
    top: -72px;
    left: 50%;
    width: 520px;
    aspect-ratio: 1;
    margin-left: -260px;
    pointer-events: none;
    user-select: none;
    animation: error-float 6s ease-in-out infinite alternate;
}

.robot > * {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
}

.eyes {
    animation: error-look 7s cubic-bezier(0.7, 0, 0.2, 1) infinite;
}

nav {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 10px 32px;
}

nav a {
    font-size: 16px;
    font-weight: 500;
    line-height: 26px;
    letter-spacing: -0.015em;
    text-decoration: underline;
    text-decoration-color: rgb(255 255 255 / 0.32);
    text-underline-offset: 5px;
}

nav a:hover {
    text-decoration-color: currentcolor;
}

footer {
    display: flex;
    justify-content: center;
    gap: 16px;
    padding: 28px 16px 24px;
    font-size: 12px;
    line-height: 16px;
    color: #a3b0e5;
}

@keyframes error-float {
    from {
        transform: translateY(-8px) rotate(-2.4deg);
    }
    to {
        transform: translateY(8px) rotate(-0.4deg);
    }
}

@keyframes error-look {
    0%,
    18%,
    82%,
    100% {
        transform: translate(0, 0);
    }
    24%,
    44% {
        transform: translate(-52px, 12px);
    }
    52%,
    74% {
        transform: translate(56px, -14px);
    }
}

@media (prefers-reduced-motion: reduce) {
    .robot,
    .eyes {
        animation: none;
    }
}

@media (max-width: 639px) {
    header {
        padding: 18px 16px 0;
    }

    .stage {
        height: 300px;
    }

    .light {
        top: calc(180px - 0.607 * var(--h));
    }

    .robot {
        top: -36px;
        width: 340px;
        margin-left: -170px;
    }

    nav {
        gap: 8px 24px;
    }
}
</style>
