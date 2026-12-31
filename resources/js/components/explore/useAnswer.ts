import type { Ref } from 'vue';
import { onScopeDispose, ref, shallowRef, watch } from 'vue';
import type { Asked } from '@/components/explore/asking';
import { ask } from '@/components/explore/asking';
import type { Said } from '@/components/explore/explore';
import { QueryError } from '@/components/explore/explore';
import { workspacePath } from '@/lib/workspaceRoute';

export type Answering = {
    said: Ref<Said | null>;
    error: Ref<QueryError | null>;
    /** There's nothing to show yet, or only the answer to another question. */
    loading: Ref<boolean>;
    again: () => void;
    /** The same, without showing it: what's there stays until the new one is. */
    refresh: () => void;
};

/** What was answered before, so going back to a page or a time shows it at once. */
const kept = new Map<string, { said: Said; at: number }>();
const MOST = 150;
/** An answer this new, in milliseconds, isn't asked for again. */
const FRESH = 10_000;

function keep(key: string, said: Said): void {
    kept.delete(key);
    kept.set(key, { said, at: Date.now() });
    for (const oldest of kept.keys()) {
        if (kept.size <= MOST) break;
        kept.delete(oldest);
    }
}

/**
 * The answer to a question that keeps changing. The last one stays on the
 * page until the next is here, so a chart doesn't blink. `before` is what the
 * panel had from last time, to show until the first answer comes.
 */
export function useAnswer(
    asked: () => Asked | null,
    wait = 0,
    before?: () => Said | null | undefined,
): Answering {
    const place = workspacePath('/');
    const said = shallowRef<Said | null>(null);
    const error = shallowRef<QueryError | null>(null);
    const loading = ref(false);
    let started = false;
    let current: AbortController | undefined;
    let timer: ReturnType<typeof setTimeout> | undefined;

    async function go(): Promise<void> {
        const question = asked();
        clearTimeout(timer);
        current?.abort();
        if (question === null) return;
        const mine = new AbortController();
        current = mine;
        try {
            const next = await ask(question, mine.signal);
            keep(place + JSON.stringify(question), next);
            if (current !== mine) return;
            said.value = next;
            error.value = null;
        } catch (e) {
            if (current !== mine || mine.signal.aborted) return;
            error.value =
                e instanceof QueryError
                    ? e
                    : new QueryError(e instanceof Error ? e.message : '');
        }
        loading.value = false;
    }

    watch(
        () => JSON.stringify(asked()),
        (now) => {
            clearTimeout(timer);
            current?.abort();
            current = undefined;
            loading.value = false;
            if (now === 'null') return;
            const had = kept.get(place + now);
            const shown = had?.said ?? (started ? null : before?.());
            if (shown) {
                said.value = shown;
                error.value = null;
            }
            if (had && Date.now() - had.at < FRESH) {
                started = true;

                return;
            }
            loading.value = !shown;
            // The first goes straight away, and changes once they've stopped.
            if (!started || shown) void go();
            else timer = setTimeout(go, wait);
            started = true;
        },
        { immediate: true },
    );
    onScopeDispose(() => {
        clearTimeout(timer);
        current?.abort();
    });

    return {
        said,
        error,
        loading,
        again: () => {
            loading.value = true;
            void go();
        },
        refresh: () => void go(),
    };
}
