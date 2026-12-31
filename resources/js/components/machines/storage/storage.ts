import { trans } from 'laravel-vue-i18n';

export type PartKey =
    | 'apps'
    | 'images'
    | 'build_cache'
    | 'databases'
    | 'logs'
    | 'files'
    | 'backups'
    | 'other';

export type ClearKey =
    | 'build_cache'
    | 'images'
    | 'packages'
    | 'journal'
    | 'old_logs'
    | 'crash_dumps'
    | 'container_logs';

export type DiskApp = {
    key: string;
    name: string;
    kind: 'app' | 'project' | 'container' | 'database' | 'folder' | 'volumes';
    path: string | null;
    image: string | null;
    icon: string | null;
    service: string | null;
    running: boolean | null;
    count: number;
    bytes: number;
    data: number;
    images: number;
    written: number;
    logs: number;
};

export type Clearable = {
    key: ClearKey;
    bytes: number;
    count: number | null;
    safe: boolean;
    names: string[];
    ids?: string[];
};

/** When the disk is cleared by itself, and how the last time went. */
export type AutoClean = {
    when: 'off' | 'weekly' | 'full';
    ranAt: string | null;
    freed: number | null;
};

export type DiskNode = { path: string; bytes: number; file: boolean };

export type DockerListing = {
    images: {
        id: string;
        tags: string[];
        size: number;
        created: string | null;
        containers: string[];
    }[];
    volumes: {
        name: string;
        size: number | null;
        created: string | null;
        project: string | null;
        anonymous: boolean;
        containers: string[];
    }[];
    buildCache: { size: number; reclaimable: number };
};

export type DiskReport = {
    parts: { key: PartKey; bytes: number }[];
    apps: DiskApp[];
    clear: Clearable[];
    held: { process: string; bytes: number }[];
    tree: DiskNode[];
    docker: DockerListing | null;
    closed: string | null;
    keepsDocker: boolean;
};

export type DiskScan = {
    jobId: string;
    state: string;
    finished: boolean;
    error: { message?: string } | null;
    scannedAt: string | null;
    path: string | null;
    total: number | null;
    used: number | null;
    available: number | null;
    partial: boolean;
    report: DiskReport | null;
};

export type DiskGrowth = {
    bytes: number;
    days: number;
    fullInDays: number | null;
};

/**
 * A colour for each kind, in the order the bar draws them. Neighbours stay
 * apart for people who see colour differently, so don't reorder them.
 */
export const partColours: Record<PartKey, string> = {
    apps: 'bg-[#4c5ee6] dark:bg-[#7181ee]',
    images: 'bg-[#f47230] dark:bg-[#e76624]',
    build_cache: 'bg-[#00b894] dark:bg-[#00a888]',
    databases: 'bg-[#f2a600] dark:bg-[#d28e05]',
    logs: 'bg-[#ee7fac] dark:bg-[#e24d8b]',
    files: 'bg-[#008a17] dark:bg-[#0aac23]',
    backups: 'bg-[#6a4ce2] dark:bg-[#9887ef]',
    other: 'bg-[#9a9a9a] dark:bg-[#727272]',
};

export function partLabel(key: PartKey): string {
    return {
        apps: trans('App data'),
        images: trans('Docker images'),
        build_cache: trans('Build cache'),
        databases: trans('Databases'),
        logs: trans('Logs'),
        files: trans('Files and sites'),
        backups: trans('Backups'),
        other: trans('System and other'),
    }[key];
}

export function clearLabel(row: Clearable): string {
    return {
        build_cache: trans('Build cache'),
        images:
            row.count === 1
                ? trans('1 unused Docker image')
                : trans(':count unused Docker images', {
                      count: String(row.count),
                  }),
        packages: trans('Package downloads'),
        journal: trans('Old system logs'),
        old_logs: trans('Rotated log files'),
        crash_dumps: trans('Crash dumps'),
        container_logs: trans('Big container logs'),
    }[row.key];
}

/** What goes, and what it means for them. */
export function clearDetail(key: ClearKey): string {
    return {
        build_cache: trans(
            'Left over from building your apps. The next build takes longer, once.',
        ),
        images: trans(
            'No container uses them. If something needs one again, it’s downloaded or built again.',
        ),
        packages: trans('Installers for updates that are already installed.'),
        journal: trans('The newest 200 MB is kept.'),
        old_logs: trans(
            'Old copies in /var/log, a day old or more. Current logs stay.',
        ),
        crash_dumps: trans(
            'Written when a program crashed. Keep them if you’re looking into one.',
        ),
        container_logs: trans(
            'Empties the log of each container below. New lines keep coming.',
        ),
    }[key];
}
