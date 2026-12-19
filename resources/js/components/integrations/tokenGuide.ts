import type { TokenGuide } from '@/components/integrations/integrations';

export type TokenVariant = TokenGuide['variants'][string];

/**
 * The variant for the extras ticked. The server builds one per mix, keyed by
 * the ticked extras in the order of guide.extras, joined with a comma.
 */
export function variantFor(
    guide: TokenGuide,
    ticked: string[],
): TokenVariant | undefined {
    return guide.variants[
        guide.extras
            .filter((extra) => ticked.includes(extra.key))
            .map((extra) => extra.key)
            .join(',')
    ];
}

/** Where the "Create token" button goes. */
export function openLinkOf(variant: TokenVariant): string {
    return variant.link;
}

/** What "Copy prompt" puts on the clipboard. It ends with a new line, like a typed one. */
export function promptOf(variant: TokenVariant): string {
    return variant.prompt + '\n';
}

/**
 * Copies the prompt. False when the browser won't (it blocks the clipboard,
 * or the panel runs on plain http), so the prompt can be shown to select.
 */
export async function copyPrompt(
    variant: TokenVariant,
    write: (text: string) => Promise<void>,
): Promise<boolean> {
    try {
        await write(promptOf(variant));

        return true;
    } catch {
        return false;
    }
}
