import type { DefineComponent } from 'vue';
import { loadInBackground } from '@/lib/backgroundLoad';

type PageModule = { default: DefineComponent };
type PageLoader = () => Promise<PageModule>;

const own = import.meta.glob<PageModule>('../pages/**/*.vue');

const fromPackages = import.meta.glob<PageModule>(
    '../../../vendor/serveroshq/*/resources/js/pages/**/*.vue',
);

const PACKAGE_PAGE = /\/resources\/js\/pages\/(.+)\.vue$/;

const pages: Record<string, PageLoader> = {};

for (const [path, load] of Object.entries(fromPackages)) {
    const name = PACKAGE_PAGE.exec(path)?.[1];

    if (name) {
        pages[name] = load;
    }
}

for (const [path, load] of Object.entries(own)) {
    pages[path.slice('../pages/'.length, -'.vue'.length)] = load;
}

const preloaded = new Set<string>();

const WORKSPACE_CORE_PAGES = [
    'workspace/Home',
    'workspace/Projects',
    'workspace/Machines',
    'workspace/Services',
    'workspace/Monitors',
];

export async function resolvePanelPage(name: string): Promise<DefineComponent> {
    const load = pages[name];

    if (!load) {
        throw new Error(`Page not found: ${name}`);
    }

    preloaded.add(name);

    return (await load()).default;
}

export function preloadPanelPage(name: string): void {
    if (preloaded.has(name)) {
        return;
    }

    const load = pages[name];

    if (!load) {
        return;
    }

    preloaded.add(name);
    void load().catch(() => {
        preloaded.delete(name);
    });
}

let workspacePreloadScheduled = false;

export function preloadWorkspacePages(): void {
    if (workspacePreloadScheduled) {
        return;
    }

    workspacePreloadScheduled = loadInBackground(
        WORKSPACE_CORE_PAGES.map((name) => () => preloadPanelPage(name)),
    );
}
