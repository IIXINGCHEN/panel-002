import { onBeforeUnmount, onMounted } from 'vue';
import type { Ref } from 'vue';

export type Column = {
    width: number;
    /** Its text is shortened before any column goes. */
    shrinks?: boolean;
    /** Has buttons or switches, or is the row's name, so it never goes. */
    stays?: boolean;
    /** Goes before the others, 1 first. Without it, the last column goes first. */
    drops?: number;
};

/** How narrow the column that shrinks gets before another one goes. */
const FLOOR = 220;

/**
 * What to leave out of a table this much too wide, and how wide that leaves the one that shrinks.
 */
export function fitColumns(
    columns: Column[],
    over: number,
): { off: number[]; short: number | null } {
    if (over <= 0) return { off: [], short: null };

    const shrinks = columns.find((column) => column.shrinks);
    const spare = Math.max(0, (shrinks?.width ?? 0) - FLOOR);
    const order = columns
        .map((column, index) => ({ ...column, index }))
        .filter((column) => !column.shrinks && !column.stays)
        .sort(
            (a, b) =>
                (a.drops ?? Infinity) - (b.drops ?? Infinity) ||
                b.index - a.index,
        );

    const off: number[] = [];
    let need = over;
    for (const column of order) {
        if (need <= spare) break;
        off.push(column.index);
        need -= column.width;
    }

    return {
        off: off.sort((a, b) => a - b),
        short:
            shrinks && need > 0 ? shrinks.width - Math.min(need, spare) : null,
    };
}

const CONTROLS =
    'button, input, select, textarea, a[download], [role="switch"], [role="checkbox"]';

/**
 * Keeps a table inside its frame: where there's no room for every column, long names are shortened
 * first, then the least important columns are left out, so nothing is cut off at the edge and a
 * row's buttons stay in reach. On a phone each row is a card instead (app.css), with everything.
 */
export function useTableFit(
    table: Readonly<Ref<HTMLTableElement | null>>,
): void {
    let sizes: ResizeObserver | null = null;
    let rows: MutationObserver | null = null;
    let room = -1;
    let mode = '';
    /** How wide the columns are with nothing left out, once the table has been too wide. */
    let whole: { columns: Column[]; width: number } | null = null;
    let left: number[] = [];
    let short = -1;

    /** Leaves these columns out. A cell over several of them covers the ones still there. */
    function leaveOut(el: HTMLTableElement): void {
        for (const row of el.querySelectorAll<HTMLTableRowElement>(
            ':scope > :is(thead, tbody) > tr',
        )) {
            let column = 0;
            for (const cell of row.cells) {
                const [was, now] = (cell.dataset.span ?? '').split('/');
                const span =
                    Number(now) === cell.colSpan ? Number(was) : cell.colSpan;
                const gone = left.filter(
                    (i) => i >= column && i < column + span,
                ).length;
                cell.toggleAttribute('data-off', gone === span);
                cell.toggleAttribute(
                    'data-short',
                    span === 1 && column === short,
                );
                if (gone > 0 && gone < span) {
                    cell.colSpan = span - gone;
                    cell.dataset.span = `${span}/${span - gone}`;
                } else if (cell.dataset.span) {
                    cell.colSpan = span;
                    delete cell.dataset.span;
                }
                column += span;
            }
        }
    }

    function measure(el: HTMLTableElement): Column[] {
        const heads = [
            ...el.querySelectorAll<HTMLTableCellElement>(
                ':scope > thead > tr:last-child > th',
            ),
        ];
        const acts = new Set<number>();
        for (const row of el.querySelectorAll<HTMLTableRowElement>(
            ':scope > tbody > tr',
        )) {
            if (row.cells.length !== heads.length) continue;
            [...row.cells].forEach((cell, index) => {
                if (!acts.has(index) && cell.querySelector(CONTROLS)) {
                    acts.add(index);
                }
            });
        }

        // Most tables stretch their last column, and the name is what there's the most to shorten of.
        const marked = heads.findIndex((head) => 'shrinks' in head.dataset);

        return heads.map((head, index) => ({
            width: head.offsetWidth,
            shrinks: index === Math.max(0, marked),
            stays: index === 0 || acts.has(index),
            drops: head.dataset.drops ? Number(head.dataset.drops) : undefined,
        }));
    }

    function show(
        el: HTMLTableElement,
        found: { off: number[]; short: number | null },
        columns: Column[],
        fresh: boolean,
    ): void {
        const shortened =
            found.short === null ? -1 : columns.findIndex((c) => c.shrinks);
        if (fresh || shortened !== short || found.off.join() !== left.join()) {
            left = found.off;
            short = shortened;
            leaveOut(el);
        }
        if (found.short === null) el.style.removeProperty('--table-short');
        else {
            el.style.setProperty(
                '--table-short',
                `${Math.floor(found.short) - 1}px`,
            );
        }
    }

    /** `changed` when the rows did, so the columns need measuring again. */
    function fit(changed: boolean): void {
        const el = table.value;
        const frame = el?.parentElement;
        if (!el || !frame || frame.clientWidth === 0) return;

        const same = frame.clientWidth === room;
        const before = left.length;
        room = frame.clientWidth;
        mode = getComputedStyle(el).display;

        const cards = mode !== 'table';
        if (cards || changed || !whole) {
            whole = null;
            if (changed || left.length > 0 || short >= 0) {
                show(el, { off: [], short: null }, [], changed);
            }
            if (cards || el.offsetWidth <= room) return;
            whole = { columns: measure(el), width: el.offsetWidth };
        }

        let found = fitColumns(whole.columns, whole.width - room);
        // Figures that change by a digit mustn't bring a column back and take it away again.
        if (changed && same && found.off.length < before) {
            found = fitColumns(whole.columns, whole.width - room + 24);
        }
        show(el, found, whole.columns, false);
    }

    onMounted(() => {
        const el = table.value;
        if (!el?.parentElement || typeof ResizeObserver === 'undefined') return;

        sizes = new ResizeObserver(() => {
            const wide = el.parentElement?.clientWidth ?? 0;
            const grown = wide === room && el.offsetWidth > wide;
            if (
                wide !== room ||
                grown ||
                getComputedStyle(el).display !== mode
            ) {
                fit(grown);
            }
        });
        sizes.observe(el.parentElement);
        // The frame can be the new size a moment before the cards turn back into a table.
        sizes.observe(el);
        rows = new MutationObserver((changes) => {
            // What changes inside a cell shows in the table's size, if it makes a difference.
            if (
                changes.some(
                    ({ target }) =>
                        /^(TABLE|THEAD|TBODY|TR)$/.test(target.nodeName) ||
                        (target as Element).closest('thead'),
                )
            ) {
                fit(true);
            }
        });
        rows.observe(el, { childList: true, subtree: true });
        void document.fonts?.ready.then(() => fit(true));
    });
    onBeforeUnmount(() => {
        sizes?.disconnect();
        rows?.disconnect();
    });
}
