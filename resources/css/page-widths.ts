import plugin from 'tailwindcss/plugin';
import { PAGE_WIDTHS } from '../js/lib/pageWidths';

const widths = Object.fromEntries(
    Object.entries(PAGE_WIDTHS).map(([name, rem]) => [name, `${rem}rem`]),
);

/**
 * `lg:` and the others go by the room the page has, not only by the window's. Ask AI opens beside
 * the page and takes some of it, and usePageWidth.ts then marks the page with `under-lg`. Dialogs
 * and menus open outside the page, so they still go by the window. So does `window-lg:`, for what
 * goes with the sidebar or the tab bar and not with the page's room.
 */
export default plugin((tailwind) => {
    for (const [name, width] of Object.entries(widths)) {
        tailwind.addVariant(
            name,
            `@media (width >= ${width}) { &:where(:not(.under-${name} *)) }`,
        );
        tailwind.addVariant(`window-${name}`, `@media (width >= ${width})`);
        tailwind.addVariant(`max-window-${name}`, `@media (width < ${width})`);
    }

    tailwind.matchVariant(
        'max',
        (width) => {
            const name = Object.keys(widths).find((n) => widths[n] === width);

            return name
                ? [`@media (width < ${width})`, `&:where(.under-${name} *)`]
                : `@media (width < ${width})`;
        },
        { values: widths },
    );
});
