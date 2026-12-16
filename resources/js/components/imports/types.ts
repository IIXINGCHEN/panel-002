export type ImportPlatform = 'dokploy' | 'coolify';

export type ImportSummary = {
    id: number;
    platform: ImportPlatform;
    source: 'api' | 'file';
    label: string;
    status: 'reading' | 'ready' | 'failed';
    error: string | null;
    errorField: string | null;
    version: string | null;
    machine: number | null;
    cleared: boolean;
    moving: boolean;
    readAt: string | null;
    createdAt: string | null;
};

export type ImportNote = {
    tone: 'bad' | 'input' | 'warn' | 'info';
    text: string;
};

export type ImportRow = {
    key: string;
    project: string;
    environment: string;
    name: string;
    kind: string;
    type: string;
    from: string | null;
    target: string;
    state: 'ready' | 'input' | 'skip';
    notes: ImportNote[];
    domains: string[];
    server: string | null;
};

export type ImportPreview = {
    rows: ImportRow[];
    counts: { ready: number; input: number; skip: number };
    projects: number;
    domains: number;
    databases: number;
    warnings: string[];
};

export type ImportData = {
    state: 'adopting' | 'copying' | 'copied' | 'failed' | 'skipped';
    note: string | null;
    at: string | null;
};

export type ImportMove = {
    state: 'deploying' | 'done' | 'failed';
    service: string | null;
    error: string | null;
    project: string | null;
    data: ImportData | null;
};

export type ImportSetup = {
    machines: { id: number; name: string; platform: ImportPlatform | null }[];
    imports: ImportSummary[];
};
