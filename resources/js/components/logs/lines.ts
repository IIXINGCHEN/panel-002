import { trans } from 'laravel-vue-i18n';
import { DARK, LIGHT, slots } from '@/components/explore/explore';
import type { When } from '@/components/explore/explore';

export type Level = 'error' | 'warn' | 'info' | 'debug';

export type LogLine = {
    id: number;
    machineId: number;
    service: string;
    serviceKey: string;
    at: number;
    level: Level;
    stream: 'stdout' | 'stderr' | 'journal';
    message: string;
    /** The trace it was written in, when it says so and we have it. */
    trace: string | null;
};

export type Filters = {
    machine: number | null;
    service: string | null;
    level: 'error' | 'warn' | null;
    q: string | null;
    /** With no times to go between either, null is every line that's kept. */
    range: string | null;
    from: number | null;
    to: number | null;
};

export type Counted = { lines: number; warn: number; error: number };

export type Chart = {
    at: number[];
    step: number;
    to: number;
    levels: Record<Level, number[]>;
};

export type ServiceCount = Counted & {
    name: string;
    label: string;
    /** What the charts call it. */
    app: string;
};

export type Overview = Chart & {
    before: Counted | null;
    services: ServiceCount[];
    machines: (Counted & { id: number })[];
};

export type LogGroup = {
    key: string;
    level: Level;
    service: string;
    /** What every line in it says, with null where they differ. */
    parts: (string | null)[];
    /** What to search for to find them. */
    find: string | null;
    count: number;
    machines: number;
    first: number;
    last: number;
    points: number[];
    line: string;
};

export type Groups = { groups: LogGroup[]; read: number; more: boolean };

/** Everything that's kept, in an address and in the range picker. */
export const EVERYTHING = 'all';

export const whenOf = (filters: Filters): When =>
    filters.from !== null && filters.to !== null
        ? { from: filters.from, to: filters.to }
        : { range: filters.range ?? EVERYTHING };

/** The filters as they go in an address, always with the time in them. */
export function asQuery(filters: Filters): Record<string, string | number> {
    const query: Record<string, string | number> = {};
    for (const key of ['machine', 'service', 'level', 'q'] as const) {
        const value = filters[key];
        if (value !== null && value !== '') query[key] = value;
    }

    return { ...query, ...whenOf(filters) };
}

export const sum = (points: number[] | undefined): number =>
    (points ?? []).reduce((all, one) => all + one, 0);

export function counted(chart: Chart): Counted {
    const by = {
        error: sum(chart.levels.error),
        warn: sum(chart.levels.warn),
    };

    return {
        ...by,
        lines:
            by.error +
            by.warn +
            sum(chart.levels.info) +
            sum(chart.levels.debug),
    };
}

/** What a service is called here and in the charts, and the colour both draw it in. */
export type Named = { label: string; app: string; color: string };

/** How many apps can have a colour of their own. */
export const COLORS = LIGHT.length;

/** The colours the dashboards draw these apps in, the first of them getting one of their own. */
export function appColors(apps: string[], dark: boolean): Map<string, string> {
    const all = [...new Set(apps)];
    const found = slots(all.map((app) => `app:${app}`));

    return new Map(
        all.map((app, i) => {
            const slot = found[i];

            return [
                app,
                slot === null
                    ? 'var(--dash-fg-faint)'
                    : (dark ? DARK : LIGHT)[slot],
            ];
        }),
    );
}

export const levelName = (level: Level): string =>
    ({
        error: trans('Error'),
        warn: trans('Warning'),
        info: trans('Info'),
        debug: trans('Debug'),
    })[level];

const pad = (n: number, width = 2): string => String(n).padStart(width, '0');

