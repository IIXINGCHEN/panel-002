import { trans } from 'laravel-vue-i18n';

/** What the robot between the app and its steps is busy with. */
export type DeployScene =
    | 'waiting'
    | 'fetching'
    | 'building'
    | 'checking'
    | 'switching'
    | 'live';

export type DeployStep = { label: string; now: string; scene: DeployScene };

/** As much of a deploy as its steps need. */
export type SteppedDeploy = {
    kind?: string;
    state: string;
    phase: string | null;
    progress: number | null;
    /** What it's made from: a template's files, a Compose file in a repository, an image, or code. */
    source?: 'template' | 'compose' | 'image' | 'code';
    /** It waited, or still does, for the panel to share the server's web ports. */
    sharesPorts?: boolean;
};

/** What a deploy goes through, in the words of someone waiting for it. The machine reports finer phases than these. */
export function deploySteps(
    row: Pick<SteppedDeploy, 'kind' | 'source' | 'sharesPorts'>,
): DeployStep[] {
    if (row.sharesPorts) {
        return [
            {
                label: trans('Get this server ready'),
                now: trans('Getting the server ready'),
                scene: 'waiting',
            },
            ...deploySteps({ ...row, sharesPorts: false }),
        ];
    }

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

    // Compose fetches or builds everything and starts it in one go.
    if (row.source === 'template' || row.source === 'compose') {
        const template = row.source === 'template';

        return [
            {
                label: template
                    ? trans('Get the files')
                    : trans('Get the code'),
                now: template ? trans('Preparing') : trans('Getting the code'),
                scene: 'fetching',
            },
            {
                label: template
                    ? trans('Pull the images and start it')
                    : trans('Build it and start it'),
                now: template
                    ? trans('Pulling and starting')
                    : trans('Building'),
                scene: 'building',
            },
            {
                label: trans('Finish up'),
                now: trans('Finishing up'),
                scene: 'checking',
            },
        ];
    }

    return [
        row.source === 'image'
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
        row.source === 'image'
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

/** Which step it's on, from 0: -1 before it starts, and past the last once it's live. */
export function currentStep(row: SteppedDeploy): number {
    if (row.sharesPorts) {
        return currentStep({ ...row, sharesPorts: false }) + 1;
    }
    if (row.state === 'succeeded') return deploySteps(row).length;
    if (row.state === 'queued') return -1;
    const rollback = row.kind === 'rollback';
    const last = deploySteps(row).length - 1;
    const known = (rollback ? ROLLBACK : DEPLOY)[row.phase ?? ''];
    if (known !== undefined) return Math.min(known, last);
    // A phase this doesn't know goes by how far along the machine says it is.
    const progress = row.progress ?? 0;
    if (rollback) return progress < 60 ? 0 : progress < 80 ? 1 : 2;

    return Math.min(
        progress < 40 ? 0 : progress < 60 ? 1 : progress < 80 ? 2 : 3,
        last,
    );
}
