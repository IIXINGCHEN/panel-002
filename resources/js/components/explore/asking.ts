import type {
    Condition,
    Query,
    Said,
    When,
} from '@/components/explore/explore';
import { given, QueryError, ready, send } from '@/components/explore/explore';
import { responseError } from '@/lib/errors';
import { headers } from '@/lib/install';
import { workspacePath } from '@/lib/workspaceRoute';

export type Asked = ({ query: Query } | { text: string }) &
    When & { compare?: boolean; filters?: Condition[] };

type Job = {
    to: string;
    body: Asked;
    done: (said: Said) => void;
    fail: (error: unknown) => void;
    over: boolean;
    /** Tells the request it's in that nobody waits for this one anymore. */
    left?: () => void;
};

type Line = { i: number; said?: Said; message?: string; at?: number | null };

/** Requests with a lot of charts in them, and requests of any kind, that go on at the same time. */
const LANES = 2;
const MOST = 4;
/** This few charts go in one request; more are dealt out over the lanes. */
const FEW = 3;
/** Charts the panel takes in one request. */
const TOGETHER = 40;

let queue: Job[] = [];
let running = 0;
let timer: ReturnType<typeof setTimeout> | undefined;

/**
 * One chart's answer. Charts asked for at the same moment share a request, and
 * each gets its answer as soon as that one is there.
 */
export function ask(asked: Asked, signal?: AbortSignal): Promise<Said> {
    return new Promise((resolve, reject) => {
        const leave = (): void => {
            if (job.over) return;
            close();
            reject(new DOMException('Aborted', 'AbortError'));
            job.left?.();
        };
        const close = (): void => {
            job.over = true;
            signal?.removeEventListener('abort', leave);
        };
        const job: Job = {
            to: workspacePath('/monitors/explore'),
            body: {
                ...asked,
                ...('query' in asked ? { query: ready(asked.query) } : {}),
                ...(asked.filters ? { filters: given(asked.filters) } : {}),
            },
            done: (said) => {
                if (job.over) return;
                close();
                resolve(said);
            },
            fail: (error) => {
                if (job.over) return;
                close();
                reject(
                    error instanceof Error ? error : new Error(String(error)),
                );
            },
            over: false,
        };
        if (signal?.aborted) {
            leave();

            return;
        }
        signal?.addEventListener('abort', leave);
        queue.push(job);
        timer ??= setTimeout(start, 0);
    });
}

function start(): void {
    timer = undefined;
    queue = queue.filter((job) => !job.over);
    while (queue.length > 0 && running < (queue.length > FEW ? LANES : MOST)) {
        const same = queue.filter((job) => job.to === queue[0].to);
        // Dealt out in turn, so the charts at the top of the page come first in both.
        const lanes = same.length > FEW ? LANES - running : 1;
        const jobs = same.filter((_, i) => i % lanes === 0).slice(0, TOGETHER);
        queue = queue.filter((job) => !jobs.includes(job));
        running++;
        void (jobs.length === 1 ? alone(jobs[0]) : together(jobs)).finally(
            () => {
                running--;
                start();
            },
        );
    }
}

async function alone(job: Job): Promise<void> {
    const stop = new AbortController();
    job.left = () => stop.abort();
    try {
        job.done(await send<Said>('POST', job.to, job.body, stop.signal));
    } catch (error) {
        job.fail(error);
    }
}

async function together(jobs: Job[]): Promise<void> {
    const stop = new AbortController();
    for (const job of jobs) {
        job.left = () => {
            if (jobs.every((one) => one.over)) stop.abort();
        };
    }
    try {
        const response = await fetch(`${jobs[0].to}/charts`, {
            method: 'POST',
            headers: headers(),
            body: JSON.stringify({ charts: jobs.map((job) => job.body) }),
            credentials: 'same-origin',
            signal: stop.signal,
        });
        if (!response.ok || !response.body) {
            throw new Error(await responseError(response));
        }
        let came = 0;
        for await (const line of lines(response.body)) {
            came++;
            const job = jobs[line.i];
            if (line.said) job?.done(line.said);
            else job?.fail(new QueryError(line.message ?? '', line.at));
        }
        // The panel stops after a while when they're slow: the rest go in another request.
        const rest = jobs.filter((job) => !job.over);
        if (rest.length > 0 && came === 0) throw new Error('');
        queue.unshift(...rest);
    } catch (error) {
        for (const job of jobs) job.fail(error);
    }
}

async function* lines(body: ReadableStream<Uint8Array>): AsyncGenerator<Line> {
    const reader = body.getReader();
    const decoder = new TextDecoder();
    let text = '';
    for (;;) {
        const { done, value } = await reader.read();
        text += decoder.decode(value, { stream: !done });
        const whole = text.split('\n');
        text = whole.pop() ?? '';
        for (const line of whole) {
            if (line) yield JSON.parse(line) as Line;
        }
        if (done) return;
    }
}
