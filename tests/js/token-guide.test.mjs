import assert from 'node:assert/strict';
import test from 'node:test';
import {
    copyPrompt,
    openLinkOf,
    promptOf,
    variantFor,
} from '../../resources/js/components/integrations/tokenGuide.ts';

// The shape the server sends: one variant per mix of extras, keyed by the extras ticked.
const variant = (name) => ({
    link: `https://dash.example.test/${name}`,
    hint: `hint for ${name}`,
    prompt: `prompt for ${name}`,
    permissions: [],
    byHand: [],
    account: name !== 'base',
});
const guide = {
    extras: [
        { key: 'load_balancers', label: 'Load balancers' },
        { key: 'serverless', label: 'Serverless apps' },
    ],
    variants: {
        '': variant('base'),
        load_balancers: variant('lb'),
        serverless: variant('serverless'),
        'load_balancers,serverless': variant('both'),
    },
};

await test('the ticked extras pick the variant, whatever order they were ticked in', () => {
    assert.equal(variantFor(guide, []), guide.variants['']);
    assert.equal(variantFor(guide, ['serverless']), guide.variants.serverless);
    assert.equal(
        variantFor(guide, ['serverless', 'load_balancers']),
        guide.variants['load_balancers,serverless'],
    );
    assert.equal(variantFor(guide, ['nonsense']), guide.variants['']);
});

await test('the button opens the link of the variant, never its prompt', () => {
    const picked = variantFor(guide, ['serverless']);

    assert.equal(openLinkOf(picked), 'https://dash.example.test/serverless');
    assert.notEqual(openLinkOf(picked), picked.prompt);
});

await test('copy prompt writes the prompt of the variant, never its link', async () => {
    const written = [];
    const ok = await copyPrompt(
        variantFor(guide, ['load_balancers']),
        async (text) => {
            written.push(text);
        },
    );

    assert.equal(ok, true);
    assert.deepEqual(written, ['prompt for lb\n']);
    assert.equal(promptOf(guide.variants['']), 'prompt for base\n');
});

await test('a browser that will not copy says so, so the prompt can be shown to select', async () => {
    const refused = async () => {
        throw new DOMException('Write permission denied.', 'NotAllowedError');
    };
    const missing = async () => {
        throw new TypeError(
            "Cannot read properties of undefined (reading 'writeText')",
        );
    };

    assert.equal(await copyPrompt(guide.variants[''], refused), false);
    assert.equal(await copyPrompt(guide.variants[''], missing), false);
});
