export type CodeCopyLabels = { copy: string; copied: string };

// Lucide's Copy and Check, the icons of the "Copy answer" action under an answer.
const COPY_ICON =
    '<svg class="mi-copy" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>';
const DONE_ICON =
    '<svg class="mi-pop" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';

const ELEMENT = 1;
const TEXT = 3;
// The blocks marked puts a fenced block in, with the only attribute it gives them.
const CONTAINERS = new Map<string, string[]>([
    ['LI', []],
    ['UL', []],
    ['OL', ['start']],
    ['BLOCKQUOTE', []],
]);
// Characters that draw nothing, reorder what is drawn or break a line only on
// screen (bidi, zero width, fillers, variation selectors, escape, carriage
// return, line and paragraph separators): a copy would not match the block.
const INVISIBLE =
    /\p{Cf}|\p{Default_Ignorable_Code_Point}|\p{Zl}|\p{Zp}|(?![\t\n])\p{Cc}/u;
// Characters that look like a space or nothing but copy as something else:
// spaces other than the plain one (a shell doesn't split on them), the
// blank braille cell, private use and unassigned characters (blank or a box
// in most fonts), the object replacement character and U+FFFF, and three or
// more marks in a row, which can draw over their neighbours.
const LOOKALIKE = /(?! )\p{Zs}|\u2800|\p{Co}|\p{Cn}|[\uFFFC\uFFFF]|\p{M}{3,}/u;
// Right-to-left letters (the ranges Unicode gives a right-to-left direction
// by default): next to them, digits and punctuation are drawn in another
// order than they are copied, without any control character.
const RIGHT_TO_LEFT =
    /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFF\u{10800}-\u{10FFF}\u{1E800}-\u{1EFFF}]/u;
// The widest run of spaces or tabs a line may have before its text, and
// between two words, in columns (a tab counts as 4, the block's tab size).
// A wider run could push the rest of a line out of sight, so the block would
// show one command and copy two.
const MAX_INDENT = 64;
const MAX_GAP = 16;

function columns(blanks: string): number {
    let width = 0;
    for (const char of blanks) width += char === '\t' ? 4 : 1;
    return width;
}

/** Whether a line of `text` has a run of blanks wide enough to hide what follows. */
export function hasWideGap(text: string): boolean {
    for (const line of text.split('\n')) {
        const indent = /^[ \t]*/.exec(line)?.[0] ?? '';
        if (indent.length === line.length) continue;
        if (columns(indent) > MAX_INDENT) return true;
        // A whole run before text. Starting only where a run starts keeps a
        // long run of trailing blanks from being scanned again at each blank.
        for (const [gap] of line
            .slice(indent.length)
            .matchAll(/(?<![ \t])[ \t]+(?=\S)/g))
            if (columns(gap) > MAX_GAP) return true;
    }

    return false;
}

/**
 * The text of a code block, only when it is what a fenced block renders to:
 * a <pre> with no attributes that holds one <code> with no attributes (an
 * answer keeps no class, so not even the language one), whose children are
 * all text. Anything else (raw HTML from the model, a hidden span, an element
 * inside) could show one thing and copy another, so it gets no button and
 * copies nothing.
 */
export function fencedCode(pre: Element): string | null {
    const code = pre.firstChild as Element | null;
    if (
        pre.tagName !== 'PRE' ||
        pre.attributes.length > 0 ||
        pre.childNodes.length !== 1 ||
        code?.nodeType !== ELEMENT ||
        code.tagName !== 'CODE' ||
        code.attributes.length > 0
    )
        return null;

    let text = '';
    for (const node of Array.from(code.childNodes)) {
        if (node.nodeType !== TEXT) return null;
        text += node.nodeValue ?? '';
    }

    return INVISIBLE.test(text) ||
        LOOKALIKE.test(text) ||
        RIGHT_TO_LEFT.test(text) ||
        hasWideGap(text)
        ? null
        : text;
}

/** Whether `node` and its parents up to `root` are plain lists and quotes, as marked writes them. */
function inPlainBlocks(node: Node | null, root: Node): boolean {
    for (let at = node; at !== root; at = at.parentNode) {
        if (at?.nodeType !== ELEMENT) return false;
        const allowed = CONTAINERS.get((at as Element).tagName);
        if (
            !allowed ||
            Array.from((at as Element).attributes).some(
                (attr) => !allowed.includes(attr.name),
            )
        )
            return false;
    }

    return true;
}

/**
 * Puts a copy button under every fenced code block of a sanitised answer.
 * It works on the nodes DOMPurify returned, never on an HTML string, and the
 * buttons are made here, after DOMPurify, so they are ours and not the
 * model's. `scope` keeps ids unique between answers.
 */
