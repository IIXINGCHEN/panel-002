import assert from 'node:assert/strict';
import test from 'node:test';

import {
    BRIDGE_ID,
    STYLE_ID,
    applyThemeStyles,
    themeBridgeCss,
} from '../../resources/js/lib/themeBridge.ts';

const MAP = {
    'fg-primary': 'var(--ds-text)',
    'bg-sidebar': 'var(--ds-sidebar)',
    'bg-ground': 'var(--ds-sidebar)',
    'bg-main': 'var(--ds-frame)',
    'bg-control': 'var(--ds-button-bg, var(--ds-card))',
    'edge-panel': 'var(--ds-border)',
    blue: 'var(--ds-accent)',
    'button-text': 'var(--ds-button-text, var(--ds-text))',
    'blue-text': 'var(--ds-primary-text)',
    'blue-from': 'var(--ds-primary-bg)',
    'blue-to': 'var(--ds-primary-bg)',
    'blue-hover-from': 'var(--ds-primary-bg-hover)',
    'blue-hover-to': 'var(--ds-primary-bg-hover)',
    'button-from': 'var(--ds-button-bg, var(--ds-card))',
    'button-to': 'var(--ds-button-bg, var(--ds-card))',
};

class StyleElement {
    constructor(id = '') {
        this.id = id;
        this.textContent = '';
        this.parent = null;
    }

    get nextElementSibling() {
        if (!this.parent) return null;
        const siblings = this.parent.children;
        return siblings[siblings.indexOf(this) + 1] ?? null;
    }

    remove() {
        if (!this.parent) return;
        this.parent.children.splice(this.parent.children.indexOf(this), 1);
        this.parent = null;
    }
}

function makeDocument() {
    const head = {
        children: [],
        get lastElementChild() {
            return this.children.at(-1) ?? null;
        },
        append(element) {
            element.remove();
            this.children.push(element);
            element.parent = this;
        },
        insertBefore(element, reference) {
            element.remove();
            const at = this.children.indexOf(reference);
            this.children.splice(
                at === -1 ? this.children.length : at,
                0,
                element,
            );
            element.parent = this;
        },
    };

    return {
        head,
        createElement: () => new StyleElement(),
        getElementById: (id) =>
            head.children.find((el) => el.id === id) ?? null,
    };
}

await test('the bridge maps the theme colours into the new shell tokens', () => {
    const css = [
        'html:root { --ds-text: #2e3440; --ds-sidebar: #d8dee9; --ds-frame: #e5e9f0; --ds-border: #d8dee9; --ds-card: #eceff4; }',
        'html.dark { --ds-text: #eceff4; --ds-sidebar: #242933; --ds-frame: #2e3440; --ds-border: #4c566a; --ds-card: #3b4252; }',
    ].join('\n');
    const bridge = themeBridgeCss(css, MAP);

    assert.match(bridge, /^:root \{/);
    assert.doesNotMatch(bridge, /html:root/);
    assert.ok(bridge.includes('--dash-fg-primary: var(--ds-text);'));
    assert.ok(bridge.includes('--dash-bg-sidebar: var(--ds-sidebar);'));
    assert.ok(bridge.includes('--dash-bg-main: var(--ds-frame);'));
    assert.ok(bridge.includes('--dash-edge-panel: var(--ds-border);'));
});

await test('a partial theme only overrides the tokens it actually sets', () => {
    const bridge = themeBridgeCss('html:root { --ds-accent: #00cc88; }', MAP);

    assert.equal(bridge, ':root {\n    --dash-blue: var(--ds-accent);\n}');
    assert.ok(!bridge.includes('--dash-bg-main'));
    assert.ok(!bridge.includes('--dash-edge-panel'));
});

await test('secondary buttons follow the card colour when the theme sets no button colour', () => {
    const bridge = themeBridgeCss('html:root { --ds-card: #111111; }', MAP);

    assert.ok(
        bridge.includes(
            '--dash-button-from: var(--ds-button-bg, var(--ds-card));',
        ),
    );
    assert.ok(
        bridge.includes(
            '--dash-bg-control: var(--ds-button-bg, var(--ds-card));',
        ),
    );
});

await test('primary button gradients and text follow the theme primary colours', () => {
    const css =
        'html:root { --ds-primary-bg: #8839ef; --ds-primary-bg-hover: #7730d5; --ds-primary-text: #eff1f5; }';
    const bridge = themeBridgeCss(css, MAP);

    assert.ok(bridge.includes('--dash-blue-text: var(--ds-primary-text);'));
    assert.ok(bridge.includes('--dash-blue-from: var(--ds-primary-bg);'));
    assert.ok(bridge.includes('--dash-blue-to: var(--ds-primary-bg);'));
    assert.ok(
        bridge.includes('--dash-blue-hover-from: var(--ds-primary-bg-hover);'),
    );
    assert.ok(
        bridge.includes('--dash-blue-hover-to: var(--ds-primary-bg-hover);'),
    );
});

await test('secondary button text follows the theme button text', () => {
    const bridge = themeBridgeCss(
        'html:root { --ds-button-bg: #151515; --ds-button-text: #ffffff; }',
        MAP,
    );

    assert.ok(
        bridge.includes(
            '--dash-button-text: var(--ds-button-text, var(--ds-text));',
        ),
    );
});

await test('the bridge is a separate style before the theme, so @import fonts still load', () => {
    const document = makeDocument();
    const css =
        "@import url('https://fonts.googleapis.com/css2?family=Space+Grotesk&display=swap');\nhtml:root { --ds-frame: #2e3440; }";

    applyThemeStyles(document, css, themeBridgeCss(css, MAP));

    const [bridge, theme] = document.head.children;
    assert.equal(bridge.id, BRIDGE_ID);
    assert.equal(theme.id, STYLE_ID);
    assert.equal(bridge.nextElementSibling, theme);
    assert.equal(theme.textContent, css);
    assert.ok(theme.textContent.startsWith('@import'));
    assert.doesNotMatch(bridge.textContent, /@import/);
});

await test('a direct --dash-* override in the theme wins at the same weight', () => {
    const document = makeDocument();
    const css = ':root { --ds-frame: #333; --dash-bg-main: #222; }';

    applyThemeStyles(document, css, themeBridgeCss(css, MAP));

    const [bridge, theme] = document.head.children;
    assert.equal(bridge.nextElementSibling, theme);
    assert.match(bridge.textContent, /^:root \{/);
    assert.match(
        theme.textContent,
        /^:root \{ --ds-frame: #333; --dash-bg-main: #222; \}/,
    );
});

await test('a theme with no mapped colours gets no empty bridge style', () => {
    const document = makeDocument();
    applyThemeStyles(document, 'html:root { --ds-font-ui: serif; }', '');

    assert.equal(document.head.children.length, 1);
    assert.equal(document.head.children[0].id, STYLE_ID);
});

await test('turning the theme off removes both styles', () => {
    const document = makeDocument();
    const css = 'html:root { --ds-accent: #ff0066; }';
    applyThemeStyles(document, css, themeBridgeCss(css, MAP));
    assert.equal(document.head.children.length, 2);

    applyThemeStyles(document, null, '');
    assert.equal(document.head.children.length, 0);
});
