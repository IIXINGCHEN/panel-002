export const BRIDGE_ID = 'workspace-theme-bridge';
export const STYLE_ID = 'workspace-theme';

/**
 * The newer dashboard shell reads --dash-* tokens. Themes set --ds-* colours,
 * so map the ones this theme sets. The mapping comes from ThemeBridge::MAP so
 * the server and the live preview use the same single copy.
 */
export function themeBridgeCss(
    css: string | null,
    map: Record<string, string> | null | undefined,
): string {
    if (!css || !map) return '';

    const lines: string[] = [];
    for (const [token, value] of Object.entries(map)) {
        const variables = value.match(/--ds-[a-z-]+/g);
        if (!variables) continue;
        const sets = new RegExp(
            `(^|[^a-z0-9-])(?:${variables.join('|')})\\s*:`,
            'i',
        );
        if (!sets.test(css)) continue;
        lines.push(`    --dash-${token}: ${value};`);
    }

    return lines.length === 0 ? '' : `:root {\n${lines.join('\n')}\n}`;
}

/** Keeps the bridge and the workspace theme styles in the right order. */
export function applyThemeStyles(
    document: Document,
    css: string | null,
    bridge: string,
): void {
    const style = document.getElementById(STYLE_ID);
    const bridgeElement = document.getElementById(BRIDGE_ID);

    if (!css) {
        style?.remove();
        bridgeElement?.remove();
        return;
    }

    const styleElement = style ?? document.createElement('style');
    if (!style) {
        styleElement.id = STYLE_ID;
    }
    if (styleElement.textContent !== css) {
        styleElement.textContent = css;
    }

    let bridgeStyle: HTMLElement | null = null;
    if (bridge !== '') {
        bridgeStyle = bridgeElement ?? document.createElement('style');
        if (!bridgeElement) {
            bridgeStyle.id = BRIDGE_ID;
        }
        if (bridgeStyle.textContent !== bridge) {
            bridgeStyle.textContent = bridge;
        }
    } else {
        bridgeElement?.remove();
    }

    // Last in <head>, with the bridge just before it, so the theme wins over
    // stylesheets Vite adds later and its @import rules stay first in their sheet.
    if (styleElement !== document.head.lastElementChild) {
        document.head.append(styleElement);
    }
    if (
        bridgeStyle !== null &&
        bridgeStyle.nextElementSibling !== styleElement
    ) {
        document.head.insertBefore(bridgeStyle, styleElement);
    }
}
