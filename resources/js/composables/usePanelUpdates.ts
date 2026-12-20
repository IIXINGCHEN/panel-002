import { trans } from 'laravel-vue-i18n';
import { router, usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';
import { suspectRestart } from '@/composables/usePanelRestart';
import { isAwayStatus } from '@/lib/panelHealth';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';

const EVERY = 60_000;

export function usePanelUpdates(): void {
    const page = usePage();
    let timer: ReturnType<typeof setInterval> | undefined;
    let offered = false;

    async function check(): Promise<void> {
        if (offered || document.hidden || !page.version) return;
        try {
            const response = await fetch(workspacePath('/panel-version'), {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (!response.ok) {
                if (isAwayStatus(response.status)) suspectRestart();

                return;
            }
            const { version } = (await response.json()) as {
                version?: string | null;
            };
            if (!version || version === page.version) return;
        } catch {
            suspectRestart();

            return;
        }

        offer();
    }

    function offer(): void {
        if (offered) return;
        offered = true;
        clearInterval(timer);
        toast.info(trans('ServerOS has been updated'), {
            description: trans('Reload to get the newest version.'),
            duration: Infinity,
            action: {
                label: trans('Reload'),
                onClick: () => window.location.reload(),
            },
        });
    }

    function onVisible(): void {
        if (!document.hidden) void check();
    }

    let stopListening: (() => void) | undefined;

    onMounted(() => {
        timer = setInterval(() => void check(), EVERY);
        document.addEventListener('visibilitychange', onVisible);
        stopListening = router.on('location', (event) => {
            if (event.detail.versionChange) offer();
        });
    });

    onBeforeUnmount(() => {
        stopListening?.();
        clearInterval(timer);
        document.removeEventListener('visibilitychange', onVisible);
    });
}
