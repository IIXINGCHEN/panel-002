import { getActiveLanguage, trans } from 'laravel-vue-i18n';
import type { InjectionKey, Ref } from 'vue';
import { responseError } from '@/lib/errors';
import { headers } from '@/lib/install';
import { workspacePath } from '@/lib/workspaceRoute';

export type Unit =
    | 'count'
    | 'per_minute'
    | 'percent'
    | 'ms'
    | 'bytes'
    | 'bytes_per_second'
    | 'number';

export type Figure = {
    key: string;
    label: string;
    /** What it's a figure of, when a source has several of the same thing. */
    of: string | null;
    unit: Unit;
    /** The groups' figures add up to the whole, so they can be stacked. */
    adds: boolean;
    /** A spread over steps of time: only a heat map can show it. */
    spread: boolean;
};

export type FieldInfo = {
    key: string;
    label: string;
    kind: 'text' | 'number' | 'flag';
    filterOnly: boolean;
};

export type SourceInfo = {
    key: string;
    label: string;
    about: string;
    days: number;
    figures: Figure[];
    fields: FieldInfo[];
};

export type Op =
    | '=='
    | '!='
    | 'contains'
    | '!contains'
    | '>'
    | '>='
    | '<'
    | '<=';

export type Value = string | number | boolean | (string | number)[];

export type Condition = { field: string; op: Op; value: Value };

export type Query = {
    source: string;
    show: string[];
    where: Condition[];
    by: string[];
    order: 'desc' | 'asc';
    limit: number;
};

export type Group = {
    names: (string | null)[];
    values: (number | null)[];
    points: (number | null)[][];
};

export type Answer = {
    figures: Figure[];
    by: string[];
    from: number;
    to: number;
    step: number;
    at: number[];
    totals: (number | null)[];
    before: (number | null)[] | null;
    /** The whole over time, for each figure. */
    points: (number | null)[][] | null;
    groups: Group[];
    more: number;
    took: number;
};

export type Said = {
    answer: Answer;
    query: Query;
    text: string;
    /** The question with the dashboard's filters in it. */
    full: string;
    range: string | null;
    /** Fields a dashboard filters by that this chart hasn't got. */
    left: string[];
};

export type ChartKind =
    | 'line'
    | 'area'
    | 'bars'
    | 'list'
    | 'number'
    | 'table'
    | 'heat';

export type Tile = {
    id: string;
    kind: 'chart' | 'note';
    title: string;
    w: number;
    h: number;
    chart?: ChartKind;
    query?: Query;
    range?: string | null;
    text?: string;
    /** What it shows and what to watch for, in the words of whoever made it. */
    about?: string;
};

/** A length of time up to now, or one between two times. */
export type When = { range: string } | { from: number; to: number };

export type Series = {
    key: string;
    label: string;
    color: string;
    points: (number | null)[];
    /** What's left after the groups drawn. */
    rest?: boolean;
};

export type Limit = { value: number; side: 'above' | 'below' };

/** The time under the pointer, shared by every chart on a dashboard. */
export const hoverKey: InjectionKey<Ref<number | null>> =
    Symbol('chart hover time');

export class QueryError extends Error {
    constructor(
        message: string,
        /** How far into the text it went wrong. */
        public at: number | null = null,
    ) {
        super(message);
    }
}

/** The filters someone has given a value. */
export const given = (list: Condition[]): Condition[] =>
    list.filter((one) => !Array.isArray(one.value) || one.value.length > 0);

export const ready = (query: Query): Query => ({
    ...query,
    where: given(query.where),
});

export async function send<T>(
    method: 'POST' | 'PUT',
    url: string,
    body: unknown,
    signal?: AbortSignal,
): Promise<T> {
    const response = await fetch(url, {
        method,
        headers: headers(),
        body: JSON.stringify(body),
        credentials: 'same-origin',
        signal,
    });
    if (response.ok) return (await response.json()) as T;
    if (response.status === 422 || response.status === 409) {
        const said = (await response.json()) as {
            message?: string;
            at?: number | null;
            errors?: Record<string, string[]>;
        };
        throw new QueryError(
            Object.values(said.errors ?? {})[0]?.[0] ?? said.message ?? '',
            said.at ?? null,
        );
    }
    throw new Error(await responseError(response));
}

