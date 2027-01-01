import { changelogDate } from '@/lib/changelog';

/** What a release changed, as its notes on GitHub say. Plain text only. */
export type ReleaseNote = {
    version: string;
    url: string | null;
    publishedAt: string | null;
    intro: string | null;
    changes: string[];
    security: boolean;
    part?: 'panel' | 'daemon';
};

export const releaseDate = changelogDate;

export const countChanges = (notes: ReleaseNote[]): number =>
    notes.reduce((total, note) => total + note.changes.length, 0);

/** Compares panel versions, 2026.12.30 or 2026.12.30.1. */
export function compareVersions(a: string, b: string): number {
    const [left, right] = [a, b].map((v) => v.split('.').map(Number));
    for (let i = 0; i < Math.max(left.length, right.length); i++) {
        const order = (left[i] ?? 0) - (right[i] ?? 0);
        if (order !== 0) return order;
    }

    return 0;
}
