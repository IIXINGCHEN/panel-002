import { router } from '@inertiajs/vue3';
import { loadInBackground } from '@/lib/backgroundLoad';
import { resolvePanelPage } from '@/lib/pages';

// The new dashboard fetches the main pages while you're reading the first one, so opening
// them from the sidebar is instant: their data (kept fresh for 30 seconds, then shown while
// it refreshes for up to 5 minutes) and their code. One at a time, only when the browser is
// idle, and not at all on a metered connection.

const PAGES = [
    'workspace/Home',
    'workspace/Projects',
    'workspace/Machines',
    'workspace/Services',
    'workspace/Updates',
    'workspace/Backups',
    'workspace/Deployments',
    'workspace/Workflows',
    'workspace/Monitors',
    'workspace/Logs',
    'workspace/Activity',
];

let warmed = false;

export function warmPages(hrefs: string[]): void {
    if (warmed) {
        return;
    }

    // Data first: it's what a click waits on most. Then the pages' code.
    warmed = loadInBackground([
        ...hrefs
            .filter(
                (href) =>
                    new URL(href, location.href).pathname !== location.pathname,
            )
            .map(
                (href) => () =>
                    router.prefetch(
                        href,
                        { method: 'get' },
                        { cacheFor: ['30s', '5m'] },
                    ),
            ),
        ...PAGES.map(
            (name) => () => void resolvePanelPage(name).catch(() => {}),
        ),
    ]);
}
