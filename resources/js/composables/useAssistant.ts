import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, effectScope, nextTick, ref, watch } from 'vue';
import type { ChartKind, Condition, Query } from '@/components/explore/explore';
import { chatKey, forgetChats } from '@/lib/assistantChats';
import { errorMessage, reasonIn, statusMessage } from '@/lib/errors';
import { onWorkspace } from '@/lib/workspaceRoute';
import { assistant } from '@/routes/workspace';
import assistantRoutes from '@/routes/workspace/assistant';

export type StepState =
    | 'running'
    | 'waiting'
    | 'done'
    | 'failed'
    | 'declined'
    | 'skipped';

export type AssistantStep = {
    kind: 'step';
    id: string;
    tool: string;
    title: string;
    detail: string;
    state: StepState;
    summary?: string;
    url?: string | null;
    approval?: {
        fields: { label: string; value: string }[];
        destructive: boolean;
        alwaysAsk: boolean;
        preview: DashboardLook | null;
    };
};

/** What a dashboard will look like, to approve before it's made. */
export type DashboardLook = {
    kind: 'dashboard';
    name: string;
    charts: {
        title: string;
        kind: 'chart' | 'note';
        chart?: ChartKind;
        w: number;
        h: number;
        /** What it shows now, in a few words. */
        shows?: string;
        mark?: 'new' | 'changed';
    }[];
    /** Titles of the charts that go. */
    gone?: string[];
};

/** A chart Murphy drew in the chat. Only the question is kept: the figures are asked for again. */
export type DrawnChart = {
    title: string;
    text: string;
    query: Query;
    chart: ChartKind;
} & ({ range: string } | { from: number; to: number });

/** The chart someone is asking about, sent along with the message. */
export type AskedChart = {
    title: string;
    /** As text. */
    query: string;
    filters?: Condition[];
} & ({ range: string } | { from: number; to: number });

export type AssistantItem =
    | {
          kind: 'user';
          text: string;
          images?: string[];
          /** The chart it was asked about. */
          about?: string;
      }
    | { kind: 'text'; text: string }
    | { kind: 'error'; text: string }
    | { kind: 'chart'; id: string; chart: DrawnChart }
    | AssistantStep;

export type ModelOption = {
    provider: string;
    label: string;
    default: string;
    models: { id: string; label: string }[];
};

export type AssistantAllowance = {
    used: number;
    limit: number;
    ownKey: boolean;
    resetsIn: number | null;
};

type AgentEvent =
    | { type: 'chat'; id: string; model?: string | null }
    | { type: 'text'; text: string }
    | {
          type: 'step';
          id: string;
          tool: string;
          title: string;
          detail: string;
      }
    | { type: 'running'; id: string }
    | {
          type: 'result';
          id: string;
          ok: boolean;
          state: StepState;
          summary: string;
          url?: string | null;
      }
    | {
          type: 'approval';
          id: string;
          tool: string;
          title: string;
          detail: string;
          fields: { label: string; value: string }[];
          destructive: boolean;
          alwaysAsk?: boolean;
          preview?: DashboardLook | null;
          url: string | null;
      }
    | { type: 'chart'; id: string; chart: DrawnChart }
    | { type: 'navigate'; url: string; target: string }
    | { type: 'error'; message: string }
    | { type: 'ping' }
    | { type: 'done'; allowance: AssistantAllowance };

const OPEN_KEY = 'assistant-open';
const EXPANDED_KEY = 'assistant-expanded';
const FOLLOW_KEY = 'assistant-follow';
const MODEL_KEY = 'assistant-model';

function read<T>(storage: () => Storage, key: string, fallback: T): T {
    try {
        const value = storage().getItem(key);
        return value === null ? fallback : (JSON.parse(value) as T);
    } catch {
        return fallback;
    }
}

function write(storage: () => Storage, key: string, value: unknown): void {
    try {
        storage().setItem(key, JSON.stringify(value));
    } catch {}
}

// Below the sidebar's width the panel covers the whole page, so a page never loads with it open.
function besideThePage(): boolean {
    return (
        typeof window !== 'undefined' &&
        window.matchMedia('(min-width: 64rem)').matches
    );
}