export async function valuesOf(
    source: string,
    field: string,
    search: string,
    signal?: AbortSignal,
): Promise<string[]> {
    const said = await send<{ values: string[] }>(
        'POST',
        workspacePath('/monitors/explore/values'),
        { source, field, search },
        signal,
    );

    return said.values;
}

export const save = <T>(
    method: 'POST' | 'PUT',
    url: string,
    body: unknown,
): Promise<T> => send<T>(method, url, body);

export const ranges = (): { value: string; label: string }[] => [
    { value: '15m', label: trans('15 min') },
    { value: '1h', label: trans('Hour') },
    { value: '6h', label: trans('6 hours') },
    { value: '24h', label: trans('24 hours') },
    { value: '7d', label: trans('7 days') },
    { value: '30d', label: trans('30 days') },
];

/** "last 24 hours" */
export function lastOf(range: string): string {
    return range === '1h'
        ? trans('last hour')
        : trans('last :time', {
              time: ranges().find((one) => one.value === range)?.label ?? range,
          });
}

/** A name in the middle of a sentence. German keeps the capitals of its nouns, and CPU stays CPU. */
export const midway = (name: string): string =>
    getActiveLanguage() !== 'de' && /^\p{Lu}\p{Ll}/u.test(name)
        ? name[0].toLowerCase() + name.slice(1)
        : name;

export function chartName(kind: ChartKind): string {
    return {
        line: trans('Line'),
        area: trans('Areas'),
        bars: trans('Bars'),
        list: trans('Top list'),
        number: trans('Number'),
        table: trans('Table'),
        heat: trans('Heat map'),
    }[kind];
}

export function opName(op: Op): string {
    return {
        '==': trans('is'),
        '!=': trans('is not'),
        contains: trans('contains'),
        '!contains': trans('doesn’t contain'),
        '>': '>',
        '>=': '≥',
        '<': '<',
        '<=': '≤',
    }[op];
}

export const opsOf = (field: FieldInfo | undefined): Op[] =>
    field?.kind === 'number'
        ? ['==', '!=', '>', '>=', '<', '<=']
        : field?.kind === 'flag'
          ? ['==']
          : ['==', '!=', 'contains', '!contains'];

export function figureName(
    figure: Pick<Figure, 'label' | 'of' | 'key'>,
): string {
    return figure.of === null
        ? trans(figure.label)
        : `${trans(figure.of)}, ${trans(figure.label)}`;
}

/** What a chart is called until someone gives it a name. */
export function titleOf(
    answer: Pick<Answer, 'figures' | 'by'>,
    source: SourceInfo | undefined,
): string {
    const [first, ...rest] = answer.figures;
    if (!first) return trans('Chart');
    // Three figures of the same thing are one word in a title.
    const names = [
        ...new Set(answer.figures.map((one) => trans(one.of ?? one.label))),
    ];
    const figures =
        rest.length === 0
            ? figureName(first)
            : [names[0], ...names.slice(1).map(midway)].join(', ');

    return answer.by.length === 0
        ? figures
        : trans(':figures by :fields', {
              figures,
              fields: answer.by
                  .map((key) => midway(fieldName(source, key)))
                  .join(', '),
          });
}

/** The source's own figure, or one it only knows when asked. */
export function figureOf(source: SourceInfo | undefined, key: string): Figure {
    return (
        source?.figures.find((one) => one.key === key) ?? {
            key,
            label: key,
            of: null,
            unit: 'number',
            adds: false,
            spread: false,
        }
    );
}

export function fieldName(source: SourceInfo | undefined, key: string): string {
    const label = source?.fields.find((one) => one.key === key)?.label;

    return label === undefined
        ? key.replace(/^label\./, '').replaceAll('_', ' ')
        : key.startsWith('label.')
          ? label
          : trans(label);
}

export function groupName(names: (string | null)[]): string {
    return names.map((name) => name ?? trans('(none)')).join(', ');
}

const trimmed = (value: number, places: number): string =>
    value.toLocaleString(undefined, { maximumFractionDigits: places });

const places = (value: number): number =>
    Math.abs(value) >= 100 ? 0 : Math.abs(value) >= 10 ? 1 : 2;

function big(value: number): string {
    const size = Math.abs(value);
    for (const [limit, name] of [
        [1e12, 'T'],
        [1e9, 'B'],
        [1e6, 'M'],
        [1e4, 'K'],
    ] as const) {
        if (size >= limit) {
            const by = name === 'K' ? 1e3 : limit;

            return trimmed(value / by, places(value / by) === 0 ? 0 : 1) + name;
        }
    }

    return trimmed(value, places(value));
}

