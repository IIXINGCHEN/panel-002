import { useMediaQuery, useResizeObserver } from '@vueuse/core';
import { computed, ref } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import { PAGE_WIDTHS, widthsNotReached } from '@/lib/pageWidths';
import type { PageWidth } from '@/lib/pageWidths';

const short = ref<PageWidth[]>([]);

/**
 * Marks the page with the widths it has no room for beside the panel, which `lg:` and the others
 * go by. With the panel closed they go by the window alone.
 */
export function usePageWidth(
    page: Ref<HTMLElement | null>,
    panel: Ref<HTMLElement | null>,
): Readonly<Ref<readonly string[]>> {
    useResizeObserver(page, () => {
        const next = panel.value?.offsetWidth
            ? widthsNotReached(page.value?.offsetWidth ?? 0)
            : [];

        if (next.join() !== short.value.join()) {
            short.value = next;
        }
    });

    return computed(() => short.value.map((name) => `under-${name}`));
}

/** What `max-sm:` and the others say in a template, for a script. */
export function usePageUnder(name: PageWidth): ComputedRef<boolean> {
    const window = useMediaQuery(`(width < ${PAGE_WIDTHS[name]}rem)`);

    return computed(() => window.value || short.value.includes(name));
}
