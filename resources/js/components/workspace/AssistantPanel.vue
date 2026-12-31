<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import {
    ArrowUp,
    ArrowUpRight,
    ChartLine,
    Check,
    Copy,
    Maximize2,
    Minimize2,
    Eye,
    EyeOff,
    ImagePlus,
    Minus,
    SquarePen,
    X,
} from '@lucide/vue';
import { SolarSquare as Square } from '@/lib/solarIcons';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import type { Directive, DirectiveBinding } from 'vue';
import type { AssistantStep } from '@/composables/useAssistant';
import { useAssistant } from '@/composables/useAssistant';
import { useRobotSpot } from '@/composables/useRobotSpot';
import { useFileDrop } from '@/composables/useFileDrop';
import AssistantRobot from '@/components/assistant/AssistantRobot.vue';
import ChatChart from '@/components/assistant/ChatChart.vue';
import DashboardLook from '@/components/assistant/DashboardLook.vue';
import { suggestionsFor } from '@/components/assistant/suggestions';
import ReIcon from '@/components/icons/ReIcon.vue';
import AssistantModelPicker from '@/components/workspace/AssistantModelPicker.vue';
import { listenForAssistantDrops } from '@/lib/fileDrag';
import { imageForAi } from '@/lib/imageForAi';
import { attachImages } from '@/lib/imageAttach';
import { createCodeCopier, showAnswer } from '@/lib/codeCopy';
import { renderMarkdownNodes } from '@/lib/markdown';

const emit = defineEmits<{ close: [] }>();

const {
    open,
    items,
    expanded,
    follow,
    streaming,
    activity,
    allowance,
    send,
    decide,
    stop,
    clear,
    asking,
    composer: draft,
} = useAssistant();
const page = usePage();

const input = useTemplateRef<HTMLTextAreaElement>('input');
const filePicker = useTemplateRef<HTMLInputElement>('filePicker');
const MAX_IMAGES = 4;
const attachments = ref<string[]>([]);
const attachNote = ref<string | null>(null);
const scroller = useTemplateRef<HTMLElement>('scroller');
const copied = ref<number | null>(null);

const suggestions = computed(() => suggestionsFor(page.url.split('?')[0]));

const empty = computed(() => items.value.length === 0);

const thinking = computed(() => {
    if (!streaming.value) return false;
    return !items.value.some(
        (item) =>
            item.kind === 'step' &&
            (item.state === 'running' || item.state === 'waiting'),
    );
});

const waitingOnYou = computed(() =>
    items.value.some(
        (item) => item.kind === 'step' && item.state === 'waiting',
    ),
);

const glows = {
    working: 'rgb(94 113 242 / 0.26)',
    waiting: 'rgb(245 158 11 / 0.2)',
    failed: 'rgb(239 68 68 / 0.16)',
} as const;
const glow = computed(() =>
    activity.value ? glows[activity.value] : 'transparent',
);

// Murphy: large on an empty chat, in the header once it starts.
const homeSlot = useTemplateRef<HTMLElement>('homeSlot');
const headSlot = useTemplateRef<HTMLElement>('headSlot');
const robot = useTemplateRef<HTMLElement>('robot');
const panel = useTemplateRef<HTMLElement>('panel');
useRobotSpot({
    area: panel,
    robot,
    slot: () => (empty.value ? homeSlot.value : headSlot.value),
    moves: () => empty.value,
    floats: () => empty.value,
});

const smiling = ref(false);
let smile: ReturnType<typeof setTimeout> | undefined;
function cheer() {
    clearTimeout(smile);
    smiling.value = true;
    smile = setTimeout(() => (smiling.value = false), 2200);
}
onBeforeUnmount(() => clearTimeout(smile));
const mood = computed(() =>
    activity.value === 'working'
        ? 'thinking'
        : smiling.value
          ? 'happy'
          : 'calm',
);
watch(open, (now) => now && cheer(), { immediate: true });
watch(streaming, (now) => {
    const last = items.value.at(-1);
    if (!now && last?.kind === 'text') cheer();
});

