// Downloads nobody asked for yet (the next pages' data and code) go through here, so every
// one of them waits for the browser to be idle and none of them runs when the person has
// asked their browser to save data.

type IdleWindow = {
    requestIdleCallback?: (
        callback: () => void,
        options?: { timeout: number },
    ) => number;
};

export function savesData(): boolean {
    if (typeof navigator === 'undefined') {
        return false;
    }

    const connection = (
        navigator as Navigator & { connection?: { saveData?: boolean } }
    ).connection;

    return connection?.saveData === true;
}

function whenIdle(task: () => void): void {
    const idle = (globalThis as IdleWindow).requestIdleCallback;

    if (typeof idle === 'function') {
        idle(task, { timeout: 2000 });
    } else {
        setTimeout(task, 300);
    }
}

/**
 * Run the tasks one at a time, each when the browser is idle. A task that returns a promise
 * (a page's data) is finished before the next one starts, so the server gets these one by
 * one rather than as a burst. Returns false, and runs nothing, when there is no browser or
 * the connection asks to save data.
 */
export function loadInBackground(
    tasks: (() => void | Promise<unknown>)[],
): boolean {
    if (typeof window === 'undefined' || savesData()) {
        return false;
    }

    const queue = [...tasks];

    const next = (): void => {
        const task = queue.shift();

        if (!task) {
            return;
        }

        void Promise.resolve()
            .then(task)
            .catch(() => {})
            .finally(() => whenIdle(next));
    };

    whenIdle(next);

    return true;
}
