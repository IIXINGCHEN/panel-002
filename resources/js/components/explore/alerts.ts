import { trans } from 'laravel-vue-i18n';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import type { Query, Unit } from '@/components/explore/explore';
import { everyName, show, stepName } from '@/components/explore/explore';

export type ChartAlert = {
    id: number;
    name: string;
    query: Query;
    /** The query written out. */
    text: string;
    unit: Unit;
    looksBack: string;
    side: 'above' | 'below';
    limit: number;
    every: number;
    paused: boolean;
    state: 'new' | 'ok' | 'over';
    value: number | null;
    /** Which group it is, when the alert is split. */
    detail: string | null;
    /** Why the last check couldn't tell. */
    error: string | null;
    checkedAt: string | null;
    changedAt: string | null;
};

export function stateOf(alert: ChartAlert): {
    status: DashStatus;
    label: string;
} {
    if (alert.paused) return { status: 'stopped', label: trans('Paused') };
    if (alert.error) {
        return { status: 'pending', label: trans('Can’t be checked') };
    }
    if (alert.state === 'over') {
        return { status: 'down', label: trans('Past its limit') };
    }

    return alert.state === 'ok'
        ? { status: 'live', label: trans('OK') }
        : { status: 'pending', label: trans('Not checked yet') };
}

const LENGTHS: Record<string, number> = { m: 60, h: 3600, d: 86400 };

export const secondsOf = (length: string): number =>
    Number(length.slice(0, -1)) * (LENGTHS[length.slice(-1)] ?? 60);

/** "above 2 s over 15 minutes" */
export function limitText(alert: ChartAlert): string {
    const about = {
        limit: show(alert.limit, alert.unit),
        time: stepName(secondsOf(alert.looksBack)),
    };

    return alert.side === 'above'
        ? trans('above :limit over :time', about)
        : trans('below :limit over :time', about);
}

export const everyText = (alert: ChartAlert): string => everyName(alert.every);
