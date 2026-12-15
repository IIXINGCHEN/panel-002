import assert from 'node:assert/strict';
import { setTimeout as sleep } from 'node:timers/promises';
import test from 'node:test';
import { nextTick, shallowRef } from 'vue';
import { focusWhenReady } from '../../resources/js/lib/focusWhenReady.ts';

// Stands in for the assistant panel: a template ref that fills once its lazy chunk mounts.
function panel() {
    const focused = [];
    const ref = shallowRef(null);

    return {
        ref,
        focused,
        mount: () => (ref.value = { focus: () => focused.push(Date.now()) }),
    };
}

await test('a panel whose code arrives after the delay is focused when it mounts', async () => {
    const assistant = panel();
    focusWhenReady(() => assistant.ref.value, 20);

    await sleep(60);
    assert.equal(
        assistant.focused.length,
        0,
        'still loading: nothing to focus',
    );

    assistant.mount();
    await nextTick();
    assert.equal(assistant.focused.length, 1);

    // A later re-render does not steal focus again.
    assistant.ref.value = { focus: () => assistant.focused.push(Date.now()) };
    await nextTick();
    assert.equal(assistant.focused.length, 1);
});

await test('a panel already mounted is focused once the delay has passed, not before', async () => {
    const assistant = panel();
    assistant.mount();
    const opened = Date.now();

    focusWhenReady(() => assistant.ref.value, 40);
    await sleep(10);
    assert.equal(assistant.focused.length, 0);

    await sleep(60);
    assert.equal(assistant.focused.length, 1);
    assert.ok(assistant.focused[0] - opened >= 35);
});

await test('closing before the code arrives cancels the focus', async () => {
    const assistant = panel();
    const cancel = focusWhenReady(() => assistant.ref.value, 20);

    await sleep(40);
    cancel();

    assistant.mount();
    await nextTick();
    assert.equal(assistant.focused.length, 0);
});
