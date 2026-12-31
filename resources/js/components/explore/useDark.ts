import { createSharedComposable, useMutationObserver } from '@vueuse/core';
import type { Ref } from 'vue';
import { ref } from 'vue';

/** Whether the page is dark right now: a workspace's theme and the person's own choice both come down to this class. */
export const useDark = createSharedComposable((): Ref<boolean> => {
    const read = (): boolean =>
        document.documentElement.classList.contains('dark');
    const dark = ref(read());
    useMutationObserver(document.documentElement, () => (dark.value = read()), {
        attributes: true,
        attributeFilter: ['class'],
    });

    return dark;
});
