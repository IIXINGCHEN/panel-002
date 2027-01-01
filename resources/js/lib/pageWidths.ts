/** The widths `sm:` to `2xl:` stand for, in rem. */
export const PAGE_WIDTHS = {
    sm: 40,
    md: 48,
    lg: 64,
    xl: 80,
    '2xl': 96,
} as const;

export type PageWidth = keyof typeof PAGE_WIDTHS;

/** From `lg` on the sidebar sits beside the page, and this much of the window is its. */
const SIDEBAR = 248;

/** The widths a page this wide falls short of, with a panel beside it. */
export function widthsNotReached(page: number): PageWidth[] {
    return (Object.keys(PAGE_WIDTHS) as PageWidth[]).filter((name) => {
        const needed = PAGE_WIDTHS[name] * 16;

        return (
            page < (name === 'sm' || name === 'md' ? needed : needed - SIDEBAR)
        );
    });
}
