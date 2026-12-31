import type { ChartKind } from '@/components/explore/explore';

export type Example = {
    title: string;
    text: string;
    chart: ChartKind;
    range?: string;
};

/** Questions to start from, for each source. Titles are translated where they're shown. */
export const EXAMPLES: Record<string, Example[]> = {
    requests: [
        {
            title: 'Requests a minute by app',
            text: 'requests | show rate() by app',
            chart: 'area',
        },
        {
            title: 'Slowest requests',
            text: 'requests | show p95(duration), count() by request | top 20',
            chart: 'table',
        },
        {
            title: 'Answers of 400 and up by status code',
            text: 'requests | where status >= 400 | show count() by status',
            chart: 'bars',
        },
        {
            title: 'Every request by how long it took',
            text: 'requests | show spread(duration)',
            chart: 'heat',
        },
    ],
    calls: [
        {
            title: 'Queries that take the most time in all',
            text: 'calls | where kind == "database" | show sum(duration), count(), p95(duration) by call | top 20',
            chart: 'table',
        },
        {
            title: 'Slowest services your apps call',
            text: 'calls | where kind != "database" | show p95(duration) by target',
            chart: 'line',
        },
    ],
    machines: [
        {
            title: 'CPU by machine',
            text: 'machines | show avg(cpu) by machine',
            chart: 'line',
        },
        {
            title: 'Fullest disks',
            text: 'machines | show max(disk) by machine | top 20',
            chart: 'list',
        },
        {
            title: 'Network in and out',
            text: 'machines | show rate(received), rate(sent)',
            chart: 'line',
        },
    ],
    apps: [
        {
            title: 'Memory by app',
            text: 'apps | show all(memory) by app',
            chart: 'area',
            range: '6h',
        },
        {
            title: 'Apps using the most CPU',
            text: 'apps | show max(cpu), avg(cpu) by app, machine | top 20',
            chart: 'table',
            range: '6h',
        },
    ],
    logs: [
        {
            title: 'Error lines by app',
            text: 'logs | where level == "error" | show count() by app',
            chart: 'bars',
        },
        {
            title: 'Lines by level',
            text: 'logs | show count() by level',
            chart: 'bars',
        },
    ],
    sites: [
        {
            title: 'Visitors by site',
            text: 'sites | show visitors() by app',
            chart: 'area',
        },
        {
            title: 'How sites answered',
            text: 'sites | show ok(), redirects(), not_found(), errors()',
            chart: 'bars',
        },
    ],
    checks: [
        {
            title: 'Uptime by monitor',
            text: 'checks | show uptime(), avg(duration) by monitor | bottom 20',
            chart: 'table',
            range: '7d',
        },
    ],
    jobs: [
        {
            title: 'Deploys and jobs by kind',
            text: 'jobs | show count() by kind',
            chart: 'bars',
            range: '30d',
        },
        {
            title: 'Slowest deploys and jobs',
            text: 'jobs | show max(duration), avg(duration), count() by app, kind | top 20',
            chart: 'table',
            range: '30d',
        },
    ],
    activity: [
        {
            title: 'Who did what',
            text: 'activity | where person != "" | show count() by person, action | top 50',
            chart: 'table',
            range: '30d',
        },
    ],
};
