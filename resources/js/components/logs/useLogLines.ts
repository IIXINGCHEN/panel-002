import type { Ref } from 'vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    watch,
} from 'vue';
import type { LogLine } from '@/components/logs/lines';
import { workspacePath } from '@/lib/workspaceRoute';

/** How many lines stay on the page, and how often it asks for new ones. */
const KEEP = 2000;
const EVERY = 2000;

type List = {
    scroller: HTMLElement | null;
    /** Whether it's at the newest line, and should stay there. */
    stuck: boolean;
    toBottom: () => void;
} | null;

export async function getJson<T>(url: string): Promise<T | null> {
    try {
        const response = await fetch(url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        return response.ok ? ((await response.json()) as T) : null;
    } catch {
        return null;
    }
}

/**
 * The lines on the page: the ones it came with, new ones as they're written,
 * older ones as they're asked for, and the ones around one of them.
 */
export function useLogLines(
    given: () => {
        lines: LogLine[];
        hasOlder: boolean;
        searchedTo?: number | null;
    },
    query: () => Record<string, string | number>,
    live: Ref<boolean>,
    list: Readonly<Ref<List>>,
) {
    const lines = shallowRef<LogLine[]>([...given().lines]);
    const older = ref(given().hasOlder);
    /** Where a search stopped before the oldest line: it goes on from there. */
    const searchedTo = ref<number | null>(given().searchedTo ?? null);
    const unseen = ref(0);
    const jumped = ref(false);
    const loadingOlder = ref(false);
    const around = shallowRef<{ line: LogLine; lines: LogLine[] } | null>(null);
    const shown = computed(() => around.value?.lines ?? lines.value);

    const feed = (extra: Record<string, number>): string =>
        workspacePath(
            `/logs/feed?${new URLSearchParams(
                Object.entries({ ...query(), ...extra }).map(
                    ([key, value]): [string, string] => [key, String(value)],
                ),
            )}`,
        );

    watch(
        () => given().lines,
        async (fresh) => {
            lines.value = [...fresh];
            older.value = given().hasOlder;
            searchedTo.value = given().searchedTo ?? null;
            unseen.value = 0;
            jumped.value = false;
            around.value = null;
            await nextTick();
            list.value?.toBottom();
        },
    );

    let asking = false;

    async function follow(): Promise<void> {
        if (asking || !live.value || around.value !== null) return;
        if (document.visibilityState !== 'visible') return;
        asking = true;
        const before = JSON.stringify(query());
        const newest = lines.value.at(-1)?.id ?? 0;
        const said = await getJson<{ lines: LogLine[]; skipped: boolean }>(
            feed({ after: newest }),
        );
        asking = false;
        // The filters or the lines changed, or someone's reading around one, while it was asked for.
        if (
            !said ||
            said.lines.length === 0 ||
            around.value !== null ||
            newest !== (lines.value.at(-1)?.id ?? 0) ||
            before !== JSON.stringify(query())
        ) {
            return;
        }

        const stick = list.value?.stuck ?? true;
        if (said.skipped) {
            lines.value = said.lines;
            older.value = true;
            jumped.value = true;
        } else {
            const all = [
                ...lines.value,
                ...said.lines.filter((line) => line.id > newest),
            ];
            older.value ||= all.length > KEEP;
            lines.value = all.slice(-KEEP);
        }
        await nextTick();
        if (stick) list.value?.toBottom();
        else unseen.value += said.lines.length;
    }

    async function loadOlder(): Promise<void> {
        const first = searchedTo.value ?? lines.value[0]?.id;
        if (!first || loadingOlder.value) return;
        loadingOlder.value = true;
        const before = JSON.stringify(query());
        const said = await getJson<{
            lines: LogLine[];
            hasOlder: boolean;
            searchedTo?: number | null;
        }>(feed({ before: first }));
        loadingOlder.value = false;
        if (!said || before !== JSON.stringify(query())) return;

        const el = list.value?.scroller;
        const from = el ? el.scrollHeight - el.scrollTop : 0;
        lines.value = [...said.lines, ...lines.value];
        older.value = said.hasOlder;
        searchedTo.value = said.searchedTo ?? null;
        await nextTick();
        if (el) el.scrollTop = el.scrollHeight - from;
    }

    async function lookAround(line: LogLine): Promise<void> {
        const said = await getJson<{ lines: LogLine[] }>(
            workspacePath(`/logs/feed?around=${line.id}`),
        );
        if (said) around.value = { line, lines: said.lines };
    }

    async function back(): Promise<void> {
        around.value = null;
        await nextTick();
        list.value?.toBottom();
    }

    let timer: ReturnType<typeof setInterval> | undefined;
    onMounted(() => {
        list.value?.toBottom();
        timer = setInterval(() => void follow(), EVERY);
    });
    onBeforeUnmount(() => clearInterval(timer));
    watch(live, (on) => {
        if (on) void follow();
    });

    return {
        lines,
        shown,
        older,
        searchedTo,
        unseen,
        jumped,
        loadingOlder,
        around,
        loadOlder,
        lookAround,
        back,
        drop: (gone: Set<number>) =>
            (lines.value = lines.value.filter((line) => !gone.has(line.id))),
    };
}