function sized(value: number): string {
    const names = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    let i = 0;
    while (Math.abs(value) >= 1024 && i < names.length - 1) {
        value /= 1024;
        i++;
    }

    return `${trimmed(value, places(value))} ${names[i]}`;
}

function lasting(ms: number): string {
    const size = Math.abs(ms);
    if (size >= 3_600_000) {
        return trans(':count h', { count: trimmed(ms / 3_600_000, 1) });
    }
    if (size >= 60_000) {
        return trans(':count min', { count: trimmed(ms / 60_000, 1) });
    }
    if (size >= 1000) {
        return trans(':count s', {
            count: trimmed(ms / 1000, places(ms / 1000)),
        });
    }

    return trans(':count ms', { count: trimmed(ms, places(ms)) });
}

/** A figure as people read it. Units::show has the same for alerts. */
export function show(value: number | null | undefined, unit: Unit): string {
    if (value === null || value === undefined) return '–';

    return {
        count: () => big(value),
        number: () => big(value),
        per_minute: () => trans(':count/min', { count: big(value) }),
        percent: () => `${trimmed(value, places(value))}%`,
        ms: () => lasting(value),
        bytes: () => sized(value),
        bytes_per_second: () => trans(':size/s', { size: sized(value) }),
    }[unit]();
}

/** What people type a limit in, next to the box. */
export function unitName(unit: Unit): string {
    return {
        count: '',
        number: '',
        per_minute: trans('a minute'),
        percent: '%',
        ms: 'ms',
        bytes: trans('bytes'),
        bytes_per_second: trans('bytes a second'),
    }[unit];
}

/** "every 5 minutes" */
export function everyName(seconds: number): string {
    return seconds === 60
        ? trans('every minute')
        : seconds === 3600
          ? trans('every hour')
          : trans('every :time', { time: stepName(seconds) });
}

export function stepName(seconds: number): string {
    if (seconds >= 86400) {
        const count = seconds / 86400;

        return count === 1
            ? trans('1 day')
            : trans(':count days', { count: String(count) });
    }
    if (seconds >= 3600) {
        const count = seconds / 3600;

        return count === 1
            ? trans('1 hour')
            : trans(':count hours', { count: String(count) });
    }
    const count = Math.round(seconds / 60);

    return count === 1
        ? trans('1 minute')
        : trans(':count minutes', { count: String(count) });
}

/** Round steps for an axis: in halves and tens, or in 1024s for sizes and minutes for time. */
export function ticks(top: number, unit: Unit, most: number): number[] {
    if (top <= 0) return [0];
    const base =
        unit === 'bytes' || unit === 'bytes_per_second'
            ? 1024 ** Math.floor(Math.log(Math.max(1, top)) / Math.log(1024))
            : unit === 'ms' && top >= 120_000
              ? top >= 7_200_000
                  ? 3_600_000
                  : 60_000
              : 1;
    const rough = top / base / Math.max(1, most);
    const size = 10 ** Math.floor(Math.log10(rough));
    let step =
        ([1, 2, 2.5, 5, 10].find((one) => one * size >= rough) ?? 10) * size;
    // Half a request isn't a thing.
    if (unit === 'count' && step < 1) step = 1;
    step *= base;
    const list: number[] = [];
    for (let i = 0; i * step < top * 1.0001; i++) list.push(i * step);
    // Always one line above the highest value.
    if ((list.at(-1) ?? 0) < top) list.push(list.length * step);

    return list;
}

export const LIGHT = [
    '#4c5ee6',
    '#e8702a',
    '#00a98c',
    '#d99a00',
    '#d9559a',
    '#4b8f29',
    '#8a5cf0',
    '#e0484a',
] as const;

export const DARK = [
    '#6f80f7',
    '#e76624',
    '#00a888',
    '#d28e05',
    '#e24d8b',
    '#4aa53a',
    '#a182f6',
    '#eb6263',
] as const;

const REST = { light: '#a6a8b8', dark: '#5b5e74' };

/** Some things have a colour everyone expects: an error is red wherever it is. */
const MEANT: Record<string, number> = {
    'level:error': 7,
    'level:fatal': 7,
    'level:critical': 7,
    'level:warn': 3,
    'level:warning': 3,
    'level:info': 0,
    'state:failed': 7,
    'state:succeeded': 2,
    'passed:true': 2,
    'passed:false': 7,
    'failed:true': 7,
    'failed:false': 0,
    'figure:errors()': 7,
    'figure:error_rate()': 7,
    'figure:not_found()': 3,
    'figure:ok()': 2,
    'figure:redirects()': 0,
    'figure:p50(duration)': 0,
    'figure:p95(duration)': 2,
    'figure:p99(duration)': 1,
};

