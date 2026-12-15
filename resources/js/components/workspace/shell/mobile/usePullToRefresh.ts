import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, ref, watch } from 'vue';
import type { Ref } from 'vue';
import { haptic } from '@/native/bridge';

/** How far to pull, after the drag is halved, before letting go reloads the page. */
export const PULL_THRESHOLD = 64;
const PULL_MAX = 96;
/** Where the page rests while it reloads. */
const PULL_HOLD = 52;
/** Long enough to see the spinner, so a quick reload doesn't look like nothing happened. */
const MIN_SPIN = 450;

// Pull to refresh in the phone layout: pull the page down from the top and let go past the line
// to reload it, keeping your place. It only takes over a drag that starts at the very top and
// goes mostly down, so sideways table scrolling and ordinary scrolling are left alone.
export function usePullToRefresh(
    target: Readonly<Ref<HTMLElement | null | undefined>>,
    enabled: Readonly<Ref<boolean>>,
): {
    distance: Ref<number>;
    refreshing: Ref<boolean>;
    dragging: Ref<boolean>;
} {
    const distance = ref(0);
    const refreshing = ref(false);
    const dragging = ref(false);

    let startX = 0;
    let startY: number | null = null;
    let pulling = false;
    let armed = false;
    let settle: ReturnType<typeof setTimeout> | undefined;

    function start(event: TouchEvent): void {
        const el = target.value;
        startY = null;

        if (
            !enabled.value ||
            refreshing.value ||
            !el ||
            el.scrollTop > 0 ||
            event.touches.length !== 1
        ) {
            return;
        }

        startX = event.touches[0].clientX;
        startY = event.touches[0].clientY;
        pulling = false;
        armed = false;
    }

    function move(event: TouchEvent): void {
        if (startY === null) {
            return;
        }

        const dy = event.touches[0].clientY - startY;
        const dx = event.touches[0].clientX - startX;

        if (!pulling) {
            // Wait until the drag shows its direction, then let go of anything that isn't a pull down.
            if (Math.abs(dy) < 6 && Math.abs(dx) < 6) {
                return;
            }
            if (
                dy <= 0 ||
                Math.abs(dx) > dy ||
                (target.value?.scrollTop ?? 0) > 0
            ) {
                startY = null;

                return;
            }
            pulling = true;
            dragging.value = true;
        }

        if (event.cancelable) {
            event.preventDefault();
        }

        distance.value = Math.max(0, Math.min(PULL_MAX, dy * 0.5));

        const over = distance.value >= PULL_THRESHOLD;
        if (over !== armed) {
            armed = over;
            if (over) {
                haptic('light');
            }
        }
    }

    function end(): void {
        startY = null;

        if (!pulling) {
            return;
        }

        pulling = false;
        dragging.value = false;

        if (armed) {
            refresh();
        } else {
            distance.value = 0;
        }
        armed = false;
    }

    function refresh(): void {
        refreshing.value = true;
        distance.value = PULL_HOLD;
        const began = Date.now();

        router.reload({
            onFinish: () => {
                clearTimeout(settle);
                settle = setTimeout(
                    () => {
                        refreshing.value = false;
                        distance.value = 0;
                    },
                    Math.max(0, MIN_SPIN - (Date.now() - began)),
                );
            },
        });
    }

    function attach(el: HTMLElement): void {
        el.addEventListener('touchstart', start, { passive: true });
        el.addEventListener('touchmove', move, { passive: false });
        el.addEventListener('touchend', end);
        el.addEventListener('touchcancel', end);
    }

    function detach(el: HTMLElement): void {
        el.removeEventListener('touchstart', start);
        el.removeEventListener('touchmove', move);
        el.removeEventListener('touchend', end);
        el.removeEventListener('touchcancel', end);
    }

    watch(
        target,
        (el, old) => {
            if (old) {
                detach(old);
            }
            if (el) {
                attach(el);
            }
        },
        { immediate: true },
    );

    onBeforeUnmount(() => {
        clearTimeout(settle);
        if (target.value) {
            detach(target.value);
        }
    });

    return { distance, refreshing, dragging };
}