const allowanceLow = computed(() => {
    const a = allowance.value;
    if (!a) return false;
    return a.limit - a.used <= Math.max(1, Math.ceil(a.limit * 0.2));
});

const allowanceLine = computed(() => {
    const a = allowance.value;
    if (!a) return null;
    const left = Math.max(0, a.limit - a.used);
    return trans(':left of :limit messages left this hour.', {
        left: String(left),
        limit: String(a.limit),
    });
});

function ask(text = draft.value) {
    if ((!text.trim() && attachments.value.length === 0) || streaming.value)
        return;
    void send(text, attachments.value);
    draft.value = '';
    attachments.value = [];
    attachNote.value = null;
    void nextTick(resize);
}

// Reference images: picked, pasted or dropped, shrunk to what a model reads.
async function attach(files: Iterable<File>) {
    attachNote.value = null;
    const note = await attachImages(
        files,
        {
            count: () => attachments.value.length,
            add: (src) => {
                attachments.value.push(src);
            },
        },
        MAX_IMAGES,
        imageForAi,
    );
    if (note === 'only-images')
        attachNote.value = trans('Only images can be attached here.');
    else if (note === 'limit')
        attachNote.value = trans('Up to :count images a message.', {
            count: String(MAX_IMAGES),
        });
    else if (note === 'unreadable')
        attachNote.value = trans('That image couldn’t be read.');
}

function onPick(event: Event) {
    const picker = event.target as HTMLInputElement;
    void attach(Array.from(picker.files ?? []));
    picker.value = '';
}

function onPaste(event: ClipboardEvent) {
    const files = Array.from(event.clipboardData?.files ?? []).filter((f) =>
        f.type.startsWith('image/'),
    );
    if (files.length === 0) return;
    event.preventDefault();
    void attach(files);
}

// Dropped anywhere on the panel or in the gap beside it; the page's deploy drop leaves both alone.
const {
    over: dropping,
    refused: dropRefused,
    listen,
} = useFileDrop((files) => void attach(files), { imagesOnly: true });
let stopDrops: (() => void) | undefined;
onMounted(() => {
    if (panel.value) stopDrops = listenForAssistantDrops(panel.value, listen);
});
onBeforeUnmount(() => stopDrops?.());

function onKeydown(event: KeyboardEvent) {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        ask();
    }
}

function resize() {
    const el = input.value;
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = `${Math.min(el.scrollHeight, 148)}px`;
}

async function copy(index: number, text: string) {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = index;
        setTimeout(() => (copied.value = null), 1500);
    } catch {}
}

function codeLabels() {
    return {
        copy: trans('Copy code'),
        copied: trans('Copied'),
    };
}

// The copied state lives on the button itself (see createCodeCopier), so the
// answer is not rendered again and keeps focus, selection and scroll.
const codeCopier = createCodeCopier({
    write: (text) => navigator.clipboard.writeText(text),
    labels: codeLabels,
});

type Answer = { text: string; index: number };

function renderAnswer(el: HTMLElement, { value }: DirectiveBinding<Answer>) {
    if (
        showAnswer(
            el,
            value.text,
            String(value.index),
            codeLabels(),
            renderMarkdownNodes,
        )
    )
        codeCopier.restore();
}

// v-answer puts an answer in as DOM nodes, not as an HTML string like v-html:
// nothing can edit the HTML after DOMPurify (see showAnswer).
const vAnswer: Directive<HTMLElement, Answer> = {
    mounted: renderAnswer,
    updated: renderAnswer,
};

onBeforeUnmount(() => codeCopier.dispose());

function pagePath(url: string | null | undefined): string | null {
    if (!url) return null;
    try {
        const target = new URL(url, window.location.href);
        return target.origin === window.location.origin
            ? target.pathname + target.search
            : null;
    } catch {
        return null;
    }
}