/** Counted up as it comes in: the last step is short until it's over, which looks like a drop. */
export const stillFilling = (
    unit: Unit,
    to: number,
    last: number | undefined,
    step: number,
    adds = false,
): boolean =>
    last !== undefined &&
    to < last + step - 1 &&
    (unit === 'count' ||
        unit === 'bytes' ||
        unit === 'bytes_per_second' ||
        unit === 'per_minute' ||
        // Time added up, rather than how long one took.
        (unit === 'ms' && adds));

export function meant(key: string): number | undefined {
    const status = /^status:([1-5])\d\d$/.exec(key)?.[1];

    return (
        MEANT[key] ??
        (status === undefined
            ? undefined
            : { '1': 6, '2': 2, '3': 0, '4': 3, '5': 7 }[status])
    );
}

// What each app, machine and so on was drawn in, so it's the same in every chart on the page.
const painted = new Map<string, number>();

/** A colour slot for each, never the same one twice in a chart. */
export function slots(keys: string[]): (number | null)[] {
    const taken = new Set<number>();
    const wanted = keys.map((key) => meant(key) ?? painted.get(key));
    const found = wanted.map((slot) => {
        if (slot === undefined || taken.has(slot)) return undefined;
        taken.add(slot);

        return slot;
    });

    return found.map((slot, i) => {
        if (slot !== undefined) return slot;
        const free = LIGHT.findIndex((_, n) => !taken.has(n));
        if (free === -1) return null;
        taken.add(free);
        if (!painted.has(keys[i])) painted.set(keys[i], free);

        return free;
    });
}

/**
 * What a chart draws: a series for each group, or for each figure when it
 * isn't split. Groups past the eighth are one series of everything else when
 * they add up, and are only in the table when they don't.
 */
export function seriesOf(answer: Answer, dark: boolean): Series[] {
    const colours = dark ? DARK : LIGHT;
    if (answer.by.length === 0) {
        const keys = answer.figures.map((one) => `figure:${one.key}`);
        const found = slots(keys);

        return answer.figures.map((figure, i) => ({
            key: keys[i],
            label: figureName(figure),
            color: colours[found[i] ?? 0],
            points: answer.points?.[i] ?? [],
        }));
    }
    const field = answer.by.join('+');
    const drawn = answer.groups
        .filter((group) => group.points.length > 0)
        .slice(0, colours.length);
    const keys = drawn.map((group) => `${field}:${group.names.join('\u001f')}`);
    const found = slots(keys);
    const series: Series[] = drawn.map((group, i) => ({
        key: keys[i],
        label: groupName(group.names),
        color: colours[found[i] ?? 0],
        points: group.points[0] ?? [],
    }));
    const whole = answer.points?.[0];
    if (
        answer.figures[0].adds &&
        whole &&
        (answer.more > 0 || answer.groups.length > drawn.length)
    ) {
        series.push({
            key: 'rest',
            label: trans('Everything else'),
            color: dark ? REST.dark : REST.light,
            points: whole.map((value, i) => {
                const sum = drawn.reduce(
                    (all, group) => all + (group.points[0]?.[i] ?? 0),
                    0,
                );

                return value === null ? null : Math.max(0, value - sum);
            }),
            rest: true,
        });
    }

    return series;
}

/** How many groups have no line of their own, when they can't be added up into one. */
export function leftOut(answer: Answer, series: Series[]): number {
    return answer.by.length === 0 || series.some((one) => one.rest)
        ? 0
        : answer.groups.length + answer.more - series.length;
}

/** The ways a query can be drawn, the usual one first. */
export function kindsFor(
    query: Query,
    source: SourceInfo | undefined,
): ChartKind[] {
    const figures = query.show.map((key) => figureOf(source, key));
    if (figures.some((one) => one.spread)) return ['heat'];
    const stacks = figures.every((one) => one.adds);

    return query.by.length
        ? stacks
            ? ['line', 'area', 'bars', 'list', 'table']
            : ['line', 'list', 'table']
        : ['line', 'area', ...(stacks ? (['bars'] as const) : []), 'number'];
}

