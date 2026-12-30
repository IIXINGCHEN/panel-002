import { trans } from 'laravel-vue-i18n';
import type { DeployRow } from '@/components/apps/appTypes';

/** What the robot between the app and its steps is busy with. */
export type DeployScene =
    | 'waiting'
    | 'fetching'
    | 'building'
    | 'checking'
    | 'switching'
    | 'live';

export type DeployStep = { label: string; now: string; scene: DeployScene };

/** What a deploy goes through, in the words of someone waiting for it. The machine reports finer phases than these. */
export function deploySteps(
    row: Pick<DeployRow, 'kind' | 'image'>,
): DeployStep[] {
    if (row.kind === 'rollback') {
        return [
            {
                label: trans('Start the old version'),
                now: trans('Starting'),
                scene: 'building',
            },
            {
                label: trans('Check it works'),
                now: trans('Checking it works'),
                scene: 'checking',
            },
            {
                label: trans('Switch to it'),
                now: trans('Going live'),
                scene: 'switching',
            },
        ];
    }

    return [
        row.image
            ? {
                  label: trans('Get it ready'),
                  now: trans('Preparing'),
                  scene: 'fetching',
              }
            : {
                  label: trans('Get the code'),
                  now: trans('Getting the code'),
                  scene: 'fetching',
              },
        row.image
            ? {
                  label: trans('Pull the image'),
                  now: trans('Pulling'),
                  scene: 'fetching',
              }
            : {
                  label: trans('Build it'),
                  now: trans('Building'),
                  scene: 'building',
              },
        {
            label: trans('Start it and check it works'),
            now: trans('Starting'),
            scene: 'checking',
        },
        {
            label: trans('Switch to the new version'),
            now: trans('Going live'),
            scene: 'switching',
        },
    ];
}

const DEPLOY: Record<string, number> = {
    snapshot: 0,
    prepare: 0,
    fetch: 0,
    files: 0,
    env: 0,
    build: 1,
    start: 2,
    health: 2,
    proxy: 3,
    verify: 3,
    record: 3,
    drain: 3,
};
const ROLLBACK: Record<string, number> = {
    start: 0,
    health: 1,
    proxy: 2,
    record: 2,
    drain: 2,
};

/** Which step it's on, from 0. A phase this doesn't know goes by how far along the machine says it is. */
export function currentStep(
    row: Pick<DeployRow, 'kind' | 'phase' | 'progress'>,
): number {
    const rollback = row.kind === 'rollback';
    const known = (rollback ? ROLLBACK : DEPLOY)[row.phase ?? ''];
    if (known !== undefined) return known;
    const progress = row.progress ?? 0;
    if (rollback) return progress < 60 ? 0 : progress < 80 ? 1 : 2;

    return progress < 40 ? 0 : progress < 60 ? 1 : progress < 80 ? 2 : 3;
}