function stateLabel(item: AssistantStep): string {
    switch (item.state) {
        case 'running':
            return trans('Working');
        case 'waiting':
            return trans('Needs your approval');
        case 'done':
            return trans('Done');
        case 'failed':
            return trans('Failed');
        case 'declined':
            return trans('Declined');
        default:
            return trans('Skipped');
    }
}

watch(
    () =>
        items.value
            .map((item) =>
                item.kind === 'step'
                    ? `${item.state}${item.summary ?? ''}`
                    : item.kind === 'chart'
                      ? item.id
                      : item.text.length,
            )
            .join(),
    async () => {
        const el = scroller.value;
        if (!el) return;
        const atBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 120;
        await nextTick();
        if (atBottom || !streaming.value) {
            el.scrollTop = el.scrollHeight;
        }
    },
);

function onProseClick(event: MouseEvent) {
    const copyButton = (event.target as Element | null)?.closest(
        'button[data-code-copy]',
    );
    if (copyButton) {
        void codeCopier.copy(copyButton);
        return;
    }
    if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
    )
        return;
    const link = (event.target as Element | null)?.closest('a[href]');
    const path = link ? pagePath(link.getAttribute('href')) : null;
    if (path && link?.getAttribute('target') !== '_blank') {
        event.preventDefault();
        router.visit(path);
    }
}

function focus() {
    input.value?.focus();
}

defineExpose({ focus });

// The header controls are plain icons: a soft background only on hover.
const headerButton =
    'flex size-8 cursor-pointer items-center justify-center rounded-[7px] text-(--ds-text-muted) transition-colors hover:bg-(--ds-hover) hover:text-(--ds-text) active:bg-(--ds-active)';

