import type { FilledIconName } from '@/components/icons/filledIcons';

export type IntegrationTarget = {
    href?: string;
    alerts?: boolean;
};

export type IntegrationAccountLink = {
    id: number;
    label: string;
    href: string;
};

export type IntegrationAction = IntegrationTarget & {
    label: string;
    unavailable?: boolean;
    connect?: string;
    connectPath?: string;
    accounts?: IntegrationAccountLink[];
    hint?: { text: string; href: string | null; label: string | null };
};

export type Integration = {
    key: string;
    name: string;
    category: string;
    logo: string | null;
    initials: string | null;
    /** What it's for, in a few words. */
    line: string;
    description: string;
    tags: string[];
    connected: boolean;
    attention?: boolean;
    action: IntegrationAction | null;
    note?: string | null;
};

export type IntegrationCategory = {
    key: string;
    tab: string;
    title: string;
    subtitle: string;
    icon: FilledIconName;
};

export type IntegrationConnection = {
    key: string;
    name: string;
    logo: string | null;
    detail: string;
    target: IntegrationTarget | null;
    failing?: boolean;
};

export type TokenGuide = {
    extras: { key: string; label: string }[];
    variants: Record<
        string,
        {
            link: string;
            hint: string;
            prompt: string;
            permissions: string[];
            byHand: string[];
            account: boolean;
        }
    >;
};

export type ConnectField = {
    key: string;
    label: string;
    secret: boolean;
    help: string | null;
    link: string | null;
    linkLabel: string | null;
    placeholder: string | null;
    value?: string | null;
    required?: boolean;
    options?: { value: string; label: string; link?: string | null }[];
    snippet?: string | null;
    snippetLabel?: string | null;
    tokenGuide?: TokenGuide | null;
};

export type Capability = { key: string; label: string; description: string };

export type ProviderInfo = {
    key: string;
    name: string;
    fields: ConnectField[];
    capabilities: Capability[];
    multiple: boolean;
    reuse?: {
        provider: string;
        accounts: { id: number; label: string }[];
    };
};

export type OperationStep = {
    key: string;
    label: string;
    state: 'done' | 'current' | 'failed' | 'todo';
};

export type Operation = {
    id: number;
    integrationId: number;
    kind: 'create' | 'resize' | 'power_cycle';
    state: 'queued' | 'running' | 'done' | 'failed';
    name: string;
    type: string | null;
    from: string | null;
    serverId: string | null;
    machineId: number | null;
    machineName: string | null;
    error: string | null;
    note?: string | null;
    command?: string | null;
    steps: OperationStep[];
    createdAt: string | null;
    finishedAt: string | null;
};

export type CloudServer = {
    id: string;
    name: string;
    status: 'running' | 'starting' | 'stopping' | 'off' | 'deleting' | 'other';
    type: string;
    typeLabel: string;
    cores: number;
    memoryGb: number;
    diskGb: number;
    location: string;
    city: string | null;
    country: string | null;
    ipv4: string | null;
    ipv6: string | null;
    architecture: string | null;
    createdAt: string | null;
    fixedIp?: boolean | null;
};

export type ServerRules = {
    powerOff: boolean;
    disk: 'optional' | 'always' | 'kept';
    down: boolean;
    gracefulRestart: boolean;
    snapshotsPerServer: boolean;
    sizing?: 'types' | 'custom';
    powerCycleSteps?: boolean;
    stopChangesIp?: boolean;
    rootPassword?: boolean;
};

export type ServerSize = { cores: number; memoryGb: number; diskGb: number };

export type SizeLimits = {
    maxCores: number;
    maxMemoryGb: number;
    minDiskGb: number;
    liveCores: boolean;
    liveMemory: boolean;
};

export type MachineCloudServer = {
    integration: {
        id: number;
        provider: string;
        name: string;
        label: string;
        status: string;
    };
    server: CloudServer;
    syncedAt: string | null;
    can: string[];
    rules: ServerRules;
    operation: Operation | null;
};

export type ServerTypeOption = {
    name: string;
    label: string;
    cores: number;
    memoryGb: number;
    diskGb: number;
    cpu: string;
    architecture: string;
    storage?: string;
    locations?: string[];
    prices?: Record<string, { monthly: number; hourly: number }>;
    monthly?: number | null;
    hourly?: number | null;
};

export type ServerPlans = {
    locations: {
        name: string;
        city: string;
        country: string;
        zone: string | null;
    }[];
    types: ServerTypeOption[];
    images: {
        id: string;
        label: string;
        os: string;
        version: string | null;
        architecture: string;
        recommended: boolean;
        location?: string | null;
        size?: ServerSize | null;
        agent?: boolean | null;
        cloudInit?: boolean | null;
    }[];
    keys: { id: string; name: string; fingerprint: string | null }[];
    currency: string;
    rules?: ServerRules;
};

export type Snapshot = {
    id: string;
    name: string;
    status: string;
    sizeGb: number | null;
    diskGb: number | null;
    createdAt: string | null;
};

export const LOGO_IMAGES: Record<string, string> = {};

export function sizeLine(type: {
    cores: number;
    memoryGb: number;
    diskGb: number;
}): string {
    const memory = Number.isInteger(type.memoryGb)
        ? String(type.memoryGb)
        : type.memoryGb.toFixed(1);

    return `${type.cores} vCPU · ${memory} GB · ${type.diskGb} GB`;
}

export function money(amount: number, currency: string): string {
    try {
        return new Intl.NumberFormat(undefined, {
            style: 'currency',
            currency,
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(amount);
    } catch {
        return `${amount.toFixed(2)} ${currency}`;
    }
}

export type JsonResult<T> =
    | { ok: true; data: T }
    | {
          ok: false;
          errors: Record<string, string>;
          message: string;
          /** The reply's HTTP status, or null when nothing came back. */
          status: number | null;
      };

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

export async function sendJson<T>(
    method: 'GET' | 'POST' | 'DELETE',
    url: string,
    body?: unknown,
): Promise<JsonResult<T>> {
    const init: RequestInit = {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
            Accept: 'application/json',
            ...(method === 'GET'
                ? {}
                : {
                      'Content-Type': 'application/json',
                      'X-CSRF-TOKEN': csrf(),
                  }),
        },
    };
    if (method !== 'GET' && body !== undefined) {
        init.body = JSON.stringify(body);
    }

    let response: Response;
    try {
        response = await fetch(url, init);
    } catch {
        return { ok: false, errors: {}, message: '', status: null };
    }

    const data = (await response.json().catch(() => null)) as Record<
        string,
        unknown
    > | null;
    if (response.ok) return { ok: true, data: data as T };

    const errors: Record<string, string> = {};
    const raw = (data?.errors ?? {}) as Record<string, string[] | string>;
    for (const [key, value] of Object.entries(raw)) {
        errors[key] = Array.isArray(value) ? (value[0] ?? '') : value;
    }
    const message =
        (typeof data?.error === 'string' ? data.error : null) ??
        errors.form ??
        Object.values(errors)[0] ??
        (typeof data?.message === 'string' ? data.message : '');

    return { ok: false, errors, message, status: response.status };
}

export type CloudRegion = {
    name: string;
    city: string;
    country: string;
    zone: string | null;
    chosen: boolean;
    default: boolean;
    servers: number;
    linked: string[];
};

export function stopChangesIp(cloud: MachineCloudServer): boolean {
    return (
        !!cloud.rules.stopChangesIp &&
        cloud.server.fixedIp !== true &&
        cloud.server.ipv4 !== null
    );
}
