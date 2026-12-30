import { router, usePage } from '@inertiajs/vue3';
import type { ComputedRef } from 'vue';
import { computed, ref } from 'vue';
import { trans } from 'laravel-vue-i18n';
import { toast } from '@/lib/toast';
import { update } from '@/routes/dashboard-design';

/**
 * The new dashboard; Classic, the one before the new brand, which is a build of its own (App\Support\ClassicDashboard);
 * or the original from before ServerOS 4, which older accounts keep until they switch.
 */
export type DashboardDesign = 'new' | 'classic' | 'original';

const pending = ref<DashboardDesign | null>(null);

export function useDashboardDesign(): {
    design: ComputedRef<DashboardDesign>;
    isNew: ComputedRef<boolean>;
    setDesign: (value: DashboardDesign) => void;
} {
    const page = usePage();

    const design = computed<DashboardDesign>(
        () =>
            pending.value ??
            page.props.auth?.user?.dashboard_design ??
            'original',
    );
    // Someone on Classic only gets this build for a page theirs doesn't have, drawn as the new one.
    const isNew = computed(() => design.value !== 'original');

    function setDesign(value: DashboardDesign): void {
        if (value === design.value) {
            return;
        }

        const previous = design.value;

        pending.value = value;
        router.put(
            update.url(),
            { design: value },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () =>
                    toast.success(
                        value === 'new'
                            ? trans('You’re on the new dashboard')
                            : trans('You’re back on the classic dashboard'),
                        {
                            action: {
                                label: trans('Undo'),
                                onClick: () => setDesign(previous),
                            },
                        },
                    ),
                onError: () =>
                    toast.error(trans('Couldn’t change the dashboard')),
                onFinish: () => (pending.value = null),
            },
        );
    }

    return { design, isNew, setDesign };
}
