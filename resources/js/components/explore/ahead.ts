import { router } from '@inertiajs/vue3';

let timer: ReturnType<typeof setTimeout> | undefined;

/** Fetches a row's page once the pointer has settled on it, so opening it doesn't wait. */
export function ahead(href: string): void {
    clearTimeout(timer);
    timer = setTimeout(
        () =>
            router.prefetch(
                href,
                { method: 'get' },
                { cacheFor: ['5s', '1m'] },
            ),
        70,
    );
}

export function notAhead(): void {
    clearTimeout(timer);
}