export function addCopyButtons(
    root: DocumentFragment | Element,
    scope: string,
    labels: CodeCopyLabels,
): void {
    let n = 0;

    for (const pre of Array.from(root.querySelectorAll('pre'))) {
        if (fencedCode(pre) === null || !inPlainBlocks(pre.parentNode, root))
            continue;
        const block = pre.ownerDocument.createElement('div');
        const button = pre.ownerDocument.createElement('button');
        block.className = 'code-block';
        button.type = 'button';
        button.className = 'code-copy';
        button.setAttribute('data-code-copy', `${scope}:${n++}`);
        showCopied(button, false, labels);
        pre.replaceWith(block);
        block.append(pre, button);
    }
}

const shown = new WeakMap<
    Element,
    { text: string; scope: string; label: string }
>();

/**
 * Shows an answer in `el`: `render` turns the markdown into sanitised nodes,
 * the copy buttons are added to those nodes, and the nodes go in as they are.
 * Returns false when `el` already shows this answer, so it is not rendered
 * again and keeps focus, selection and scroll.
 */
export function showAnswer(
    el: Element,
    text: string,
    scope: string,
    labels: CodeCopyLabels,
    render: (markdown: string) => DocumentFragment,
): boolean {
    const last = shown.get(el);
    if (
        last?.text === text &&
        last.scope === scope &&
        last.label === labels.copy
    )
        return false;

    const answer = render(text);
    addCopyButtons(answer, scope, labels);
    el.replaceChildren(answer);
    shown.set(el, { text, scope, label: labels.copy });

    return true;
}

/**
 * Shows or clears the copied state on a button in place. The answer's HTML is
 * not rendered again, so the button keeps its keyboard focus.
 */
export function showCopied(
    button: Element,
    copied: boolean,
    labels: CodeCopyLabels,
): void {
    const label = copied ? labels.copied : labels.copy;

    if (copied) button.setAttribute('data-copied', '');
    else button.removeAttribute('data-copied');
    button.setAttribute('aria-label', label);
    button.setAttribute('title', label);
    button.innerHTML = copied ? DONE_ICON : COPY_ICON;
}

/**
 * The block's text as written: no markup, and without the newline that ends
 * a fence or any blank lines before it, so a paste in a terminal does not run
 * the last line at once.
 */
export function rawCode(text: string): string {
    // A loop from the end: a regex for this scans the newlines again from each one.
    let cut = text.length;
    for (let at = text.length - 1; at >= 0; at--) {
        const char = text[at];
        if (char === '\n' || (char === '\r' && text[at + 1] === '\n')) cut = at;
        else if (char !== ' ' && char !== '\t') break;
    }

    return text.slice(0, cut);
}

type CodeCopierOptions = {
    /** Puts text on the clipboard; rejects when the browser refuses. */
    write: (text: string) => Promise<void>;
    labels: () => CodeCopyLabels;
    /** How long a button shows "Copied", in milliseconds. */
    delay?: number;
    schedule?: (run: () => void, delay: number) => unknown;
    cancel?: (timer: unknown) => void;
};

/**
 * What happens when a copy button under a code block is clicked. The state is
 * kept here and set on the button itself, never in the answer's HTML: a new
 * string would replace the whole answer and drop the keyboard focus, the
 * selection and the block's scroll position.
 */
export function createCodeCopier(options: CodeCopierOptions) {
    const delay = options.delay ?? 2000;
    const schedule =
        options.schedule ?? ((run, ms) => setTimeout(run, ms) as unknown);
    const cancel =
        options.cancel ??
        ((timer) => clearTimeout(timer as ReturnType<typeof setTimeout>));
    let current: { id: string; root: Element } | null = null;
    let timer: unknown;

    function button(): Element | null {
        return (
            current?.root.querySelector(
                `button[data-code-copy="${current.id}"]`,
            ) ?? null
        );
    }

    function clear(): void {
        cancel(timer);
        const el = button();
        if (el) showCopied(el, false, options.labels());
        current = null;
    }

    /** Copies the block above `clicked`; resolves to whether it was copied. */
    async function copy(clicked: Element): Promise<boolean> {
        const pre = clicked.previousElementSibling;
        const block = clicked.parentElement;
        const root = clicked.closest('.assistant-prose');
        const id = clicked.getAttribute('data-code-copy');
        // Read from the block itself at click time, and checked again.
        const text = pre ? fencedCode(pre) : null;
        if (
            text === null ||
            !root ||
            !id ||
            block?.className !== 'code-block' ||
            block.children.length !== 2 ||
            !inPlainBlocks(block.parentNode, root)
        )
            return false;
        try {
            await options.write(rawCode(text));
        } catch {
            return false;
        }
        clear();
        current = { id, root };
        showCopied(clicked, true, options.labels());
        timer = schedule(clear, delay);
        return true;
    }

    /** A streaming answer is rendered again with every chunk: put the state back. */
    function restore(): void {
        const el = button();
        if (el && !el.hasAttribute('data-copied'))
            showCopied(el, true, options.labels());
    }

    return { copy, clear, restore, dispose: () => cancel(timer) };
}
