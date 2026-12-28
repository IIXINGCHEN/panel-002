import assert from 'node:assert/strict';
import test from 'node:test';
import { iconTone } from '../../resources/js/lib/iconTone.ts';

const clear = [0, 0, 0, 0];
const drawing = (colour) => [
    ...colour,
    255,
    ...colour,
    255,
    ...clear,
    ...clear,
];

await test('a drawing in one shade says which background hides it', () => {
    assert.equal(iconTone(drawing([10, 10, 10])), 'dark');
    assert.equal(iconTone(drawing([250, 250, 250])), 'light');
});

await test('a coloured drawing is seen on both', () => {
    assert.equal(iconTone(drawing([220, 38, 38])), null);
});

await test('a filled square and an empty image need nothing behind them', () => {
    assert.equal(iconTone([0, 0, 0, 255, 0, 0, 0, 255]), null);
    assert.equal(iconTone([...clear, ...clear]), null);
});