export function filterText(source: SourceInfo | undefined, one: Condition) {
    const value = Array.isArray(one.value)
        ? one.value.join(', ')
        : String(one.value);

    return `${fieldName(source, one.field)} ${opName(one.op)} ${value === '' ? trans('(none)') : value}`;
}

const pad = (n: number): string => String(n).padStart(2, '0');

export function clock(at: number): string {
    const date = new Date(at * 1000);

    return `${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export function day(at: number): string {
    return new Date(at * 1000).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
    });
}

/** When a point is from, as said in a tooltip: "30 Dec, 14:15 to 14:30". */
export function stretch(at: number, step: number): string {
    return step >= 86400
        ? step === 86400
            ? day(at)
            : trans(':from to :to', { from: day(at), to: day(at + step - 1) })
        : `${day(at)}, ${trans(':from to :to', { from: clock(at), to: clock(at + step) })}`;
}

/** Where the time axis gets a label: on the hour, the quarter, midnight. */
export function timeTicks(
    from: number,
    to: number,
    width: number,
): { at: number; label: string }[] {
    const room = Math.max(1, Math.floor(width / 84));
    const step =
        [
            60, 120, 300, 600, 900, 1800, 3600, 7200, 10800, 21600, 43200,
            86400, 172800, 604800, 1209600,
        ].find((one) => (to - from) / one <= room) ?? 2419200;
    const away = new Date(from * 1000).getTimezoneOffset() * 60;
    const first = Math.ceil((from - away) / step) * step + away;
    const list: { at: number; label: string }[] = [];
    for (let at = first; at < to; at += step) {
        const date = new Date(at * 1000);
        const midnight = date.getHours() === 0 && date.getMinutes() === 0;
        list.push({
            at,
            label: step >= 86400 || midnight ? day(at) : clock(at),
        });
    }

    return list;
}

/** What an alert on a chart watches: one figure, and of the times it shows, the one most people set a limit on. */
export const watchable = (query: Query): Query => ({
    ...query,
    show: [
        query.show.includes('p95(duration)') ? 'p95(duration)' : query.show[0],
    ],
});

/** A query of names and plain values, as it would be typed. */
export function written(query: Query): string {
    return [
        query.source,
        ...(query.where.length
            ? [
                  `where ${query.where
                      .map(
                          (one) =>
                              `${one.field} ${one.op} ${JSON.stringify(one.value)}`,
                      )
                      .join(' and ')}`,
              ]
            : []),
        `show ${query.show.join(', ')}${query.by.length ? ` by ${query.by.join(', ')}` : ''}`,
    ].join(' | ');
}

/** The question in the address, so a link to it is the chart itself. */
export function exploreHref(
    text: string,
    when: When,
    chart?: ChartKind,
): string {
    const params = new URLSearchParams({ q: text });
    if ('range' in when) params.set('range', when.range);
    else {
        params.set('from', String(when.from));
        params.set('to', String(when.to));
    }
    if (chart) params.set('chart', chart);

    return workspacePath(`/monitors/explore?${params}`);
}

const cell = (value: string | number | null): string => {
    const text = value === null ? '' : String(value);
    // A spreadsheet runs a cell that starts like a formula.
    const safe =
        typeof value === 'string' && /^[=+\-@\t\r]/.test(text)
            ? `'${text}`
            : text;

    return /[",\n]/.test(safe) ? `"${safe.replace(/"/g, '""')}"` : safe;
};

/** What the chart was drawn from, as a file for a spreadsheet. */
export function download(answer: Answer, name: string): void {
    const rows: (string | number | null)[][] = [];
    const figures = answer.figures.map((one) => one.key);
    if (answer.by.length) {
        rows.push([...answer.by, ...figures]);
        for (const group of answer.groups) {
            rows.push([...group.names, ...group.values]);
        }
    } else {
        rows.push(['time', ...figures]);
        answer.at.forEach((at, i) => {
            rows.push([
                new Date(at * 1000).toISOString(),
                ...figures.map((_, n) => answer.points?.[n]?.[i] ?? null),
            ]);
        });
    }
    const file = new Blob(
        [rows.map((row) => row.map(cell).join(',')).join('\n')],
        {
            type: 'text/csv',
        },
    );
    const link = document.createElement('a');
    link.href = URL.createObjectURL(file);
    link.download = `${
        name
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-|-$/g, '') || 'chart'
    }.csv`;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
}
