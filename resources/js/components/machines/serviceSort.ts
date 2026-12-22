/**
 * Sorting the Services tables (the workspace Services page and a machine's
 * Services tab). Kept out of the Vue files and free of i18n so the order can
 * be tested on its own with plain node.
 */
export type ServiceSortKey =
    | 'name'
    | 'status'
    | 'cpu'
    | 'memory'
    | 'uptime'
    | 'ports';

export type SortDir = 'asc' | 'desc';

export type SortState = { key: ServiceSortKey; dir: SortDir };

/**
 * What a header click does: a new column sorts in its natural direction
 * (biggest first for the numbers, A to Z and problems first for the rest),
 * and clicking the column that's already sorted flips the direction.
 */
export function nextSort(current: SortState, key: ServiceSortKey): SortState {
    if (current.key === key) {
        return { key, dir: current.dir === 'asc' ? 'desc' : 'asc' };
    }

    return { key, dir: naturalDir(key) };
}

/** The direction a column starts in: numbers biggest first, names A to Z, status worst first. */
export function naturalDir(key: ServiceSortKey): SortDir {
    return key === 'cpu' || key === 'memory' || key === 'uptime'
        ? 'desc'
        : 'asc';
}

/**
 * Orders rows by a column. `value` gives a row's value for the column, or
 * null when it has none (shown as – and sorted last, whichever way the column
 * is sorted). Ties fall back to the name so the order never depends on the
 * order the server happened to send them in.
 */
export function sortRows<T>(
    rows: T[],
    value: (row: T) => number | string | null,
    name: (row: T) => string,
    sort: SortState,
): T[] {
    return [...rows].sort((a, b) => {
        const order = compareValues(value(a), value(b), sort.dir);
        if (order !== 0) return order;

        return name(a).localeCompare(name(b), undefined, {
            numeric: true,
            sensitivity: 'base',
        });
    });
}

function compareValues(
    a: number | string | null,
    b: number | string | null,
    dir: SortDir,
): number {
    if (a === null && b === null) return 0;
    if (a === null) return 1;
    if (b === null) return -1;

    const order =
        typeof a === 'number' && typeof b === 'number'
            ? a - b
            : String(a).localeCompare(String(b), undefined, {
                  numeric: true,
                  sensitivity: 'base',
              });

    return dir === 'asc' ? order : -order;
}

/**
 * The status order: problems first, then running, then stopped. Mirrors
 * statusGroup() in serviceFormat.ts, which can't be imported here (it pulls
 * in i18n and this file has to load under plain node).
 */
export function statusRank(status: string): number {
    if (status === 'failed' || status === 'restarting') return 0;
    if (status === 'running') return 1;

    return 2;
}

/** The lowest port in a list, or null when there is none. */
export function lowestPort(ports: number[]): number | null {
    return ports.length ? Math.min(...ports) : null;
}

/** What a row needs to be sorted, without the Vue/i18n helpers. */
export type SortableService = {
    /** The name the row shows (its label, app, found name or name). */
    name: string;
    status: string;
    ports: number[];
};

export type SortableStat = {
    cpu: number | null;
    memUsed: number | null;
    startedAt: number | null;
} | null;

/**
 * One service's value for a column, as its row shows it. Offline machines
 * show no live stats, so those values are null and sort last.
 */
export function serviceValue(
    service: SortableService,
    stat: SortableStat,
    key: ServiceSortKey,
    offline: boolean,
    now: number,
): number | string | null {
    switch (key) {
        case 'name':
            return service.name.toLocaleLowerCase();
        case 'status':
            return offline ? null : statusRank(service.status);
        case 'cpu':
            return offline ? null : (stat?.cpu ?? null);
        case 'memory':
            return offline ? null : (stat?.memUsed ?? null);
        case 'uptime':
            return offline || !stat?.startedAt
                ? null
                : Math.max(0, now - stat.startedAt);
        case 'ports':
            return lowestPort(service.ports);
    }
}

/**
 * A group's or stack's value for a column: its members' aggregate, as its
 * row shows it. Missing values are null, like an empty cell.
 */
export function groupValue(
    services: SortableService[],
    stats: SortableStat[],
    key: ServiceSortKey,
    offline: boolean,
    now: number,
): number | string | null {
    switch (key) {
        case 'name':
            return null;
        case 'status':
            return offline || services.length === 0
                ? null
                : Math.min(...services.map((s) => statusRank(s.status)));
        case 'cpu': {
            if (offline) return null;
            const values = stats
                .map((stat) => stat?.cpu)
                .filter((v): v is number => typeof v === 'number');

            // Summed raw, not rounded: rounding here would put a 10.4% group
            // below a 10.2% service when sorting descending.
            return values.length ? values.reduce((sum, v) => sum + v, 0) : null;
        }
        case 'memory': {
            if (offline) return null;
            const values = stats
                .map((stat) => stat?.memUsed)
                .filter((v): v is number => typeof v === 'number');

            return values.length ? values.reduce((sum, v) => sum + v, 0) : null;
        }
        case 'uptime': {
            // What the group row shows: uptime from its newest start.
            const starts = stats
                .map((stat) => stat?.startedAt)
                .filter((v): v is number => typeof v === 'number');

            return offline || starts.length === 0
                ? null
                : Math.max(0, now - Math.max(...starts));
        }
        case 'ports':
            return lowestPort(services.flatMap((s) => s.ports));
    }
}
