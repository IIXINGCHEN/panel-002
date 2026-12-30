import { computed, onBeforeUnmount, ref, watch } from 'vue';
import type { ComputedRef } from 'vue';

const GOING = ['queued', 'running'];

/**
 * Whether to show a deploy's steps: while it runs, and for a moment after one that worked while
 * someone watched, with every step ticked. Other jobs, such as a serverless build, have no steps.
 */
export function useDeploySteps(
    job: () => { id: string; kind?: string; state: string } | null,
): ComputedRef<boolean> {
    const justDone = ref<string | null>(null);
    let timer: ReturnType<typeof setTimeout> | undefined;

    watch(
        () => [job()?.id, job()?.state] as const,
        ([id, state], [idBefore, before]) => {
            if (
                id &&
                id === idBefore &&
                state === 'succeeded' &&
                GOING.includes(before ?? '')
            ) {
                clearTimeout(timer);
                justDone.value = id;
                timer = setTimeout(() => (justDone.value = null), 4000);
            }
        },
    );
    onBeforeUnmount(() => clearTimeout(timer));

    return computed(() => {
        const now = job();

        return (
            !!now &&
            ['deploy', 'rollback'].includes(now.kind ?? 'deploy') &&
            (GOING.includes(now.state) || justDone.value === now.id)
        );
    });
}
