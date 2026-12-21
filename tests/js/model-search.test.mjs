import assert from 'node:assert/strict';
import test from 'node:test';
import {
    SEARCH_FROM,
    countModels,
    filterModelGroups,
    matchesModel,
    searchWords,
} from '../../resources/js/lib/modelSearch.ts';

const model = (id, label = id) => ({ id, label, value: id });

const groups = [
    { label: null, options: [{ value: '', label: 'Automatic' }] },
    {
        label: 'OpenRouter',
        options: [
            model(
                'anthropic/claude-sonnet-5.5',
                'Anthropic: Claude Sonnet 5.5',
            ),
            model('qwen/qwen3-coder', 'Qwen: Qwen3 Coder'),
            model('openai/gpt-5', 'OpenAI: GPT-5'),
        ],
    },
    {
        label: 'Anthropic',
        options: [model('claude-sonnet-5-5', 'Claude Sonnet 5.5')],
    },
];

const found = (query) =>
    filterModelGroups(groups, query).flatMap((g) =>
        g.options.map((o) => o.value),
    );

await test('words are split on any whitespace and lowercased', () => {
    assert.deepEqual(searchWords('  Claude \t SONNET\n'), ['claude', 'sonnet']);
    assert.deepEqual(searchWords('   '), []);
});

await test('no words finds everything, and a list needs a search from 8 models', () => {
    assert.equal(filterModelGroups(groups, '  '), groups);
    assert.equal(matchesModel([], 'anything'), true);
    assert.equal(countModels(groups), 5);
    assert.equal(SEARCH_FROM, 8);
});

await test('a word matches the name or the id, in any case', () => {
    assert.deepEqual(found('QWEN'), ['qwen/qwen3-coder']);
    assert.deepEqual(found('gpt-5'), ['openai/gpt-5']);
    assert.deepEqual(found('Coder'), ['qwen/qwen3-coder']);
    assert.deepEqual(found('sonnet-5.5'), ['anthropic/claude-sonnet-5.5']);
    assert.deepEqual(found('sonnet-5-5'), ['claude-sonnet-5-5']);
});

await test('every word has to match, in any order', () => {
    const both = ['anthropic/claude-sonnet-5.5', 'claude-sonnet-5-5'];
    assert.deepEqual(found('claude sonnet'), both);
    assert.deepEqual(found('sonnet claude'), both);
    assert.deepEqual(found('sonnet gpt'), []);
});

await test('the provider’s name counts, so “sonnet anthropic” and “openrouter qwen” work', () => {
    assert.deepEqual(found('sonnet anthropic'), [
        'anthropic/claude-sonnet-5.5',
        'claude-sonnet-5-5',
    ]);
    assert.deepEqual(found('openrouter qwen'), ['qwen/qwen3-coder']);
    assert.deepEqual(found('anthropic openrouter'), [
        'anthropic/claude-sonnet-5.5',
    ]);
});

await test('a name written with a dash is found without it, and “o1” still is not “ergo 1.0”', () => {
    const list = [
        {
            label: null,
            options: [
                model('openai/gpt-5', 'OpenAI: GPT-5'),
                model('openai/gpt-4o', 'OpenAI: GPT-4o'),
                model('meta/llama-3.3-70b', 'Meta: Llama 3.3 70B'),
                model('amazon/ergo-1.0', 'Amazon Ergo 1.0'),
                model('openai/o1', 'OpenAI: o1'),
                model('qwen/qwen3-coder', 'Qwen: Qwen3 Coder'),
            ],
        },
    ];
    const ids = (query) =>
        filterModelGroups(list, query).flatMap((g) =>
            g.options.map((o) => o.id),
        );

    // from the letters to the number, only at the start of a word
    assert.deepEqual(ids('gpt5'), ['openai/gpt-5']);
    assert.deepEqual(ids('gpt4o'), ['openai/gpt-4o']);
    assert.deepEqual(ids('llama3'), ['meta/llama-3.3-70b']);
    assert.deepEqual(ids('llama33'), []);
    assert.deepEqual(ids('qwen3'), ['qwen/qwen3-coder']);

    // not across a word border
    assert.deepEqual(ids('o1'), ['openai/o1']);
    assert.deepEqual(ids('t5'), []);
    assert.deepEqual(ids('-'), [
        'openai/gpt-5',
        'openai/gpt-4o',
        'meta/llama-3.3-70b',
        'amazon/ergo-1.0',
        'qwen/qwen3-coder',
    ]);
});

await test('a group’s name counts instead of its label', () => {
    const named = [
        {
            label: 'Your OpenRouter key',
            name: 'OpenRouter',
            options: [model('qwen/qwen3-coder', 'Qwen: Qwen3 Coder')],
        },
    ];

    assert.equal(filterModelGroups(named, 'key').length, 0);
    assert.equal(filterModelGroups(named, 'openrouter qwen').length, 1);
});

await test('a group with no match disappears, and the rest keep their order', () => {
    const shape = (query) =>
        filterModelGroups(groups, query).map((g) => [
            g.label,
            g.options.map((o) => o.value),
        ]);

    assert.deepEqual(shape('sonnet'), [
        ['OpenRouter', ['anthropic/claude-sonnet-5.5']],
        ['Anthropic', ['claude-sonnet-5-5']],
    ]);
    assert.deepEqual(shape('auto'), [[null, ['']]]);
});

await test('a search nothing matches leaves no groups', () => {
    assert.deepEqual(filterModelGroups(groups, 'zzz'), []);
});
