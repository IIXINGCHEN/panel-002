import assert from 'node:assert/strict';
import test from 'node:test';
import {
    asksBeforeUnload,
    createUnsavedInput,
} from '../../resources/js/lib/unsavedInput.ts';

const text = (value = 'hello') => ({
    tagName: 'INPUT',
    type: 'text',
    value,
    isConnected: true,
});

function opened(path = '/acme/settings') {
    const input = createUnsavedInput();
    input.showed(path);

    return input;
}

await test('a page nobody typed in holds nothing', () => {
    assert.equal(opened().has(), false);
});

await test('text fields, text areas, selects, ticks, files and editable blocks count', () => {
    for (const field of [
        text(),
        { tagName: 'INPUT', type: 'password', value: 'x' },
        { tagName: 'INPUT', type: 'checkbox', value: 'on' },
        { tagName: 'INPUT', type: 'file', value: 'key.pem' },
        { tagName: 'TEXTAREA', value: 'note' },
        { tagName: 'SELECT', value: 'eu' },
        { tagName: 'DIV', isContentEditable: true, textContent: 'step' },
    ]) {
        const input = opened();
        input.edited(field);
        assert.equal(input.has(), true, field.type ?? field.tagName);
    }
});

await test('buttons, hidden fields and other things on the page do not', () => {
    const input = opened();
    for (const target of [
        { tagName: 'INPUT', type: 'submit', value: 'Save' },
        { tagName: 'INPUT', type: 'hidden', value: 'token' },
        { tagName: 'DIV', textContent: 'text' },
        null,
        undefined,
    ]) {
        input.edited(target);
    }
    assert.equal(input.has(), false);
});

await test('leaving the page drops what was typed there', () => {
    const input = opened();
    const field = text();
    input.edited(field);
    field.isConnected = false;
    assert.equal(input.has(), true, 'another tab of the same form keeps it');
    input.showed('/acme/settings');
    assert.equal(input.has(), true, 'the same page again');
    input.showed('/acme/machines');
    assert.equal(input.has(), false);
});

await test('a field that went with its page is forgotten, not kept in memory', () => {
    const input = opened();
    const field = text();
    input.edited(field);
    field.isConnected = false;
    input.showed('/acme/machines');
    // Only a field still held on to could count again.
    field.isConnected = true;
    assert.equal(input.has(), false);
});

await test('a field that stays across pages is held until it is emptied', () => {
    const input = opened();
    const composer = { tagName: 'TEXTAREA', value: 'ask', isConnected: true };
    input.edited(composer);
    input.showed('/acme/machines');
    assert.equal(input.has(), true);
    composer.value = '';
    assert.equal(input.has(), false);
});

await test('a page that asks to be kept when left is kept', () => {
    const page = new EventTarget();
    assert.equal(asksBeforeUnload(page), false);
    let dirty = true;
    page.addEventListener('beforeunload', (event) => {
        if (dirty) event.preventDefault();
    });
    assert.equal(asksBeforeUnload(page), true);
    dirty = false;
    assert.equal(asksBeforeUnload(page), false);
});
