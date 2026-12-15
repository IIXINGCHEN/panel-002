import { watch } from 'vue';

type Focusable = { focus: () => void };

/**
 * Focus a component once `delay` ms have passed and it has mounted, whichever is later.
 * A lazily loaded component can still be on its way when the delay ends; then it is
 * focused as soon as it arrives. Returns a function that cancels a focus not yet done.
 */
export function focusWhenReady(
    target: () => Focusable | null | undefined,
    delay: number,
): () => void {
    let stopWatching: (() => void) | undefined;
    let cancelled = false;

    const timer = setTimeout(() => {
        if (cancelled) {
            return;
        }

        const now = target();

        if (now) {
            now.focus();

            return;
        }

        stopWatching = watch(
            target,
            (arrived) => {
                if (arrived) {
                    stopWatching?.();
                    arrived.focus();
                }
            },
            { flush: 'post' },
        );
    }, delay);

    return () => {
        cancelled = true;
        clearTimeout(timer);
        stopWatching?.();
    };
}
