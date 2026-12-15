import type { SimpleIcon } from 'simple-icons';

// Logos for apps Simple Icons doesn't have, in its shape (a 24 by 24 path and a brand colour), so they
// go wherever a Simple Icons logo does: TemplateIcon.vue for the app catalog, serviceBrand.ts for
// services found on a machine. serveros.com's /apps uses the same paths (public/data/app-icons.json
// in serveroshq/site), so add a new one there too.

const icon = (
    title: string,
    slug: string,
    hex: string,
    path: string,
    source: string,
): SimpleIcon => ({
    title,
    slug,
    hex,
    path,
    source,
    svg: `<svg role="img" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><title>${title}</title><path d="${path}"/></svg>`,
});

/** ChainOS's mark, from chainos.run/favicon.svg, scaled from its 256 grid to 24. */
export const siChainos = icon(
    'ChainOS',
    'chainos',
    '181818',
    'M 12 12 C 18.627 12 24 17.373 24 24 L 14.239 24 C 14.045 20.654 11.27 18 7.875 18 C 4.48 18 1.705 20.654 1.511 24 L 0 24 C 0 17.373 5.373 12 12 12 Z M 9.761 0 C 9.955 3.346 12.73 6 16.125 6 C 19.52 6 22.295 3.346 22.489 0 L 24 0 C 24 6.627 18.627 12 12 12 C 5.373 12 0 6.627 0 0 Z',
    'https://www.chainos.run',
);
