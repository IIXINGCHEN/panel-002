import { trans } from 'laravel-vue-i18n';
import { passes } from '@/components/machines/serviceFormat';
import type {
    Service,
    ServiceFilter,
    ServiceStat,
} from '@/components/machines/serviceFormat';

export type StatusFilter = ServiceFilter;
export type ServiceSortKey =
    | 'name'
    | 'status'
    | 'cpu'
    | 'memory'
    | 'uptime'
    | 'ports';
export type ServiceSortDir = 'asc' | 'desc';

export type WorkspaceService = Service & {
    machine: { id: number; name: string };
    stat: ServiceStat | null;
};

export function statusTabs<T extends Service>(
    services: T[],
    matches: (service: T, filter: StatusFilter) => boolean = passes,
): { value: StatusFilter; label: string; count: number }[] {
    return (
        [
            ['all', trans('All')],
            ['managed', trans('Managed')],
            ['running', trans('Running')],
            ['stopped', trans('Stopped')],
            ['problems', trans('Problems')],
        ] as const
    ).map(([value, label]) => ({
        value,
        label,
        count: services.filter((s) => matches(s, value)).length,
    }));
}

/** The columns the table can be sorted by, in the order the Sort menu lists them. */
export const serviceSortOptions: {
    value: ServiceSortKey;
    label: string;
    /** The direction the column starts in when picked from the menu. */
    dir: ServiceSortDir;
}[] = [
    { value: 'cpu', label: trans('CPU usage'), dir: 'desc' },
    { value: 'memory', label: trans('Memory'), dir: 'desc' },
    { value: 'uptime', label: trans('Uptime'), dir: 'desc' },
    { value: 'name', label: trans('Name'), dir: 'asc' },
    { value: 'status', label: trans('Status'), dir: 'asc' },
    { value: 'ports', label: trans('Ports'), dir: 'asc' },
];