export function clockOf(at: number): string {
    const d = new Date(at);

    return `${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

export const thousandths = (at: number): string =>
    `.${pad(new Date(at).getMilliseconds(), 3)}`;

const dayFormat = new Intl.DateTimeFormat(undefined, {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
});
const fullFormat = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'medium',
});

export const dayOf = (at: number): string => dayFormat.format(at);

export const fullTime = (at: number): string => fullFormat.format(at);

export type Structured = {
    message: string;
    logger: string | null;
    /** What it says besides the message, on one line. */
    fields: string;
    data: [name: string, value: string][];
};

const QUIET = new Set([
    'level',
    'lvl',
    'severity',
    'ts',
    'time',
    'timestamp',
    '@timestamp',
    'msg',
    'message',
    'logger',
    'name',
]);

const read = new Map<number, Structured | null>();

/** What's in a line of JSON, or null for one of plain text. */
export function structured(line: LogLine): Structured | null {
    const known = read.get(line.id);
    if (known !== undefined) return known;

    let result: Structured | null = null;
    const text = line.message.trim();
    if (text.startsWith('{') && text.endsWith('}')) {
        try {
            const data = JSON.parse(text) as Record<string, unknown>;
            const message = data.msg ?? data.message;
            const said = (value: unknown): string =>
                typeof value === 'string' ? value : JSON.stringify(value);
            if (typeof message === 'string') {
                const logger = data.logger ?? data.name;
                result = {
                    message,
                    logger: typeof logger === 'string' ? logger : null,
                    fields: Object.entries(data)
                        .filter(([key]) => !QUIET.has(key))
                        .map(([key, value]) => `${key}=${said(value)}`)
                        .join('  '),
                    data: Object.entries(data).map(([key, value]) => [
                        key,
                        said(value),
                    ]),
                };
            }
        } catch {
            // Only looks like JSON.
        }
    }
    if (read.size > 5000) read.clear();
    read.set(line.id, result);

    return result;
}

export type Token = {
    text: string;
    kind: 'plain' | 'name' | 'text' | 'number' | 'match';
};

const PIECES =
    /([A-Za-z_][\w.-]*)(?==)|("(?:[^"\\]|\\.)*")|((?<![\w.-])\d+(?:[.,:]\d+)*(?:ms|µs|s|%|[KMG]i?B)?(?![\w-]))/g;

function pieces(text: string): Token[] {
    const list: Token[] = [];
    let from = 0;
    for (const found of text.matchAll(PIECES)) {
        if (found.index > from) {
            list.push({ text: text.slice(from, found.index), kind: 'plain' });
        }
        list.push({
            text: found[0],
            kind: found[1] ? 'name' : found[2] ? 'text' : 'number',
        });
        from = found.index + found[0].length;
    }
    if (from < text.length) {
        list.push({ text: text.slice(from), kind: 'plain' });
    }

    return list;
}

/** A message in pieces to colour: what was searched for, then names, numbers and quoted text. */
export function tokens(text: string, search: string | null): Token[] {
    if (!search) return pieces(text);
    const list: Token[] = [];
    const lower = text.toLowerCase();
    const needle = search.toLowerCase();
    let from = 0;
    for (
        let at = lower.indexOf(needle);
        at !== -1;
        at = lower.indexOf(needle, from)
    ) {
        if (at > from) list.push(...pieces(text.slice(from, at)));
        list.push({ text: text.slice(at, at + needle.length), kind: 'match' });
        from = at + needle.length;
    }
    if (from < text.length) list.push(...pieces(text.slice(from)));

    return list;
}

export type Row =
    | { type: 'day'; key: string; label: string }
    | {
          type: 'line';
          key: number;
          line: LogLine;
          /** How many times in a row it was written. */
          repeats: number;
          lastAt: number;
          /** It goes on from the line above, like the lines of a stack trace. */
          goesOn: boolean;
      };

const GOES_ON = /^(?:\s+\S|at |#\d+ |Caused by: |\.\.\. \d+ more|[})\]])/;

/**
 * The lines as rows, with a heading for each day. The same line again and
 * again (a retry loop, a health check) is one row with a count, unless every
 * line has to be its own.
 */
export function rowsOf(lines: LogLine[], fold: boolean): Row[] {
    const rows: Row[] = [];
    let day = '';
    let above: Extract<Row, { type: 'line' }> | null = null;

    for (const line of lines) {
        const label = dayOf(line.at);
        if (label !== day) {
            rows.push({ type: 'day', key: `day-${line.id}`, label });
            day = label;
            above = null;
        }
        const same: boolean =
            above !== null &&
            above.line.machineId === line.machineId &&
            above.line.service === line.service;
        if (
            fold &&
            same &&
            above !== null &&
            above.line.level === line.level &&
            above.line.message === line.message
        ) {
            above.repeats++;
            above.lastAt = line.at;
            continue;
        }
        above = {
            type: 'line',
            key: line.id,
            line,
            repeats: 1,
            lastAt: line.at,
            goesOn:
                same &&
                above !== null &&
                line.at - above.lastAt < 1000 &&
                GOES_ON.test(line.message),
        };
        rows.push(above);
    }

    return rows;
}
