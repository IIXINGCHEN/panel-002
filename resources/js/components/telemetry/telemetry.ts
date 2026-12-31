import { trans } from 'laravel-vue-i18n';

export type SignalName = 'traces' | 'metrics' | 'logs';

export type TelemetryRule = {
    field: 'machine' | 'tag' | 'provider' | 'region' | 'tier';
    value: string;
    label: string;
};

export type TelemetryDestination = {
    id: number;
    name: string;
    endpoint: string;
    /** Their names only: the values never leave the server. */
    headers: string[];
    traces: boolean;
    metrics: boolean;
    logs: boolean;
    panel: boolean;
    paused: boolean;
    rules: TelemetryRule[];
    machineCount: number;
    signals: Partial<
        Record<
            SignalName,
            { at: string | null; count: number | null; error: string | null }
        >
    >;
};

export type TelemetryCollector = {
    state: 'installing' | 'failed' | 'silent' | 'offline' | 'on';
    tracer: boolean;
    error: string | null;
    seenAt: string | null;
    traceAt: string | null;
    jobId: string | null;
    failing: string[];
};

export type TelemetryMachine = {
    id: number;
    name: string;
    provider: string | null;
    online: boolean;
    docker: boolean;
    canTrace: boolean;
    collector: TelemetryCollector | null;
};

export type TraceFigures = {
    requests: number;
    errors: number;
    p50: number | null;
    p95: number | null;
};

export type TraceRow = {
    id: string;
    service: string;
    name: string;
    at: number;
    ms: number;
    error: boolean;
    /** What it failed with, in a line. */
    failure: string | null;
    spans: number;
    machine: { id: number; name: string; provider: string | null };
};

export type AppNode = {
    id: string;
    name: string;
    kind: string;
    calls: number;
    errors: number;
    p95: number | null;
};

export type AppLink = {
    from: string;
    to: string;
    calls: number;
    errors: number;
    p50: number | null;
    p95: number | null;
};

export type AppMap = { nodes: AppNode[]; links: AppLink[]; more: number };

export type TraceSpan = {
    id: string;
    depth: number;
    children: number;
    service: string;
    name: string;
    kind: string;
    from: number;
    ms: number;
    error: boolean;
    machine: string;
    message: string | null;
    attributes: Record<string, string>;
    exceptions: { type: string; message: string; stack: string }[];
};

export function signalName(signal: SignalName): string {
    return {
        traces: trans('Traces'),
        metrics: trans('Metrics'),
        logs: trans('Logs'),
    }[signal];
}

/** A length of time as short as it reads: 0.4 ms, 27 ms, 1.3 s. */
export function took(ms: number | null): string {
    if (ms === null) return '–';
    if (ms >= 60000) {
        return `${Math.floor(ms / 60000)} min ${Math.round((ms % 60000) / 1000)} s`;
    }
    if (ms >= 1000) {
        return `${Number((ms / 1000).toFixed(ms >= 10000 ? 0 : 1))} s`;
    }

    return `${ms >= 10 ? Math.round(ms) : Number(ms.toFixed(1))} ms`;
}

export function errorShare(figures: TraceFigures): string {
    if (figures.requests === 0 || figures.errors === 0) return '0%';
    const share = (figures.errors / figures.requests) * 100;

    return share < 0.1
        ? '<0.1%'
        : `${share.toFixed(share >= 10 ? 0 : 1).replace(/\.0$/, '')}%`;
}

/** Colours for the apps in one trace, by the order they come up in. */
const COLOURS = [
    'var(--dash-deploying)',
    '#2bb3a3',
    '#c48a2c',
    '#9a6ff0',
    '#d0618f',
    '#6d9a3c',
];

export function appColour(services: string[], service: string): string {
    return COLOURS[Math.max(0, services.indexOf(service)) % COLOURS.length];
}
