import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { getStoredAppearance, updateTheme } from '@/composables/useAppearance';
import { applyThemeStyles, themeBridgeCss } from './themeBridge';

export type WorkspaceTheme = {
    css: string | null;
    bridgeMap?: Record<string, string>;
    draft: boolean;
    published: boolean;
    off: boolean;
    settingsUrl: string;
};

let pageCss: string | null = null;
let bridgeMap: Record<string, string> = {};

/** CSS being typed in Settings › Theme, shown before it's saved. */
export const themePreview = ref<string | null>(null);

/** The mode a theme is made for, when it sets --theme-appearance. */
export function forcedAppearance(css: string | null): 'dark' | 'light' | null {
    const match = css?.match(/--theme-appearance\s*:\s*(dark|light)\b/i);
    return match ? (match[1].toLowerCase() as 'dark' | 'light') : null;
}

/** The same as ThemeCss::withoutComments() in PHP. */
export function withoutComments(css: string): string {
    let before: string;
    do {
        before = css;
        css = css.replace(/\/\*[\s\S]*?(\*\/|$)/g, '');
    } while (css !== before);

    return css;
}

function applyAppearance(css: string | null): void {
    const forced = forcedAppearance(css);
    const root = document.documentElement;
    if ((root.dataset.themeAppearance ?? null) === forced) return;
    if (forced) root.dataset.themeAppearance = forced;
    else delete root.dataset.themeAppearance;
    updateTheme(getStoredAppearance() || 'system');
}

function apply(): void {
    if (typeof document === 'undefined') return;
    const css =
        themePreview.value === null
            ? pageCss
            : withoutComments(themePreview.value);
    applyAppearance(css);
    applyThemeStyles(document, css, themeBridgeCss(css, bridgeMap));
}

function fromPage(props: Record<string, unknown>): void {
    const theme = props.workspaceTheme as WorkspaceTheme | null | undefined;
    pageCss = theme && !theme.off ? theme.css : null;
    bridgeMap = theme?.bridgeMap ?? {};
    apply();
}

export function setThemePreview(css: string | null): void {
    themePreview.value = css;
    apply();
}

/** Keeps the workspace's custom CSS in step with the page, so it applies on dashboard pages and nowhere else. */
export function initializeWorkspaceTheme(
    initial: Record<string, unknown>,
): void {
    fromPage(initial);
    router.on('navigate', (event) => fromPage(event.detail.page.props));
    router.on('success', (event) => fromPage(event.detail.page.props));
}
