import { trans } from 'laravel-vue-i18n';
import type { Query, SourceInfo } from '@/components/explore/explore';
import { figureName, figureOf, filterText } from '@/components/explore/explore';

/** What the figures of each source count as failed, which isn't the same thing everywhere. */
const FAILED: Record<string, () => string> = {
    requests: () =>
        trans(
            'Requests that ended in a server error, a status from 500 up. Pages that weren’t found don’t count.',
        ),
    sites: () =>
        trans(
            'Requests that ended in a server error, a status from 500 up. Pages that weren’t found don’t count.',
        ),
    calls: () => trans('Queries and calls that came back with an error.'),
    traces: () => trans('Traces with a step in them that failed.'),
    logs: () => trans('Lines logged as an error.'),
    checks: () => trans('Checks that got no answer, or the wrong one.'),
    jobs: () => trans('Deploys, backups and other jobs that failed.'),
};

const DURATION: Record<string, () => string> = {
    avg: () =>
        trans(
            'The average. A few very slow ones pull it up, so look at p95 beside it.',
        ),
    p50: () =>
        trans('The one in the middle: half were quicker, half were slower.'),
    p75: () => trans('75 of every 100 were quicker than this.'),
    p90: () =>
        trans('90 of every 100 were quicker than this, and 10 were slower.'),
    p95: () =>
        trans(
            '95 of every 100 were quicker than this. It shows the slow ones, which an average hides.',
        ),
    p99: () =>
        trans(
            '99 of every 100 were quicker than this. It jumps about when there are only a few.',
        ),
    max: () => trans('The longest one of all. One odd one is enough.'),
    sum: () =>
        trans(
            'The time of all of them added up. A quick query run very often can cost more than a slow one.',
        ),
    spread: () =>
        trans(
            'How many took how long. Darker is more of them, higher is slower.',
        ),
};

const OTHERS: Record<string, () => string> = {
    'machines:cpu': () =>
        trans(
            'How busy all the processor cores were. Near 100%, work has to wait its turn.',
        ),
    'machines:memory': () =>
        trans(
            'How much of the memory is taken. Near 100%, Linux starts to stop apps to get some back.',
        ),
    'machines:disk': () =>
        trans(
            'How full the disk is. At 100% nothing can be written, and databases stop.',
        ),
    'machines:load': () =>
        trans(
            'How many things want the processor at once. More than the machine has cores means some are waiting.',
        ),
    'apps:cpu': () =>
        trans(
            '100% is one processor core kept busy, so an app that uses several goes over it.',
        ),
    'apps:memory': () =>
        trans(
            'What it keeps in memory. A line that only ever climbs is often a leak.',
        ),
    'sites:visitors': () =>
        trans(
            'Different visitors, counted again for each stretch of time they come back in.',
        ),
    'checks:uptime': () =>
        trans('Of every 100 checks, how many got the right answer.'),
};

/** What a figure means, for someone who hasn't read many charts like it. Null when its name says it all. */
export function meaning(source: string, key: string): string | null {
    const [, how = key, of = ''] = /^(\w+)\((\w*)\)$/.exec(key) ?? [];
    if (how === 'errors') return FAILED[source]?.() ?? null;
    if (how === 'error_rate') {
        return source === 'logs'
            ? trans('Of every 100 lines, how many are errors.')
            : trans('Of every 100, how many failed.');
    }
    if (of === 'duration') return DURATION[how]?.() ?? null;
    if (how === 'rate' && of === '') {
        return trans(
            'How many there were each minute, so an hour and a week can be held side by side.',
        );
    }

    return (
        OTHERS[`${source}:${of.replace(/_.*/, '')}`]?.() ??
        OTHERS[`${source}:${how}`]?.() ??
        null
    );
}

export type Meaning = { name: string; text: string };

/** What a chart shows, in plain words: its figures, how it's split, and what's left out. */
export function meanings(
    query: Query,
    source: SourceInfo | undefined,
): Meaning[] {
    const told = new Set<string>();
    const list: Meaning[] = [];
    for (const key of query.show) {
        const text = meaning(query.source, key);
        if (text === null || told.has(text)) continue;
        told.add(text);
        list.push({ name: figureName(figureOf(source, key)), text });
    }
    if (query.where.length) {
        list.push({
            name: trans('Only'),
            text: query.where.map((one) => filterText(source, one)).join(', '),
        });
    }

    return list;
}
