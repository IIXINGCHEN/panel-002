import { onBeforeUnmount, onMounted, onUpdated } from 'vue';
import type { Ref } from 'vue';

/**
 * On a phone the new dashboard draws each table row as a short card (app.css, `.dash-table`), with
 * every cell under the name of its column. Cells don't know their column, so this gives each one
 * its header's text as `data-label`, and keeps doing so as rows come and go.
 */
const PLACEHOLDERS = new Set(['–', '—', '-']);

export function useTableLabels(
    table: Readonly<Ref<HTMLTableElement | null>>,
): void {
    let observer: MutationObserver | null = null;

    function labelCells(): void {
        const el = table.value;
        if (!el) return;

        const names = [
            ...el.querySelectorAll(':scope > thead > tr > th'),
        ].flatMap((th) => {
            const span = Math.max(1, (th as HTMLTableCellElement).colSpan);
            const name = (th.textContent ?? '').trim();

            return Array.from({ length: span }, () => name);
        });
        if (names.length === 0) return;

        for (const row of el.querySelectorAll(':scope > tbody > tr')) {
            let column = 0;
            for (const cell of (row as HTMLTableRowElement).cells) {
                const text = (cell.textContent ?? '').trim();
                // A cell of only buttons (a row's menu) needs no name over it, and one that only
                // says "–" is left off the card.
                const name = text === '' ? '' : (names[column] ?? '');
                const blank =
                    PLACEHOLDERS.has(text) &&
                    !cell.querySelector('a, button, input, select, textarea');
                if (cell.dataset.label !== name) cell.dataset.label = name;
                if (blank !== 'blank' in cell.dataset) {
                    if (blank) cell.dataset.blank = '';
                    else delete cell.dataset.blank;
                }
                column += Math.max(1, cell.colSpan);
            }
        }
    }

    onMounted(() => {
        labelCells();
        if (table.value && typeof MutationObserver !== 'undefined') {
            observer = new MutationObserver(labelCells);
            observer.observe(table.value, { childList: true, subtree: true });
        }
    });
    onUpdated(labelCells);
    onBeforeUnmount(() => observer?.disconnect());
}
