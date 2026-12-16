import type { DeployRow } from '@/components/apps/appTypes';
import { rowStatus } from '@/components/apps/appTypes';
import { jobStatus } from '@/lib/jobStatus';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';

export function deployBadge(
    row: Pick<DeployRow, 'state' | 'kind' | 'phase' | 'progress'>,
): ReturnType<typeof rowStatus> {
    if (row.state === 'queued' || row.state === 'running') {
        return {
            status: 'deploying',
            label: jobStatus(row.state, row.phase, row.progress).label,
        };
    }

    return rowStatus(row);
}

export function deployUrl(
    workspace: string,
    machine: number,
    service: string,
): string {
    const url = onWorkspace(
        machinesRoutes.services.show({ workspace, machine, service }),
    ).url;

    return `${url}/deploys`;
}