const open = ref<boolean>(
    besideThePage() && read(() => localStorage, OPEN_KEY, false),
);
const expanded = ref<boolean>(read(() => localStorage, EXPANDED_KEY, false));
const follow = ref<boolean>(read(() => localStorage, FOLLOW_KEY, true));
const chatId = ref<string | null>(null);
const items = ref<AssistantItem[]>([]);
/** Whose chat is loaded, and where: null until the first page is known. */
let user: number | null = null;
let workspace: number | null = null;
const streaming = ref(false);
const allowance = ref<AssistantAllowance | null>(null);
const modelOptions = ref<ModelOption[] | null>(null);
const model = ref<string | null>(read(() => localStorage, MODEL_KEY, null));
const activeModel = ref<string | null>(null);
let controller: AbortController | null = null;
let stoppedByUser = false;

watch(open, (value) => write(() => localStorage, OPEN_KEY, value));
watch(expanded, (value) => write(() => localStorage, EXPANDED_KEY, value));
watch(model, (value) => write(() => localStorage, MODEL_KEY, value));
watch(follow, (value) => write(() => localStorage, FOLLOW_KEY, value));
watch(
    [chatId, items],
    () => {
        if (user === null || workspace === null) return;
        write(() => sessionStorage, chatKey(user, workspace), {
            id: chatId.value,
            items: items.value,
        });
    },
    // At once, so a chat is never saved under whoever signs in next.
    { deep: true, flush: 'sync' },
);

/**
 * Shows the chat of whoever is signed in, in the workspace they're looking
 * at. The tab outlives a sign-out, so another person's chat is put away and
 * deleted as soon as the page is somebody else's, or nobody's.
 */
function follows(nextUser: number | null, nextWorkspace: number | null): void {
    const samePerson = nextUser === user;
    // Pages outside a workspace, like their profile, keep the one they had.
    if (samePerson && (nextWorkspace === null || nextWorkspace === workspace))
        return;
    stop();
    user = null;
    workspace = null;
    chatId.value = null;
    items.value = [];
    activeModel.value = null;
    allowance.value = null;
    modelOptions.value = null;
    modelsLoading = null;
    if (!samePerson) {
        composer.value = '';
        forgetChats(nextUser);
    }
    if (nextUser !== null && nextWorkspace !== null) {
        const saved = read<{ id: string | null; items: AssistantItem[] }>(
            () => sessionStorage,
            chatKey(nextUser, nextWorkspace),
            { id: null, items: [] },
        );
        for (const item of saved.items) {
            if (item.kind === 'step' && item.state === 'running') {
                item.state = 'skipped';
                item.summary =
                    'Interrupted: the page reloaded. Its page shows how it ended.';
            }
        }
        chatId.value = saved.id;
        items.value = saved.items;
    }
    user = nextUser;
    workspace = nextWorkspace;
}

let following = false;

function followPage(): void {
    if (following) return;
    following = true;
    const page = usePage<{ workspace?: { id?: number } }>();
    // Its own scope, so it goes on after the component that asked first is gone.
    effectScope(true).run(() =>
        watch(
            () =>
                [
                    page.props.auth?.user?.id ?? null,
                    page.props.workspace?.id ?? null,
                ] as const,
            ([nextUser, nextWorkspace]) => follows(nextUser, nextWorkspace),
            { immediate: true, flush: 'sync' },
        ),
    );
}

const activity = computed<'working' | 'waiting' | 'failed' | null>(() => {
    if (
        items.value.some(
            (item) => item.kind === 'step' && item.state === 'waiting',
        )
    )
        return 'waiting';
    if (streaming.value) return 'working';
    return items.value[items.value.length - 1]?.kind === 'error'
        ? 'failed'
        : null;
});

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

function step(id: string): AssistantStep | undefined {
    return items.value.find(
        (item): item is AssistantStep => item.kind === 'step' && item.id === id,
    );
}

function busyOnPage(): boolean {
    const active = document.activeElement;
    const inChat = (el: Element | null) =>
        !!el?.closest('#assistant-panel, [data-assistant-sheet]');
    if (
        active instanceof HTMLElement &&
        !inChat(active) &&
        (active.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName))
    ) {
        return true;
    }

    return Array.from(
        document.querySelectorAll('[role="dialog"][data-state="open"]'),
    ).some(
        (dialog) =>
            !inChat(dialog) &&
            !dialog.querySelector('#assistant-panel, [data-assistant-sheet]'),
    );
}

const THEME_TOOLS = ['update_dashboard_theme', 'publish_dashboard_theme'];

