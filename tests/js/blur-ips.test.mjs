import assert from 'node:assert/strict';
import test from 'node:test';
import { findIps } from '../../resources/js/lib/blurIps.ts';

const ips = (text) =>
    findIps(text).map(([start, end]) => text.slice(start, end));

await test('IPv4 addresses are found wherever they sit in the text', () => {
    assert.deepEqual(ips('203.0.113.7'), ['203.0.113.7']);
    assert.deepEqual(ips('ssh root@203.0.113.7'), ['203.0.113.7']);
    assert.deepEqual(ips('203.0.113.7:8443 and 10.0.0.12/24'), [
        '203.0.113.7',
        '10.0.0.12',
    ]);
    assert.deepEqual(ips('https://198.51.100.2/up'), ['198.51.100.2']);
    assert.deepEqual(ips('app.198.51.100.2.sslip.io'), ['198.51.100.2']);
    assert.deepEqual(ips('Connected from 192.168.1.20.'), ['192.168.1.20']);
});

await test('IPv6 addresses are found, full or shortened', () => {
    assert.deepEqual(ips('2001:0db8:85a3:0000:0000:8a2e:0370:7334'), [
        '2001:0db8:85a3:0000:0000:8a2e:0370:7334',
    ]);
    assert.deepEqual(ips('listening on [2001:db8::1]:443'), ['2001:db8::1']);
    assert.deepEqual(ips('fe80::1ff:fe23:4567:890a%eth0'), [
        'fe80::1ff:fe23:4567:890a',
    ]);
    assert.deepEqual(ips('::ffff:203.0.113.7'), ['203.0.113.7']);
});

await test('versions, times and code are left alone', () => {
    assert.deepEqual(ips('v0.1.1-pre.63'), []);
    assert.deepEqual(ips('PHP 8.4.12'), []);
    assert.deepEqual(ips('1.2.3.4.5'), []);
    assert.deepEqual(ips('300.1.1.1'), []);
    assert.deepEqual(ips('12:30:45'), []);
    assert.deepEqual(ips('aa:bb:cc:dd:ee:ff'), []);
    assert.deepEqual(ips('App\\Models\\User::class'), []);
    assert.deepEqual(ips('std::cout'), []);
});

await test('addresses that point at nobody stay readable', () => {
    assert.deepEqual(ips('0.0.0.0:80'), []);
    assert.deepEqual(ips('127.0.0.1'), []);
    assert.deepEqual(ips('::1'), []);
});
