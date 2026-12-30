import { trans } from 'laravel-vue-i18n';
import type { DeployRow } from '@/components/apps/appTypes';

export type Deployment = DeployRow & {
    machine: { id: number; name: string };
    /** The app's key, as its page's address has it. */
    service: string;
    /** The app's name in the panel: its label, or its key. */
    name: string;
    /** The picture someone gave it, or the image its logo is found by. */
    icon: string | null;
    logo: string | null;
    /** The key of its page, or null when it has none (it was removed, or never ran). */
    serviceKey: string | null;
    /** What its log says went wrong, when nothing explains the failure better. */
    keyLine: string | null;
    fromGit: boolean;
    /** The deploy its machine is running now. */
    live: boolean;
    removed: boolean;
    /** Someone marked it as done: it failed, but there's nothing left to fix. */
    dismissed: boolean;
    repo: string | null;
    branch: string | null;
    commitUrl: string | null;
};

/** A deploy in the list, with the earlier tries that day that failed before it did. */
export type DeploymentEntry = { row: Deployment; tries: Deployment[] };

export const appOf = (row: Deployment): string =>
    `${row.machine.id} ${row.service}`;

export const isGoing = (row: Deployment): boolean =>
    ['queued', 'running'].includes(row.state);

export const hasFailed = (row: Deployment): boolean =>
    ['failed', 'timed_out', 'refused', 'stale'].includes(row.state);

/** Each app's newest deploy. */
export function newestIds(rows: Deployment[]): Set<string> {
    const newest = new Map<string, string>();
    for (const row of rows) {
        if (!newest.has(appOf(row))) newest.set(appOf(row), row.id);
    }

    return new Set(newest.values());
}

/** The failed deploys that are still the last word on their app. One stopped by hand says nothing either way. */
export function failingIds(rows: Deployment[]): Set<string> {
    const last = new Map<string, Deployment>();
    for (const row of rows) {
        if (!last.has(appOf(row)) && row.state !== 'cancelled') {
            last.set(appOf(row), row);
        }
    }

    return new Set(
        [...last.values()]
            .filter((row) => hasFailed(row) && !row.removed && !row.dismissed)
            .map((row) => row.id),
    );
}

const dayOf = (row: Deployment): string =>
    row.createdAt ? new Date(row.createdAt).toDateString() : '';

/** Folds a run of an app's failed tries on one day under the last of them. */
export function foldTries(rows: Deployment[]): DeploymentEntry[] {
    const entries: DeploymentEntry[] = [];
    const last = new Map<string, DeploymentEntry>();
    for (const row of rows) {
        const newer = last.get(appOf(row));
        if (
            newer &&
            hasFailed(newer.row) &&
            hasFailed(row) &&
            dayOf(newer.row) === dayOf(row)
        ) {
            newer.tries.push(row);
            continue;
        }
        const entry = { row, tries: [] };
        entries.push(entry);
        last.set(appOf(row), entry);
    }

    return entries;
}

export function dayLabel(iso: string | null): string {
    if (!iso) return '';
    const day = new Date(iso);
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);
    if (day.toDateString() === today.toDateString()) return trans('Today');
    if (day.toDateString() === yesterday.toDateString()) {
        return trans('Yesterday');
    }

    return day.toLocaleDateString(undefined, {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: day.getFullYear() === today.getFullYear() ? undefined : 'numeric',
    });
}

export type DeploymentDay = {
    key: string;
    label: string;
    entries: DeploymentEntry[];
};

export function byDay(entries: DeploymentEntry[]): DeploymentDay[] {
    const days: DeploymentDay[] = [];
    for (const entry of entries) {
        const key = dayOf(entry.row);
        if (days.at(-1)?.key !== key) {
            days.push({
                key,
                label: dayLabel(entry.row.createdAt),
                entries: [],
            });
        }
        days.at(-1)?.entries.push(entry);
    }

    return days;
}

export function clock(iso: string | null): string {
    return iso
        ? new Date(iso).toLocaleTimeString(undefined, {
              hour: '2-digit',
              minute: '2-digit',
          })
        : '–';
}

/** Why it failed, in one line. */
export function reason(row: Deployment): string | null {
    if (row.state === 'stale') {
        return trans('The machine stopped answering before it finished.');
    }

    return hasFailed(row)
        ? (row.explanation?.cause ?? row.keyLine ?? row.message)
        : null;
}
