import { trans } from 'laravel-vue-i18n';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import type { Machine } from '@/components/machines/machines';

export const MACHINE_TABS = [
    'overview',
    'readme',
    'services',
    'storage',
    'system-updates',
    'backups',
    'firewall',
    'access',
    'history',
    'terminal',
] as const;

export type MachineTabKey = (typeof MACHINE_TABS)[number];

export type MachineTab = {
    key: MachineTabKey;
    label: string;
    icon: FilledIconName;
    count?: number;
    hint?: string;
};

/** A machine's tabs, the same on its own page and in its settings. */
export function machineTabs(services: number, updates: number): MachineTab[] {
    return [
        { key: 'overview', label: trans('Overview'), icon: 'monitors-fill' },
        { key: 'readme', label: trans('Readme'), icon: 'docs-fill' },
        {
            key: 'services',
            label: trans('Services'),
            icon: 'layers-fill',
            count: services,
        },
        { key: 'storage', label: trans('Storage'), icon: 'database-fill' },
        {
            key: 'system-updates',
            label: trans('Updates'),
            icon: 'update-fill',
            count: updates,
            hint: trans(':count updates waiting', { count: String(updates) }),
        },
        { key: 'backups', label: trans('Backups'), icon: 'archive' },
        { key: 'firewall', label: trans('Firewall'), icon: 'lock-fill' },
        { key: 'access', label: trans('Access'), icon: 'key-fill' },
        { key: 'history', label: trans('History'), icon: 'history' },
        { key: 'terminal', label: trans('Terminal'), icon: 'terminal-fill' },
    ];
}

/** How a machine is doing, for the badge beside its name. */
export function machineStatus(machine: Machine): {
    status: DashStatus;
    label: string;
} {
    if (machine.maintenance)
        return { status: 'pending', label: trans('In maintenance') };
    if (machine.setup)
        return {
            status: 'deploying',
            label: {
                connecting: trans('Connecting'),
                discovering: trans('Discovering'),
                securing: trans('Securing'),
            }[machine.setup],
        };
    switch (machine.connection) {
        case 'online':
        case 'demo':
            return { status: 'live', label: trans('Live') };
        case 'degraded':
            return { status: 'pending', label: trans('Delayed') };
        case 'connecting':
            return { status: 'deploying', label: trans('Connecting') };
        default:
            return { status: 'down', label: trans('Offline') };
    }
}
