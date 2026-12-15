import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { ComputedRef } from 'vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

/**
 * Whether the new dashboard's phone layout is on for this person (SERVEROS_MOBILE). Its parts
 * still only show below 768px, by CSS, so a wide window keeps the sidebar.
 */
export function useMobileLayout(): ComputedRef<boolean> {
    const page = usePage();
    const { isNew } = useDashboardDesign();

    return computed(() => isNew.value && page.props.mobileLayout === true);
}
