import { nextTick, onBeforeUnmount, onMounted, watch } from 'vue';
import type { Ref } from 'vue';

type El = Readonly<Ref<HTMLElement | null>>;

const CURVE = 'cubic-bezier(0.32, 0.72, 0, 1)';

/**
 * Keeps one element in a place the layout leaves empty for it, and glides it over when that place changes: Ask AI's
 * robot is large on an empty chat and small in the header once it starts.
 */
export function useRobotSpot(options: {
    /** What both places are inside. */
    area: El;
    robot: El;
    /** Where it belongs now. Hidden (or not there) hides the robot too. */
    slot: () => HTMLElement | null;
    /** Changes when it should go somewhere else. */
    moves: () => unknown;
    /** Whether it floats a little where it is. */
    floats: () => boolean;
}) {
    let spot = '';
    let hidden = true;
    let sway: Animation | undefined;
    let room: ResizeObserver | undefined;
    const still = () =>
        window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function float(on: boolean) {
        const inner = options.robot.value?.firstElementChild;
        if (!inner || on === !!sway || (on && still())) return;
        if (on) {
            sway = inner.animate(
                [
                    { transform: 'none', easing: 'ease-out' },
                    {
                        transform: 'translateY(-5px) rotate(-1deg)',
                        easing: 'ease-in-out',
                        offset: 0.25,
                    },
                    {
                        transform: 'translateY(5px) rotate(1.2deg)',
                        easing: 'ease-in',
                        offset: 0.75,
                    },
                    { transform: 'none' },
                ],
                { duration: 9000, delay: 400, iterations: Infinity },
            );
            return;
        }
        // Comes to rest from wherever it had floated to.
        const from = getComputedStyle(inner).transform;
        sway?.cancel();
        sway = undefined;
        inner.animate([{ transform: from }, { transform: 'none' }], {
            duration: 320,
            easing: CURVE,
        });
    }

    function place(glide: boolean) {
        const area = options.area.value;
        const robot = options.robot.value;
        if (!area || !robot) return;
        const to = options.slot()?.getBoundingClientRect();
        if (!to?.width) {
            hidden = true;
            robot.style.opacity = '0';
            float(false);
            return;
        }
        const all = area.getBoundingClientRect();
        const next = `translate(${to.left - all.left}px, ${to.top - all.top}px) scale(${to.width / robot.offsetWidth})`;
        if (next !== spot || hidden) {
            robot.style.transition =
                glide && !hidden && !still()
                    ? `transform 560ms ${CURVE}`
                    : 'opacity 160ms';
            robot.style.transform = spot = next;
            robot.style.opacity = '1';
            hidden = false;
        }
        float(options.floats());
    }

    watch(options.moves, async () => {
        await nextTick();
        place(true);
    });
    onMounted(() => {
        place(false);
        room = new ResizeObserver(() => place(false));
        if (options.area.value) room.observe(options.area.value);
    });
    onBeforeUnmount(() => {
        room?.disconnect();
        sway?.cancel();
    });

    return { place };
}