const focusRing =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <section
        ref="panel"
        class="relative isolate flex h-full min-h-0 flex-col overflow-hidden font-ui text-(--ds-text) max-lg:pt-[env(safe-area-inset-top)]"
        :aria-label="$t('Ask AI')"
    >
        <div
            class="assistant-glow pointer-events-none absolute inset-0 -z-10"
            :style="{ '--assistant-glow': glow }"
            aria-hidden="true"
        />
        <div
            class="assistant-light pointer-events-none absolute inset-0 -z-10"
            :class="{ 'opacity-0': !empty }"
            aria-hidden="true"
        />
        <header
            class="flex h-13 shrink-0 items-center gap-1.5 border-b pr-2 pl-2.5 transition-colors duration-300"
            :class="empty ? 'border-transparent' : 'border-(--ds-divider)'"
        >
            <span
                ref="headSlot"
                class="-mt-1.5 size-12 shrink-0"
                aria-hidden="true"
            />
            <h2
                class="grow text-[15px]/5 font-medium tracking-[-0.01em] transition-opacity duration-300"
                :class="{ 'opacity-0': empty }"
            >
                Murphy
            </h2>
            <div class="flex items-center gap-0.5">
                <button
                    type="button"
                    :class="[
                        headerButton,
                        focusRing,
                        follow ? 'text-(--ds-text)!' : '',
                    ]"
                    :title="
                        follow
                            ? $t(
                                  'Following along: the page goes where Ask AI works',
                              )
                            : $t('Follow along')
                    "
                    :aria-label="$t('Follow along')"
                    :aria-pressed="follow"
                    @click="follow = !follow"
                >
                    <Eye v-if="follow" class="size-3.5" :stroke-width="1.7" />
                    <EyeOff v-else class="size-3.5" :stroke-width="1.7" />
                </button>
                <button
                    v-if="!empty"
                    type="button"
                    :class="[headerButton, focusRing]"
                    :title="$t('New chat')"
                    :aria-label="$t('New chat')"
                    @click="(clear(), focus())"
                >
                    <SquarePen class="size-3.5" :stroke-width="1.7" />
                </button>
                <button
                    type="button"
                    :class="[headerButton, focusRing, 'max-lg:hidden']"
                    :title="expanded ? $t('Shrink') : $t('Expand')"
                    :aria-label="
                        expanded ? $t('Shrink panel') : $t('Expand panel')
                    "
                    :aria-pressed="expanded"
                    @click="expanded = !expanded"
                >
                    <Minimize2
                        v-if="expanded"
                        class="mi-shrink size-3.5"
                        :stroke-width="1.7"
                    />
                    <Maximize2
                        v-else
                        class="mi-grow size-3.5"
                        :stroke-width="1.7"
                    />
                </button>
                <button
                    type="button"
                    :class="[headerButton, focusRing]"
                    :title="$t('Close')"
                    :aria-label="$t('Close')"
                    @click="emit('close')"
                >
                    <X class="mi-close size-3.5" :stroke-width="1.7" />
                </button>
            </div>
        </header>

        <div
            ref="scroller"
            class="min-h-0 grow overflow-y-auto overscroll-contain"
            :class="empty ? 'assistant-home' : 'assistant-scroll px-4'"
        >
            <div v-if="empty" class="flex min-h-full flex-col justify-end">
                <div class="mx-auto w-full max-w-[720px] px-5 pb-6">
                    <div
                        ref="homeSlot"
                        class="assistant-slot -mb-5 -ml-7 size-[212px]"
                        aria-hidden="true"
                    />
                    <p
                        class="assistant-rise text-[27px]/8 font-medium tracking-[-0.03em] text-(--ds-text-strong)"
                    >
                        {{ $t('Hi, I’m Murphy.') }}<br />{{
                            $t('What can I do for you?')
                        }}
                    </p>
                </div>
                <div class="rounded-t-[20px] bg-surface-main pt-3">
                    <ul
                        data-assistant-idle
                        class="mx-auto flex w-full max-w-[744px] flex-col gap-1.5 px-3 pb-3"
                    >
                        <li
                            v-for="(suggestion, n) in suggestions"
                            :key="suggestion.text"
                            class="assistant-rise"
                            :style="{ animationDelay: `${60 + n * 30}ms` }"
                        >
                            <button
                                type="button"
                                class="assistant-row flex min-h-11 w-full cursor-pointer items-center gap-3 rounded-[12px] px-3.5 py-2.5 text-left text-[13.5px]/5 text-(--ds-text)"
                                :class="focusRing"
                                @click="ask(suggestion.text)"
                            >
                                <ReIcon
                                    :name="suggestion.icon"
                                    :size="18"
                                    class="text-(--ds-blue)"
                                />
                                {{ suggestion.text }}
                            </button>
                        </li>
                    </ul>
                </div>
            </div>

            <ol
                v-else
                class="mx-auto flex w-full max-w-[720px] flex-col gap-3 py-5"
                aria-live="polite"
            >
                <li
                    v-for="(item, index) in items"
                    :key="
                        item.kind === 'step' || item.kind === 'chart'
                            ? item.id
                            : `i${index}`
                    "
                    class="flex flex-col"
                    :class="{
                        'items-end': item.kind === 'user',
                        'mt-3': item.kind === 'user' && index > 0,
                    }"
                >
                    <template v-if="item.kind === 'user'">
                        <div
                            v-if="item.images?.length"
                            class="mb-1.5 flex max-w-[85%] flex-wrap justify-end gap-1.5"
                        >
                            <img
                                v-for="(image, n) in item.images"
                                :key="n"
                                :src="image"
                                :alt="
                                    $t('Image :n you sent', {
                                        n: String(n + 1),
                                    })
                                "
                                class="size-20 rounded-[8px] object-cover shadow-[0_0_0_1px_var(--ds-border)]"
                            />
                        </div>
                        <p
                            v-if="item.about"
                            class="mb-1 flex max-w-[85%] items-center gap-1.5 text-[12px]/4 text-(--ds-text-muted)"
                        >
                            <ChartLine
                                class="size-3.5 shrink-0"
                                :stroke-width="1.8"
                                aria-hidden="true"
                            />
                            <span class="truncate" :title="item.about">{{
                                item.about
                            }}</span>
                        </p>
                        <p
                            v-if="item.text"
                            class="assistant-bubble max-w-[85%] rounded-[16px] rounded-br-[5px] px-3.5 py-2 text-[13px]/5 break-words whitespace-pre-wrap"
                        >
                            {{ item.text }}
                        </p>
                    </template>

                    <p
                        v-else-if="item.kind === 'error'"
                        class="text-[13px]/5 text-(--ds-red)"
                    >
                        {{ item.text }}
                    </p>

                    <ChatChart
                        v-else-if="item.kind === 'chart'"
                        :chart="item.chart"
                    />

                    <div
                        v-else-if="
                            item.kind === 'step' &&
                            item.approval &&
                            item.state === 'waiting'
                        "
                        class="agent-approval overflow-hidden rounded-[10px] border border-(--ds-border) bg-(--ds-frame)"
                    >
                        <div class="flex items-start gap-2.5 px-3.5 pt-3">
                            <span
                                class="mt-1 size-2 shrink-0 rounded-full"
                                :class="
                                    item.approval.destructive
                                        ? 'bg-(--ds-red)'
                                        : 'bg-(--ds-amber)'
                                "
                                aria-hidden="true"
                            />
                            <div class="min-w-0 grow">
                                <p class="text-[13px]/5 font-medium">
                                    {{ item.title }}
                                </p>
                                <p class="text-[12px]/4 text-(--ds-text-muted)">
                                    {{
                                        item.approval.destructive
                                            ? $t(
                                                  'This can’t be undone. Check it before you approve.',
                                              )
                                            : $t(
                                                  'Murphy wants to make this change.',
                                              )
                                    }}
                                </p>
                            </div>
                        </div>
                        <DashboardLook
                            v-if="item.approval.preview"
                            :look="item.approval.preview"
                            class="mx-3.5 mt-3 rounded-[9px] bg-(--ds-panel) p-3"
                        />
                        <dl
                            v-if="item.approval.fields.length"
                            class="mx-3.5 mt-2.5 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 rounded-[7px] bg-(--ds-panel) px-3 py-2 text-[12px]/4"
                        >
                            <template
                                v-for="field in item.approval.fields"
                                :key="field.label"
                            >
                                <dt class="text-(--ds-text-muted)">
                                    {{ field.label }}
                                </dt>
                                <dd
                                    class="max-h-60 min-w-0 overflow-y-auto font-mono break-words whitespace-pre-wrap text-(--ds-text-secondary)"
                                >
                                    {{ field.value }}
                                </dd>
                            </template>
                        </dl>
                        <div
                            class="flex flex-wrap items-center gap-1.5 px-3.5 py-3"
                        >
                            <button
                                type="button"
                                :data-agent-approve="item.id"
                                class="flex h-7 cursor-pointer items-center gap-1.5 rounded-[7px] px-3 text-[12px]/4 font-medium transition-[scale,background-color] active:scale-[0.97] disabled:cursor-default disabled:opacity-50"
                                :class="[
                                    focusRing,
                                    item.approval.destructive
                                        ? 'bg-(--ds-red) text-white hover:bg-[color-mix(in_srgb,var(--ds-red)_88%,black)] dark:bg-[color-mix(in_srgb,var(--ds-red)_75%,black)] dark:hover:bg-[color-mix(in_srgb,var(--ds-red)_65%,black)]'
                                        : 'bg-(--ds-primary-bg) text-(--ds-primary-text) hover:bg-(--ds-primary-bg-hover)',
                                ]"
                                :disabled="streaming"
                                @click="decide(item, true)"
                            >
                                <Check class="size-3.5" :stroke-width="2.2" />
                                {{ $t('Approve') }}
                            </button>
                            <button
                                v-if="!item.approval.alwaysAsk"
                                type="button"
                                class="assistant-key h-7 cursor-pointer rounded-[7px] px-2.5 text-[12px]/4"
                                :class="focusRing"
                                :disabled="streaming"
                                :title="
                                    $t(
                                        'Approve this and any other change in this chat that can be undone',
                                    )
                                "
                                @click="decide(item, true, true)"
                            >
                                {{ $t('Approve all in this chat') }}
                            </button>
                            <button
                                type="button"
                                class="h-7 cursor-pointer rounded-[7px] px-2.5 text-[12px]/4 text-(--ds-text-muted) hover:text-(--ds-text) disabled:cursor-default disabled:opacity-50"
                                :class="focusRing"
                                :disabled="streaming"
                                @click="decide(item, false)"
                            >
                                {{ $t('Decline') }}
                            </button>
                        </div>
                    </div>

                    <div
                        v-else-if="item.kind === 'step'"
                        class="agent-step flex min-w-0 items-start gap-2 text-[12.5px]/5"
                    >
                        <span
                            class="mt-0.5 flex size-4 shrink-0 items-center justify-center"
                            :title="stateLabel(item)"
                        >
                            <span
                                v-if="item.state === 'running'"
                                class="assistant-pulse size-2 rounded-full"
                            />
                            <Check
                                v-else-if="item.state === 'done'"
                                class="size-3.5 text-(--ds-green)"
                                :stroke-width="2.2"
                            />
                            <X
                                v-else-if="item.state === 'failed'"
                                class="size-3.5 text-(--ds-red)"
                                :stroke-width="2.2"
                            />
                            <Minus
                                v-else
                                class="size-3.5 text-(--ds-text-muted)"
                                :stroke-width="2"
                            />
                            <span class="sr-only">{{ stateLabel(item) }}</span>
                        </span>
                        <div class="min-w-0 grow">
                            <p class="flex min-w-0 items-baseline gap-1.5">
                                <span
                                    class="line-clamp-2 min-w-0"
                                    :title="item.title"
                                    :class="
                                        item.state === 'running'
                                            ? 'assistant-thinking'
                                            : 'text-(--ds-text-secondary)'
                                    "
                                    >{{ item.title }}</span
                                >
                                <span
                                    v-if="item.detail"
                                    class="shrink-[99] truncate text-(--ds-text-muted)"
                                    :title="item.detail"
                                    >{{ item.detail }}</span
                                >
                            </p>
                            <p
                                v-if="item.summary && item.state !== 'done'"
                                class="text-[12px]/4"
                                :class="
                                    item.state === 'failed'
                                        ? 'text-(--ds-red)'
                                        : 'text-(--ds-text-muted)'
                                "
                            >
                                {{ item.summary }}
                            </p>
                        </div>
                        <span
                            v-if="
                                item.state === 'done' &&
                                item.summary &&
                                item.summary !== 'Done'
                            "
                            class="max-w-2/5 min-w-0 shrink-0 truncate text-right text-[12px]/5 text-(--ds-text-muted)"
                            :title="item.summary"
                            >{{ item.summary }}</span
                        >
                        <Link
                            v-if="pagePath(item.url)"
                            :href="pagePath(item.url)!"
                            class="flex size-5 shrink-0 items-center justify-center rounded-[5px] text-(--ds-text-muted) hover:bg-(--ds-hover) hover:text-(--ds-text)"
                            :class="focusRing"
                            :title="$t('Open')"
                            :aria-label="$t('Open')"
                        >
                            <ArrowUpRight
                                class="size-3.5"
                                :stroke-width="1.8"
                            />
                        </Link>
                    </div>

                    <template v-else-if="item.kind === 'text'">
                        <div
                            v-answer="{ text: item.text, index }"
                            class="assistant-prose text-[13px]/[1.6] text-(--ds-text-secondary)"
                            @click="onProseClick"
                        />
                        <div
                            v-if="!(streaming && index === items.length - 1)"
                            class="mt-1 -ml-1.5 flex items-center"
                        >
                            <button
                                type="button"
                                class="flex h-7 cursor-pointer items-center gap-1.5 rounded-md px-1.5 text-[12px]/4 text-(--ds-text-muted) hover:bg-(--ds-hover) hover:text-(--ds-text)"
                                :class="focusRing"
                                :aria-label="
                                    copied === index
                                        ? $t('Copied')
                                        : $t('Copy answer')
                                "
                                :title="
                                    copied === index ? $t('Copied') : $t('Copy')
                                "
                                @click="copy(index, item.text)"
                            >
                                <Check
                                    v-if="copied === index"
                                    class="mi-pop size-3.5 text-(--ds-green)"
                                    :stroke-width="2"
                                />
                                <Copy
                                    v-else
                                    class="mi-copy size-3.5"
                                    :stroke-width="1.75"
                                />
                                {{
                                    copied === index
                                        ? $t('Copied')
                                        : $t('Copy answer')
                                }}
                            </button>
                        </div>
                    </template>
                </li>

                <li v-if="thinking">
                    <p class="assistant-thinking text-[13px]/5">
                        {{ ' ' + $t('Thinking…') + ' ' }}
                    </p>
                </li>
            </ol>
        </div>

        <form
            class="w-full shrink-0 px-3 pt-1 pb-3 max-lg:pb-[max(0.75rem,env(safe-area-inset-bottom))]"
            :class="{ 'bg-surface-main': empty }"
            @submit.prevent="ask()"
        >
            <div class="mx-auto w-full max-w-[720px]">
                <div
                    v-if="attachments.length"
                    class="mb-2 flex flex-wrap gap-1.5"
                    :aria-label="$t('Images to send')"
                >
                    <div
                        v-for="(image, n) in attachments"
                        :key="n"
                        class="group relative"
                    >
                        <img
                            :src="image"
                            :alt="$t('Image :n', { n: String(n + 1) })"
                            class="size-14 rounded-[8px] object-cover shadow-[0_0_0_1px_var(--ds-border)]"
                        />
                        <button
                            type="button"
                            class="absolute -top-1.5 -right-1.5 flex size-5 cursor-pointer items-center justify-center rounded-full bg-(--ds-text) text-(--ds-frame) shadow-sm"
                            :class="focusRing"
                            :aria-label="
                                $t('Remove image :n', { n: String(n + 1) })
                            "
                            @click="attachments.splice(n, 1)"
                        >
                            <X class="size-3" :stroke-width="2.4" />
                        </button>
                    </div>
                </div>
                <div
                    v-if="asking"
                    class="mb-2 flex w-fit max-w-full items-center gap-1.5 rounded-[8px] bg-(--ds-active) py-1 pr-1 pl-2 text-[12px]/4 text-(--ds-text-secondary)"
                >
                    <ChartLine
                        class="size-3.5 shrink-0"
                        :stroke-width="1.8"
                        aria-hidden="true"
                    />
                    <span class="truncate" :title="asking.title">{{
                        $t('About :chart', { chart: asking.title })
                    }}</span>
                    <button
                        type="button"
                        class="flex size-5 shrink-0 cursor-pointer items-center justify-center rounded-[5px] text-(--ds-text-muted) hover:bg-(--ds-hover) hover:text-(--ds-text)"
                        :class="focusRing"
                        :aria-label="$t('Not about this chart')"
                        @click="asking = null"
                    >
                        <X class="size-3" :stroke-width="2.2" />
                    </button>
                </div>
                <p
                    v-if="attachNote"
                    class="mb-2 text-[12px]/4 text-(--ds-text-muted)"
                    role="status"
                >
                    {{ attachNote }}
                </p>
                <div
                    class="assistant-input relative rounded-[14px] px-3 pt-2 pb-1.5"
                    :class="{ 'outline-2 outline-(--ds-ring)': dropping }"
                >
                    <span
                        v-if="dropping"
                        class="pointer-events-none absolute inset-0 z-10 flex items-center justify-center rounded-[14px] bg-(--ds-frame) text-[13px]/5 font-medium text-(--ds-text)"
                        aria-hidden="true"
                    >
                        {{
                            dropRefused
                                ? $t('Only images can be attached here.')
                                : $t('Drop images to attach')
                        }}
                    </span>
                    <label for="assistant-input" class="sr-only">{{
                        $t('Ask or tell Ask AI what to do')
                    }}</label>
                    <textarea
                        id="assistant-input"
                        ref="input"
                        v-model="draft"
                        rows="1"
                        :placeholder="
                            waitingOnYou
                                ? $t(
                                      'Approve above, or say what to do instead…',
                                  )
                                : asking
                                  ? $t('What do you want to know about it?')
                                  : $t('Ask, or tell me what to do…')
                        "
                        class="block max-h-37 min-h-7 w-full resize-none bg-transparent py-1 text-[13px]/5 text-(--ds-text) outline-none placeholder:text-(--ds-text-muted) max-lg:text-[16px]/6"
                        @input="resize"
                        @keydown="onKeydown"
                        @paste="onPaste"
                    />
                    <input
                        ref="filePicker"
                        type="file"
                        accept="image/png,image/jpeg,image/webp,image/gif"
                        multiple
                        class="sr-only"
                        tabindex="-1"
                        @change="onPick"
                    />
                    <div class="mt-1 flex items-center gap-1">
                        <button
                            type="button"
                            class="-ml-1.5 flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[7px] text-(--ds-text-muted) hover:bg-(--ds-hover) hover:text-(--ds-text) disabled:cursor-default disabled:opacity-50"
                            :class="focusRing"
                            :disabled="attachments.length >= MAX_IMAGES"
                            :aria-label="$t('Add images')"
                            :title="
                                $t(
                                    'Add images. You can paste or drop them too.',
                                )
                            "
                            @click="filePicker?.click()"
                        >
                            <ImagePlus class="size-4" :stroke-width="1.9" />
                        </button>
                        <span class="grow" />
                        <AssistantModelPicker mode="button" />
                        <button
                            v-if="streaming"
                            type="button"
                            class="assistant-key flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[7px]"
                            :class="focusRing"
                            :aria-label="$t('Stop')"
                            :title="$t('Stop')"
                            @click="stop"
                        >
                            <Square class="size-3" fill="currentColor" />
                        </button>
                        <button
                            v-else
                            type="submit"
                            class="assistant-key assistant-send flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[9px] disabled:cursor-default"
                            :class="focusRing"
                            :disabled="
                                !draft.trim() && attachments.length === 0
                            "
                            :aria-label="$t('Send')"
                            :title="$t('Send')"
                        >
                            <ArrowUp class="size-4" :stroke-width="2.2" />
                        </button>
                    </div>
                </div>
                <div
                    data-assistant-idle
                    class="mt-2 space-y-0.5 text-center text-[12px]/4 text-(--ds-text-muted)"
                >
                    <p>
                        {{
                            ' ' +
                            $t(
                                'Changes wait for your approval. Answers can be wrong.',
                            ) +
                            ' '
                        }}
                        <AssistantModelPicker mode="note" />
                    </p>
                    <p
                        v-if="allowanceLine"
                        :class="allowanceLow ? 'text-(--ds-amber)' : ''"
                    >
                        {{ allowanceLine }}
                    </p>
                </div>
            </div>
        </form>
        <div
            ref="robot"
            class="pointer-events-none absolute top-0 left-0 w-[212px] origin-top-left opacity-0"
            aria-hidden="true"
        >
            <AssistantRobot :mood="mood" class="assistant-robot" />
        </div>
    </section>
</template>
