import DOMPurify from 'dompurify';
import { marked } from 'marked';

function allowed(href: string): boolean {
    try {
        const url = new URL(href, window.location.href);
        if (url.protocol === 'mailto:') return true;

        const site = window.location.hostname.split('.').slice(-2).join('.');
        return (
            url.protocol === 'https:' &&
            [site, `docs.${site}`, `status.${site}`].includes(url.hostname)
        );
    } catch {
        return false;
    }
}

function tidyLink(node: Element): void {
    if (node.tagName !== 'A') return;

    if (!allowed(node.getAttribute('href') ?? '')) {
        node.removeAttribute('href');
        return;
    }
    const href = node.getAttribute('href') ?? '';
    const url = new URL(href, window.location.href);
    if (node.textContent === href && url.protocol === 'https:') {
        node.textContent = (url.host + url.pathname).replace(/\/$/, '');
    }
    if (
        url.host === window.location.host &&
        url.pathname === '/register' &&
        !url.searchParams.has('utm_source') &&
        !window.location.hostname.startsWith('docs.')
    ) {
        url.searchParams.set('utm_source', 'ask-serveros');
        url.searchParams.set('utm_medium', 'chat');
        node.setAttribute('href', url.toString());
    }
    if (url.host !== window.location.host) {
        node.setAttribute('target', '_blank');
        node.setAttribute('rel', 'noopener');
    }
}

// No DOM under SSR: DOMPurify can't sanitise there, so renderMarkdown returns ''.
// Ask AI answers get their own DOMPurify, so their align hook stays out of
// the other markdown on the page.
const answerPurify = DOMPurify.isSupported ? DOMPurify(window) : null;
if (DOMPurify.isSupported)
    DOMPurify.addHook('afterSanitizeAttributes', tidyLink);
if (answerPurify) {
    answerPurify.addHook('afterSanitizeAttributes', tidyLink);
    // marked puts align only on table cells. On a table it would float it.
    answerPurify.addHook('uponSanitizeAttribute', (node, data) => {
        if (data.attrName === 'align' && !['TH', 'TD'].includes(node.tagName))
            data.keepAttr = false;
    });
}

/**
 * No en or em dashes in what a person reads. Code blocks are left as written,
 * so what the copy button copies is what the model wrote.
 */
export function plainDashes(html: string): string {
    let out = '';
    let at = 0;
    // Found with indexOf, not a regex: a regex would look for the end of
    // every unclosed <pre> again, which takes seconds on a long answer.
    for (;;) {
        const start = html.indexOf('<pre>', at);
        const end = start === -1 ? -1 : html.indexOf('</pre>', start + 5);
        if (end === -1) return out + noDashes(html.slice(at));
        out += noDashes(html.slice(at, start)) + html.slice(start, end + 6);
        at = end + 6;
    }
}

function noDashes(text: string): string {
    // Spaces are taken only from the start of a run, so a long run before a
    // dash is scanned once and not again from each space.
    return text.replace(
        /((?:(?<! ) +)?[\u2013\u2014] +)|[\u2013\u2014]/g,
        (_, spaced) => (spaced ? ', ' : '-'),
    );
}

// No images or media: fetching a URL from an answer could leak what the model read.
const FORBID_TAGS = [
    'img',
    'picture',
    'source',
    'video',
    'audio',
    'track',
    'svg',
    'math',
    'iframe',
    'object',
    'embed',
    'form',
    'input',
    'button',
    'style',
    // The page positions these (an open dialog over the page, sub and sup
    // shifted up or down), so they could lay fake text over a real block.
    'dialog',
    'sub',
    'sup',
];

// What marked makes, and all an Ask AI answer may keep. Other tags lose the
// tag and keep their text, so raw HTML from the model shows as plain text.
// marked's img and task list input are left out: both are forbidden above.
const ANSWER_TAGS = [
    'p',
    'br',
    'hr',
    'h1',
    'h2',
    'h3',
    'h4',
    'h5',
    'h6',
    'strong',
    'em',
    'del',
    'code',
    'pre',
    'blockquote',
    'ul',
    'ol',
    'li',
    'table',
    'thead',
    'tbody',
    'tr',
    'th',
    'td',
    'a',
];
const ANSWER_ATTR = ['href', 'title', 'start', 'align'];

/**
 * Untrusted text (an agent's summary of what it saw on a machine, an Ask AI
 * answer) also loses class, id, name and data attributes, so its HTML can't
 * borrow the page's own styles to draw a fake screen or a fake code block
 * over it.
 */
function forbidAttr(untrusted: boolean): string[] {
    return [
        'style',
        'srcset',
        'background',
        'poster',
        ...(untrusted ? ['class', 'id', 'name'] : []),
    ];
}

function markdownHtml(markdown: string): string {
    return plainDashes(
        marked.parse(markdown, { gfm: true, breaks: true, async: false }),
    );
}

export function renderMarkdown(markdown: string, untrusted = false): string {
    if (!DOMPurify.isSupported) return '';

    return DOMPurify.sanitize(markdownHtml(markdown), {
        FORBID_TAGS,
        FORBID_ATTR: forbidAttr(untrusted),
        ALLOW_DATA_ATTR: !untrusted,
    });
}

/**
 * Untrusted markdown (an Ask AI answer, which log lines and service output
 * can steer) as DOM nodes to insert as they are. Nothing turns them back
 * into an HTML string, so no string edit can come after DOMPurify. Only the
 * tags and attributes markdown makes are kept, so no page style can be
 * borrowed to move one thing over another.
 */
export function renderMarkdownNodes(markdown: string): DocumentFragment {
    const nodes = answerPurify
        ? answerPurify.sanitize(markdownHtml(markdown), {
              ALLOWED_TAGS: ANSWER_TAGS,
              ALLOWED_ATTR: ANSWER_ATTR,
              ALLOW_DATA_ATTR: false,
              ALLOW_ARIA_ATTR: false,
              FORBID_TAGS,
              FORBID_ATTR: forbidAttr(true),
              RETURN_DOM_FRAGMENT: true,
          })
        : null;

    return nodes ?? document.createDocumentFragment();
}
