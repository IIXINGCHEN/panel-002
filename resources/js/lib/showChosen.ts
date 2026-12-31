/** Scrolls a row that's wider than the screen sideways, so the tab or pill that's on is in view. */
export function showChosen(row: HTMLElement | null): void {
    const chosen = row?.querySelector(
        '[aria-current="page"], [aria-checked="true"]',
    );
    if (!row || !chosen || row.scrollWidth <= row.clientWidth) return;
    const [outer, inner] = [
        row.getBoundingClientRect(),
        chosen.getBoundingClientRect(),
    ];
    row.scrollLeft += inner.left - outer.left - (outer.width - inner.width) / 2;
}
