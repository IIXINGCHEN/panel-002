import assert from 'node:assert/strict';
import test from 'node:test';
import {
    groupValue,
    lowestPort,
    naturalDir,
    nextSort,
    serviceValue,
    sortRows,
    statusRank,
} from '../../resources/js/components/machines/serviceSort.ts';

const row = (name, value) => ({ name, value });

const names = (rows) => rows.map((r) => r.name);

await test('a header click sorts a new column in its natural direction', () => {
    assert.deepEqual(nextSort({ key: 'cpu', dir: 'desc' }, 'name'), {
        key: 'name',
        dir: 'asc',
    });
    assert.deepEqual(nextSort({ key: 'name', dir: 'asc' }, 'memory'), {
        key: 'memory',
        dir: 'desc',
    });
});

await test('clicking the sorted column flips its direction', () => {
    assert.deepEqual(nextSort({ key: 'cpu', dir: 'desc' }, 'cpu'), {
        key: 'cpu',
        dir: 'asc',
    });
    assert.deepEqual(nextSort({ key: 'name', dir: 'asc' }, 'name'), {
        key: 'name',
        dir: 'desc',
    });
});

await test('numbers start biggest first and text starts A to Z', () => {
    assert.equal(naturalDir('cpu'), 'desc');
    assert.equal(naturalDir('memory'), 'desc');
    assert.equal(naturalDir('uptime'), 'desc');
    assert.equal(naturalDir('name'), 'asc');
    assert.equal(naturalDir('status'), 'asc');
    assert.equal(naturalDir('ports'), 'asc');
});

await test('rows with no value sort last whichever way the column is sorted', () => {
    const rows = [
        row('empty', null),
        row('low', 1),
        row('high', 9),
        row('empty too', null),
    ];

    assert.deepEqual(
        names(
            sortRows(
                rows,
                (r) => r.value,
                (r) => r.name,
                { key: 'cpu', dir: 'desc' },
            ),
        ),
        ['high', 'low', 'empty', 'empty too'],
    );
    assert.deepEqual(
        names(
            sortRows(
                rows,
                (r) => r.value,
                (r) => r.name,
                { key: 'cpu', dir: 'asc' },
            ),
        ),
        ['low', 'high', 'empty', 'empty too'],
    );
});

await test('numbers sort as numbers and text naturally', () => {
    const rows = [row('cpu 9', 9), row('cpu 10', 10), row('cpu 2', 2)];
    assert.deepEqual(
        names(
            sortRows(
                rows,
                (r) => r.value,
                (r) => r.name,
                { key: 'cpu', dir: 'desc' },
            ),
        ),
        ['cpu 10', 'cpu 9', 'cpu 2'],
    );

    const text = [
        row('service 10', 'service 10'),
        row('service 2', 'service 2'),
        row('Service 1', 'service 1'),
    ];
    assert.deepEqual(
        names(
            sortRows(
                text,
                (r) => r.value,
                (r) => r.name,
                { key: 'name', dir: 'asc' },
            ),
        ),
        ['Service 1', 'service 2', 'service 10'],
    );
});

await test('ties fall back to the name, not the order the server sent', () => {
    const rows = [row('web-2', 5), row('web-1', 5), row('api', 5)];
    assert.deepEqual(
        names(
            sortRows(
                rows,
                (r) => r.value,
                (r) => r.name,
                { key: 'cpu', dir: 'desc' },
            ),
        ),
        ['api', 'web-1', 'web-2'],
    );
});

await test('status orders problems, then running, then stopped', () => {
    assert.equal(statusRank('failed'), 0);
    assert.equal(statusRank('restarting'), 0);
    assert.equal(statusRank('running'), 1);
    assert.equal(statusRank('stopped'), 2);
    assert.equal(statusRank('exited'), 2);
});

await test('the lowest port is the one a service row lists first', () => {
    assert.equal(lowestPort([]), null);
    assert.equal(lowestPort([8080, 443, 80]), 80);
    assert.equal(lowestPort([3000]), 3000);
});

