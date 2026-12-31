import assert from 'node:assert/strict';
import test from 'node:test';
import { unshown } from '../../resources/js/components/deploy/unshown.ts';

const ports =
    'serveros-web-1 is using ports 80 and 443, so ServerOS can’t serve an address on this machine.';

await test('an error its field shows is left alone', () => {
    assert.deepEqual(
        unshown({ proxy: ports }, `Address\n  ${ports}\n  Reverse proxy`),
        [],
    );
});

await test('an error nothing shows is handed back, once', () => {
    assert.deepEqual(
        unshown(
            { service: 'Pick a name.', proxy: ports, domain: ports },
            'Service name Pick a name. Address',
        ),
        [ports],
    );
});

await test('line breaks in the page do not hide a match', () => {
    assert.deepEqual(
        unshown({ port: 'Port 80 is taken.' }, 'Port 80\n  is taken.'),
        [],
    );
});