/** What's typed in the chat box, so other pages can start a message. */
const composer = ref('');
/** The chart the next message is about. */
const asking = ref<AskedChart | null>(null);

function samePage(url: string): string | null {
    try {
        const target = new URL(url, window.location.href);
        if (target.origin !== window.location.origin) return null;
        return target.pathname + target.search;
    } catch {
        return null;
    }
}

/** A dashboard or an alert Murphy changed while someone has it open. */
function refreshed(url: string | null | undefined): boolean {
    const path = url ? samePage(url) : null;
    if (
        path !== window.location.pathname ||
        !/\/monitors\/(dashboards|alerts)\/\d+$/.test(path)
    ) {
        return false;
    }
    router.reload({ only: ['dashboard', 'alert', 'events'] });

    return true;
}

function go(url: string): void {
    if (refreshed(url) || !follow.value) return;
    const path = samePage(url);
    if (!path) return;
    if (busyOnPage()) return;
    const here = window.location.pathname + window.location.search;
    if (path === here) return;
    router.visit(path, { preserveScroll: false });
}

function handle(event: AgentEvent): void {
    switch (event.type) {
        case 'chat':
            chatId.value = event.id;
            activeModel.value = event.model ?? null;
            break;
        case 'text':
            items.value.push({ kind: 'text', text: event.text });
            break;
        case 'step':
            items.value.push({
                kind: 'step',
                id: event.id,
                tool: event.tool,
                title: event.title,
                detail: event.detail,
                state: 'running',
            });
            break;
        case 'running': {
            const s = step(event.id);
            if (s) s.state = 'running';
            break;
        }
        case 'result': {
            const s = step(event.id);
            if (s) {
                s.state = event.state;
                s.summary = event.summary;
                s.url = event.url ?? null;
                if (event.ok && THEME_TOOLS.includes(s.tool)) {
                    // Show the theme Ask AI just changed, without leaving the page.
                    router.reload({
                        only: [
                            'workspaceTheme',
                            'css',
                            'hasDraft',
                            'publishedCss',
                            'publishedAt',
                        ],
                    });
                }
                if (event.ok && s.tool === 'set_appearance_mode') {
                    // Show the mode Ask AI just saved, as the appearance switch does.
                    router.reload({ only: ['auth'] });
                }
            }
            break;
        }
        case 'approval':
            items.value.push({
                kind: 'step',
                id: event.id,
                tool: event.tool,
                title: event.title,
                detail: event.detail,
                state: 'waiting',
                approval: {
                    fields: event.fields,
                    destructive: event.destructive,
                    alwaysAsk: event.alwaysAsk ?? event.destructive,
                    preview: event.preview ?? null,
                },
            });
            if (event.url) go(event.url);
            break;
        case 'chart':
            items.value.push({
                kind: 'chart',
                id: event.id,
                chart: event.chart,
            });
            break;
        case 'navigate':
            go(event.url);
            break;
        case 'error':
            items.value.push({ kind: 'error', text: event.message });
            break;
        case 'done':
            allowance.value = event.allowance;
            break;
    }
}

async function post(url: string, body: Record<string, unknown>): Promise<void> {
    streaming.value = true;
    controller = new AbortController();
    stoppedByUser = false;
    let finished = false;

    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            signal: controller.signal,
            headers: {
                Accept: 'application/json, application/x-ndjson',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf(),
            },
            body: JSON.stringify(body),
        });

        if (!response.ok || !response.body) {
            const json = await response.json().catch(() => ({}));
            if (json.allowance) allowance.value = json.allowance;
            if (response.status === 410) {
                chatId.value = null;
                for (const item of items.value) {
                    if (
                        item.kind === 'step' &&
                        (item.state === 'running' || item.state === 'waiting')
                    ) {
                        item.state = 'skipped';
                        item.summary = trans('This chat expired');
                    }
                }
            }
            items.value.push({
                kind: 'error',
                text:
                    reasonIn(json) ??
                    (response.status === 429
                        ? trans('That’s a lot of messages. Give it a minute.')
                        : statusMessage(response.status)),
            });
            return;
        }

        if (!(response.headers.get('Content-Type') ?? '').includes('ndjson')) {
            items.value.push({
                kind: 'error',
                text: response.redirected
                    ? trans(
                          'You’ve been signed out. Sign in again and ask once more.',
                      )
                    : trans('Couldn’t get an answer. Try again.'),
            });
            return;
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            buffer += decoder.decode(value, { stream: true });
            let end: number;
            while ((end = buffer.indexOf('\n')) !== -1) {
                const line = buffer.slice(0, end).trim();
                buffer = buffer.slice(end + 1);
                if (!line) continue;
                try {
                    const event = JSON.parse(line) as AgentEvent;
                    if (event.type === 'done') finished = true;
                    handle(event);
                } catch {}
            }
        }
        if (!finished && !stoppedByUser) {
            items.value.push({
                kind: 'error',
                text: trans(
                    'The answer stopped partway. Anything already approved may still be running: its page shows how it went.',
                ),
            });
        }
    } catch (cause) {
        if ((cause as Error).name !== 'AbortError') {
            items.value.push({
                kind: 'error',
                text: errorMessage(
                    cause,
                    trans('Couldn’t reach Ask AI. Try again.'),
                ),
            });
        }
    } finally {
        streaming.value = false;
        controller = null;
        for (const item of items.value) {
            if (item.kind === 'step' && item.state === 'running') {
                item.state = 'skipped';
                item.summary = stoppedByUser
                    ? trans(
                          'Still finishing on the server; its page shows how it ends',
                      )
                    : trans('Stopped');
            }
        }
    }
}

