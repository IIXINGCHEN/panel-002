import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';

/** Makes a dashboard from a ready-made one and opens it. `making` is the one being copied. */
export function useTemplate() {
    const making = ref<string | null>(null);

    function make(key: string): void {
        if (making.value) return;
        making.value = key;
        router.post(
            workspacePath('/monitors/dashboards'),
            { template: key },
            {
                onError: (errors) =>
                    toast.error(Object.values(errors)[0] ?? ''),
                onFinish: () => (making.value = null),
            },
        );
    }

    return { making, make };
}
