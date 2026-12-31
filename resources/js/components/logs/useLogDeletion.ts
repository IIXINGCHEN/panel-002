import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { getJson } from '@/components/logs/useLogLines';
import { describe, errorMessage } from '@/lib/errors';
import { headers } from '@/lib/install';
import { workspacePath } from '@/lib/workspaceRoute';

type Deleting = {
    count: number;
    upTo: number;
    since: number | null;
    /** The lines picked one by one, or none when it's what the filters match. */
    ids: number[];
};

/** Counts what would go first, so the question says how many lines it's about. */
export function useLogDeletion(
    query: () => Record<string, string | number>,
    done: (ids: number[]) => void,
) {
    const deleting = ref<Deleting | null>(null);
    const open = ref(false);
    const busy = ref(false);
    const error = ref<string | null>(null);
    const note = ref<string | null>(null);

    async function ask(ids: number[]): Promise<void> {
        error.value = null;
        note.value = null;
        const params = new URLSearchParams(
            Object.entries(query()).map(([key, value]): [string, string] => [
                key,
                String(value),
            ]),
        );
        for (const id of ids) params.append('ids[]', String(id));
        const said = await getJson<Omit<Deleting, 'ids'>>(
            workspacePath(`/logs/deletion?${params}`),
        );
        if (!said) {
            note.value = trans('Couldn’t count the lines. Try again.');

            return;
        }
        deleting.value = { ...said, ids };
        open.value = true;
    }

    async function confirm(): Promise<void> {
        const pending = deleting.value;
        if (!pending || busy.value) return;
        busy.value = true;
        error.value = null;
        try {
            const response = await fetch(workspacePath('/logs'), {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: headers(),
                body: JSON.stringify({
                    ...query(),
                    up_to: pending.upTo,
                    since: pending.since,
                    ids: pending.ids,
                }),
            });
            const data = (await response.json().catch(() => null)) as {
                deleted?: number;
                queued?: boolean;
                message?: string;
            } | null;
            if (!response.ok) {
                error.value = describe(response.status, data);

                return;
            }
            open.value = false;
            if (data?.queued) {
                note.value = trans(
                    'Deleting :count lines in the background. They’ll be gone in a few minutes.',
                    { count: (data.deleted ?? 0).toLocaleString() },
                );
            }
            done(pending.ids);
        } catch (cause) {
            error.value = errorMessage(cause);
        } finally {
            busy.value = false;
        }
    }

    return { deleting, open, busy, error, note, ask, confirm };
}
