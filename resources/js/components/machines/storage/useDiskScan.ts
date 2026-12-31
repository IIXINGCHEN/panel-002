import { trans } from 'laravel-vue-i18n';
import { onBeforeUnmount, ref } from 'vue';
import { bytesLabel } from '@/components/machines/machineFormat';
import type {
    AutoClean,
    ClearKey,
    DiskGrowth,
    DiskScan,
} from '@/components/machines/storage/storage';
import { errorMessage, failIfBad, jobReason } from '@/lib/errors';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';

type Latest = {
    scan: DiskScan | null;
    /** Something was cleared after that scan. */
    outdated: boolean;
    scanning: string | null;
    cleaning: string | null;
    growth: DiskGrowth | null;
    auto: AutoClean;
};

type Cleaned = {
    jobId: string;
    state: string;
    finished: boolean;
    error: { message?: string } | null;
    freed: number | null;
    done: { what: string; bytes: number }[];
    skipped: { what: string; reason: string }[];
};

type Job = {
    state: string;
    finished: boolean;
    error: { message?: string } | null;
};

/** What to clear: names `disk_clean` knows, and Docker's by id. */
export type Picked = {
    what: ClearKey[];
    images: string[];
    build_cache: boolean;
};

/** A scan older than this is taken again when the tab opens. */
const STALE_AFTER = 24 * 3600_000;

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

/** The scan of one of a machine's disks: the last one, taking another, and clearing what it found. */
export function useDiskScan(machineId: number, online: () => boolean) {
    const base = workspacePath(`/machines/${machineId}/disk-usage`);
    const path = ref('/');
    const scan = ref<DiskScan | null>(null);
    const growth = ref<DiskGrowth | null>(null);
    const auto = ref<AutoClean | null>(null);
    const loading = ref(true);
    const scanning = ref(false);
    const cleaning = ref(false);
    const problem = ref<string | null>(null);
    const kept = ref<string[]>([]);
    const timers = new Set<ReturnType<typeof setTimeout>>();
    let active = true;

    onBeforeUnmount(() => {
        active = false;
        timers.forEach(clearTimeout);
    });

    async function read<T>(url: string): Promise<T> {
        const response = await fetch(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            cache: 'no-store',
        });
        await failIfBad(response);

        return (await response.json()) as T;
    }

    async function send<T>(
        url: string,
        body: object,
        method: 'POST' | 'PUT' = 'POST',
    ): Promise<T> {
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf(),
            },
            body: JSON.stringify(body),
        });
        await failIfBad(response);

        return (await response.json()) as T;
    }

    /** Waits for a job. A failed read is only a dropped connection, so it asks again. */
    function follow<T extends Job>(jobId: string): Promise<T> {
        return new Promise((resolve, reject) => {
            const tick = async () => {
                if (!active) return;
                try {
                    const job = await read<T>(`${base}/${jobId}`);
                    if (job.state === 'stale') {
                        return reject(
                            new Error(
                                trans(
                                    'The machine stopped answering. Check it’s online and try again.',
                                ),
                            ),
                        );
                    }
                    if (job.finished) {
                        return job.state === 'succeeded'
                            ? resolve(job)
                            : reject(
                                  new Error(
                                      jobReason(
                                          job.error,
                                          trans('It didn’t finish. Try again.'),
                                      ),
                                  ),
                              );
                    }
                } catch {}
                const timer = setTimeout(() => {
                    timers.delete(timer);
                    void tick();
                }, 1500);
                timers.add(timer);
            };
            void tick();
        });
    }

    async function finishScan(disk: string, jobId: string): Promise<void> {
        const done = await follow<DiskScan>(jobId);
        if (path.value === disk) scan.value = done;
    }

    async function start(): Promise<void> {
        if (scanning.value) return;
        const disk = path.value;
        scanning.value = true;
        problem.value = null;
        try {
            const job = await send<DiskScan>(
                base,
                disk === '/' ? {} : { path: disk },
            );
            await finishScan(disk, job.jobId);
        } catch (cause) {
            if (path.value === disk) problem.value = errorMessage(cause);
        } finally {
            if (path.value === disk) scanning.value = false;
        }
    }

    async function finishCleaning(jobId: string): Promise<void> {
        cleaning.value = true;
        try {
            const done = await follow<Cleaned>(jobId);
            toast.success(
                done.freed
                    ? trans(':size freed', { size: bytesLabel(done.freed) })
                    : trans('Cleared. There was hardly anything left to free.'),
            );
            kept.value = done.skipped.map((row) => row.reason).filter(Boolean);
        } finally {
            cleaning.value = false;
        }
        void start();
    }

    async function clean(picked: Picked): Promise<void> {
        if (cleaning.value) return;
        cleaning.value = true;
        problem.value = null;
        kept.value = [];
        try {
            const job = await send<Cleaned>(`${base}/clean`, picked);
            await finishCleaning(job.jobId);
        } catch (cause) {
            cleaning.value = false;
            problem.value = errorMessage(cause);
        }
    }

    /** The choice shows at once, and goes back if it can't be saved. */
    async function schedule(when: AutoClean['when']): Promise<void> {
        const before = auto.value;
        if (!before || before.when === when) return;
        auto.value = { ...before, when };
        problem.value = null;
        try {
            auto.value = await send<AutoClean>(
                `${base}/schedule`,
                { when },
                'PUT',
            );
        } catch (cause) {
            auto.value = before;
            problem.value = errorMessage(cause);
        }
    }

    async function open(disk: string): Promise<void> {
        path.value = disk;
        scan.value = null;
        growth.value = null;
        scanning.value = false;
        problem.value = null;
        loading.value = true;
        try {
            const latest = await read<Latest>(
                `${base}?path=${encodeURIComponent(disk)}`,
            );
            if (path.value !== disk) return;
            scan.value = latest.scan;
            growth.value = latest.growth;
            auto.value = latest.auto;
            loading.value = false;
            if (latest.cleaning && !cleaning.value) {
                finishCleaning(latest.cleaning).catch((cause) => {
                    problem.value = errorMessage(cause);
                });
            } else if (
                online() &&
                (latest.scanning ||
                    latest.outdated ||
                    !latest.scan?.report ||
                    Date.now() - Date.parse(latest.scan.scannedAt ?? '') >
                        STALE_AFTER)
            ) {
                void start();
            }
        } catch (cause) {
            if (path.value !== disk) return;
            loading.value = false;
            problem.value = errorMessage(cause);
        }
    }

    return {
        path,
        scan,
        growth,
        auto,
        loading,
        scanning,
        cleaning,
        problem,
        kept,
        open,
        start,
        clean,
        schedule,
    };
}