function workspaceSlug(): string {
    return usePage<{ workspace: { slug: string } }>().props.workspace.slug;
}

async function send(text: string, images: string[] = []): Promise<void> {
    const message = text.trim();
    if ((!message && images.length === 0) || streaming.value) return;
    for (const item of items.value) {
        if (item.kind === 'step' && item.state === 'waiting') {
            item.state = 'skipped';
            item.summary = trans('Skipped');
        }
    }
    const chart = asking.value;
    asking.value = null;
    items.value.push({
        kind: 'user',
        text: message,
        images,
        ...(chart ? { about: chart.title } : {}),
    });
    await post(onWorkspace(assistant(workspaceSlug())).url, {
        chat: chatId.value,
        message,
        images,
        path: window.location.pathname,
        search: window.location.search.slice(0, 6000),
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        chart,
        model: chosenModel(),
    });
}

async function decide(
    item: AssistantStep,
    approve: boolean,
    always = false,
): Promise<void> {
    if (streaming.value || item.state !== 'waiting' || !chatId.value) return;
    item.state = approve ? 'running' : 'declined';
    if (!approve) item.summary = trans('Declined');
    await post(onWorkspace(assistantRoutes.decide(workspaceSlug())).url, {
        chat: chatId.value,
        call: item.id,
        approve,
        always,
    });
}

function chosenModel(): string | null {
    const pick = model.value;
    if (!pick || !modelOptions.value) return null;
    const [provider, ...rest] = pick.split(':');
    const id = rest.join(':');
    const option = modelOptions.value.find((o) => o.provider === provider);

    return option?.models.some((m) => m.id === id) ? pick : null;
}

let modelsLoading: Promise<void> | null = null;

function loadModels(force = false): Promise<void> {
    if (modelsLoading && !force) return modelsLoading;
    modelsLoading = fetch(
        onWorkspace(assistantRoutes.models(workspaceSlug())).url,
        {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        },
    )
        .then((r) => (r.ok ? r.json() : { options: [] }))
        .then((json: { options?: ModelOption[] }) => {
            modelOptions.value = json.options ?? [];
        })
        .catch(() => {
            modelOptions.value = [];
            modelsLoading = null;
        });

    return modelsLoading;
}

/** Asks straight away, about a chart when there is one. */
async function askAbout(
    text: string,
    chart: AskedChart | null = null,
): Promise<void> {
    open.value = true;
    if (streaming.value) return;
    await nextTick();
    asking.value = chart;
    await send(text);
}

/** Opens the chat with a chart ready to ask about, for them to say what. */
function attach(chart: AskedChart): void {
    asking.value = chart;
    open.value = true;
}

function stop(): void {
    stoppedByUser = true;
    controller?.abort();
}

function clear(): void {
    stop();
    chatId.value = null;
    items.value = [];
    asking.value = null;
}

export function useAssistant() {
    followPage();

    return {
        open,
        expanded,
        follow,
        items,
        streaming,
        activity,
        allowance,
        send,
        askAbout,
        attach,
        asking,
        composer,
        model,
        modelOptions,
        activeModel,
        loadModels,
        decide,
        stop,
        clear,
        toggle: () => (open.value = !open.value),
    };
}
