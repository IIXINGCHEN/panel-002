import { router } from '@inertiajs/vue3';

// Settings › Profile › Blur IP addresses: every IP address on screen is blurred, for
// screenshots, streams and screen shares. Nothing on a page has to opt in. Text is
// blurred with a CSS highlight (::highlight(blurred-ip) in app.css), which never
// touches the DOM Vue renders; inputs holding an IP get a data attribute and blur until
// you click into them. Copying still copies the real address.

const OCTET = '(?:25[0-5]|2[0-4]\\d|1\\d\\d|[1-9]?\\d)';
const IPV4 = `${OCTET}(?:\\.${OCTET}){3}`;
const HEX = '[0-9a-fA-F]{1,4}';
// Written out in full, or shortened with "::". Times (12:30:45), MAC addresses and
// Class::method don't match.
const IPV6 = [
    `(?:${HEX}:){7}${HEX}`,
    `${HEX}(?::${HEX}){0,6}::(?:${HEX}(?::${HEX}){0,6})?`,
    `::${HEX}(?::${HEX}){0,6}`,
].join('|');
const PATTERN = new RegExp(
    `(?<!\\w|\\d\\.)${IPV4}(?!\\w|\\.\\d)|(?<![\\w:.])(?:${IPV6})(?![\\w:.])`,
    'g',
);

/** Addresses that say nothing about anyone's servers, so they stay readable. */
const HARMLESS = /^(?:0\.0\.0\.0|127\.\d+\.\d+\.\d+|::1)$/;

/** Where the IP addresses are in a piece of text, as [start, end) offsets. */
export function findIps(text: string): [number, number][] {
    if (text.length < 3) return [];

    const found: [number, number][] = [];
    for (const match of text.matchAll(PATTERN)) {
        if (HARMLESS.test(match[0])) continue;
        const start = match.index;
        found.push([start, start + match[0].length]);
    }

    return found;
}

const HIGHLIGHT = 'blurred-ip';
const FIELD = 'data-blur-ip';
const SKIP = new Set(['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEXTAREA', 'TEMPLATE']);

let on = false;
let observer: MutationObserver | null = null;
let highlight: Highlight | null = null;
const ranges = new Map<Text, Range[]>();

function forget(node: Text): void {
    const list = ranges.get(node);
    if (!list) return;
    for (const range of list) highlight?.delete(range);
    ranges.delete(node);
}

function scanText(node: Text): void {
    forget(node);
    if (!highlight || !node.isConnected) return;
    const parent = node.parentElement;
    if (!parent || SKIP.has(parent.tagName)) return;

    const found = findIps(node.data);
    if (found.length === 0) return;

    const list = found.map(([start, end]) => {
        const range = document.createRange();
        range.setStart(node, start);
        range.setEnd(node, end);
        highlight?.add(range);

        return range;
    });
    ranges.set(node, list);
}

function markField(field: HTMLInputElement | HTMLTextAreaElement): void {
    if (on && findIps(field.value).length > 0) field.setAttribute(FIELD, '');
    else field.removeAttribute(FIELD);
}

function scan(root: Node): void {
    if (root instanceof Text) {
        scanText(root);
        return;
    }
    if (!(root instanceof Element) || SKIP.has(root.tagName)) {
        if (root instanceof HTMLTextAreaElement) markField(root);
        return;
    }

    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        scanText(node as Text);
    }
    if (root instanceof HTMLInputElement) markField(root);
    root.querySelectorAll<HTMLInputElement | HTMLTextAreaElement>(
        'input, textarea',
    ).forEach(markField);
}

// Synchronous, so a new IP is blurred before the browser paints it even once.
function onMutations(mutations: MutationRecord[]): void {
    for (const [node] of ranges) {
        if (!node.isConnected) forget(node);
    }
    for (const mutation of mutations) {
        if (mutation.type === 'characterData') scan(mutation.target);
        else mutation.addedNodes.forEach(scan);
    }
}

function onInput(event: Event): void {
    const target = event.target;
    if (
        target instanceof HTMLInputElement ||
        target instanceof HTMLTextAreaElement
    ) {
        markField(target);
    }
}

function enable(): void {
    if (on) return;
    on = true;
    document.documentElement.setAttribute('data-blur-ips', '');
    if (typeof CSS !== 'undefined' && 'highlights' in CSS) {
        highlight = new Highlight();
        CSS.highlights.set(HIGHLIGHT, highlight);
    }
    scan(document.body);
    observer = new MutationObserver(onMutations);
    observer.observe(document.body, {
        subtree: true,
        childList: true,
        characterData: true,
    });
    document.addEventListener('input', onInput, true);
}

function disable(): void {
    if (!on) return;
    on = false;
    observer?.disconnect();
    observer = null;
    document.removeEventListener('input', onInput, true);
    if (highlight) CSS.highlights.delete(HIGHLIGHT);
    highlight = null;
    ranges.clear();
    document
        .querySelectorAll(`[${FIELD}]`)
        .forEach((field) => field.removeAttribute(FIELD));
    document.documentElement.removeAttribute('data-blur-ips');
}

/** Turns blurring on or off straight away, before the setting has saved. */
export function setBlurIps(blur: boolean): void {
    if (typeof document === 'undefined') return;
    if (blur) enable();
    else disable();
}

function fromPage(props: Record<string, unknown>): void {
    const user = (props.auth as { user?: { blur_ips?: boolean } } | undefined)
        ?.user;
    setBlurIps(user?.blur_ips === true);
}

/** Keeps blurring in step with the signed-in person's setting, page to page. */
export function initializeBlurIps(initial: Record<string, unknown>): void {
    if (typeof document === 'undefined') return;
    fromPage(initial);
    router.on('navigate', (event) => fromPage(event.detail.page.props));
    router.on('success', (event) => fromPage(event.detail.page.props));
}