const svc = (name, status, ports = []) => ({ name, status, ports });
const stat = (extra = {}) => ({
    cpu: null,
    memUsed: null,
    startedAt: null,
    ...extra,
});

await test('a service value is what its row shows, and nothing when offline', () => {
    const now = 1000;
    const service = svc('web', 'running', [443, 80]);
    const live = stat({ cpu: 12, memUsed: 2048, startedAt: 100 });

    assert.equal(serviceValue(service, live, 'name', false, now), 'web');
    assert.equal(serviceValue(service, live, 'status', false, now), 1);
    assert.equal(serviceValue(service, live, 'cpu', false, now), 12);
    assert.equal(serviceValue(service, live, 'memory', false, now), 2048);
    assert.equal(serviceValue(service, live, 'uptime', false, now), 900);
    assert.equal(serviceValue(service, live, 'ports', false, now), 80);

    for (const key of ['status', 'cpu', 'memory', 'uptime']) {
        assert.equal(serviceValue(service, live, key, true, now), null);
    }
});

await test('a missing stat sorts last, not as zero', () => {
    const now = 1000;
    const service = svc('web', 'stopped');

    assert.equal(serviceValue(service, null, 'cpu', false, now), null);
    assert.equal(serviceValue(service, null, 'memory', false, now), null);
    assert.equal(serviceValue(service, null, 'uptime', false, now), null);
    assert.equal(serviceValue(service, stat(), 'cpu', false, now), null);
});

await test('a group value sums its members and takes the worst status', () => {
    const now = 1000;
    const services = [
        svc('api', 'running', [8080]),
        svc('db', 'failed', [5432]),
    ];
    const stats = [
        stat({ cpu: 10.5, memUsed: 1000, startedAt: 900 }),
        stat({ cpu: 4.25, memUsed: 500, startedAt: 100 }),
    ];

    assert.equal(groupValue(services, stats, 'status', false, now), 0);
    // Raw sum: rounding here would put a 10.4% group below a 10.2% service.
    assert.equal(groupValue(services, stats, 'cpu', false, now), 14.75);
    assert.equal(groupValue(services, stats, 'memory', false, now), 1500);
    assert.equal(groupValue(services, stats, 'uptime', false, now), 100);
    assert.equal(groupValue(services, stats, 'ports', false, now), 5432);
    assert.equal(groupValue(services, stats, 'name', false, now), null);
    assert.equal(groupValue(services, stats, 'cpu', true, now), null);
});

await test('a group with no live stats has no value, so it sorts last', () => {
    const now = 1000;
    const services = [svc('api', 'stopped'), svc('db', 'stopped')];

    assert.equal(groupValue(services, [null, null], 'cpu', false, now), null);
    assert.equal(
        groupValue(services, [null, null], 'memory', false, now),
        null,
    );
    assert.equal(
        groupValue(services, [null, null], 'uptime', false, now),
        null,
    );
    assert.equal(groupValue(services, [null, null], 'status', false, now), 2);
});

await test('an empty group has no value, so it stays last whichever way status sorts', () => {
    const now = 1000;

    assert.equal(groupValue([], [], 'status', false, now), null);
    assert.equal(groupValue([], [], 'ports', false, now), null);

    const rows = [
        { name: 'empty', value: null },
        { name: 'running', value: 1 },
        { name: 'failed', value: 0 },
    ];
    assert.deepEqual(
        names(
            sortRows(
                rows,
                (r) => r.value,
                (r) => r.name,
                { key: 'status', dir: 'asc' },
            ),
        ),
        ['failed', 'running', 'empty'],
    );
    assert.deepEqual(
        names(
            sortRows(
                rows,
                (r) => r.value,
                (r) => r.name,
                { key: 'status', dir: 'desc' },
            ),
        ),
        ['running', 'failed', 'empty'],
    );
});
