import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { createHmac } from 'node:crypto';
import { SMTPServer } from 'smtp-server';
import { openDatabase } from './database.mjs';
import { durableQueue } from './queue.mjs';
import { smtpBinding } from './smtp.mjs';

const source = process.env.ORANGEPOST_SOURCE;
if (!source)
    throw new Error(
        'Set ORANGEPOST_SOURCE to the pinned upstream checkout and bundle its Worker to worker.mjs first',
    );
const worker = (await import(pathToFileURL(join(source, 'worker.mjs'))))
    .default;

function database(t) {
    const directory = mkdtempSync(join(tmpdir(), 'orangepost-test-'));
    const filename = join(directory, 'data.sqlite');
    let db = openDatabase(filename, join(source, 'migrations'));
    t.after(() => {
        db.sqlite.close();
        rmSync(directory, { recursive: true, force: true });
    });
    return {
        get db() {
            return db;
        },
        reopen() {
            db.sqlite.close();
            db = openDatabase(filename, join(source, 'migrations'));
            return db;
        },
    };
}

void test('all upstream migrations apply once, data survives restart, and failed batches roll back', async (t) => {
    const store = database(t);
    await store.db
        .prepare(
            'INSERT INTO settings (key, value, updated_at) VALUES (?1, ?2, ?2)',
        )
        .bind('example', 'kept')
        .run();
    assert.equal(
        await store
            .reopen()
            .prepare('SELECT value FROM settings WHERE key = ?')
            .bind('example')
            .first('value'),
        'kept',
    );
    await assert.rejects(
        store.db.batch([
            store.db.prepare(
                "INSERT INTO settings (key, value, updated_at) VALUES ('rollback', 'value', 'now')",
            ),
            store.db.prepare('INSERT INTO missing_table VALUES (1)'),
        ]),
    );
    assert.equal(
        await store.db
            .prepare("SELECT * FROM settings WHERE key = 'rollback'")
            .first(),
        null,
    );
    assert.equal(
        store.db.sqlite
            .prepare('SELECT count(*) n FROM _serveros_migrations')
            .get().n,
        17,
    );
});

void test('webhook retries persist over restarts, respect delay, and acknowledge only after handling', async (t) => {
    const store = database(t);
    let now = 1000;
    const clock = { now: () => now };
    const retryQueue = durableQueue(
        store.db,
        async (batch) => {
            assert.equal(batch.messages[0].attempts, 1);
            batch.messages[0].retry({ delaySeconds: 5 });
        },
        clock,
    );
    await retryQueue.send({ deliveryId: 'example' });
    await retryQueue.drain();
    let calls = 0;
    const resumed = durableQueue(
        store.reopen(),
        async (batch) => {
            calls++;
            assert.equal(batch.messages[0].attempts, 2);
            assert.equal(batch.messages[0].body.deliveryId, 'example');
            batch.messages[0].ack();
        },
        clock,
    );
    await resumed.drain();
    assert.equal(calls, 0);
    now = 6000;
    await resumed.drain();
    assert.equal(calls, 1);
    assert.equal(
        store.db.sqlite.prepare('SELECT count(*) n FROM _serveros_queue').get()
            .n,
        0,
    );
});

void test('exhausted webhook jobs expire after seven days without removing pending retries', async (t) => {
    const store = database(t);
    let now = 1000;
    const retention = 7 * 24 * 60 * 60 * 1000;
    let calls = 0;
    const queue = durableQueue(
        store.db,
        async (batch) => {
            calls++;
            batch.messages[0].retry({ delaySeconds: 0 });
        },
        { now: () => now },
    );
    await queue.send({ deliveryId: 'exhausted' });
    for (let attempt = 0; attempt < 9; attempt++) await queue.drain();
    expectDead();
    assert.equal(calls, 9);
    const resumed = durableQueue(
        store.reopen(),
        async () => {
            assert.fail('dead or not-yet-due jobs must not be delivered');
        },
        { now: () => now },
    );
    now += retention - 1;
    await resumed.drain();
    expectDead();
    await resumed.send({ deliveryId: 'pending' }, { delaySeconds: 3600 });
    now++;
    await resumed.drain();
    const jobs = store.db.sqlite
        .prepare('SELECT body, dead FROM _serveros_queue')
        .all();
    assert.equal(jobs.length, 1);
    assert.equal(jobs[0].dead, 0);
    assert.deepEqual(JSON.parse(jobs[0].body), { deliveryId: 'pending' });
    function expectDead() {
        assert.equal(
            store.db.sqlite
                .prepare(
                    'SELECT count(*) n FROM _serveros_queue WHERE dead = 1',
                )
                .get().n,
            1,
        );
    }
});

void test('upstream contact events fan out to signed webhooks and retry successfully after restart', async (t) => {
    const store = database(t);
    let now = Date.now();
    const env = {
        DB: store.db,
        ADMIN_TOKEN: 'test-admin-token-'.repeat(4),
        PUBLIC_URL: 'https://mail.example.com',
    };
    const queue = () =>
        durableQueue(env.DB, (batch) => worker.queue(batch, env), {
            now: () => now,
        });
    env.WEBHOOK_QUEUE = queue();
    const pending = [];
    const context = {
        waitUntil: (task) => pending.push(task),
        passThroughOnException() {},
    };
    const request = (path, body) =>
        worker.fetch(
            new Request(`https://mail.example.com${path}`, {
                method: 'POST',
                headers: {
                    Authorization: `Bearer ${env.ADMIN_TOKEN}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(body),
            }),
            env,
            context,
        );
    const hooks = new Map();
    for (const name of ['one', 'two']) {
        const response = await request('/webhooks', {
            endpoint: `https://hooks.example.com/${name}`,
            events: ['contact.created'],
        });
        assert.equal(response.status, 201, await response.clone().text());
        const hook = await response.json();
        hooks.set(hook.endpoint, hook);
    }
    const contact = await request('/contacts', {
        email: 'webhook@example.com',
    });
    assert.equal(contact.status, 201, await contact.clone().text());
    await Promise.all(pending);
    assert.equal(
        env.DB.sqlite.prepare('SELECT count(*) n FROM _serveros_queue').get().n,
        2,
    );

    let fail = true;
    let calls = 0;
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        const hook = hooks.get(url);
        assert.ok(hook, 'webhook tests must not make external requests');
        const headers = options.headers;
        const key = Buffer.from(
            hook.signing_secret.replace(/^whsec_/, ''),
            'base64',
        );
        const signature = createHmac('sha256', key)
            .update(
                `${headers['svix-id']}.${headers['svix-timestamp']}.${options.body}`,
            )
            .digest('base64');
        assert.equal(headers['svix-signature'], `v1,${signature}`);
        assert.equal(JSON.parse(options.body).type, 'contact.created');
        calls++;
        return new Response(fail ? 'retry' : 'accepted', {
            status: fail ? 503 : 200,
        });
    });
    await env.WEBHOOK_QUEUE.drain();
    assert.equal(calls, 2);
    assert.equal(
        env.DB.sqlite
            .prepare(
                "SELECT count(*) n FROM webhook_deliveries WHERE status = 'pending' AND attempts = 1",
            )
            .get().n,
        2,
    );
    env.DB = store.reopen();
    env.WEBHOOK_QUEUE = queue();
    await env.WEBHOOK_QUEUE.drain();
    assert.equal(calls, 2, 'retry delay survives restart');
    now += 5000;
    fail = false;
    await env.WEBHOOK_QUEUE.drain();
    assert.equal(calls, 4);
    assert.equal(
        env.DB.sqlite
            .prepare(
                "SELECT count(*) n FROM webhook_deliveries WHERE status = 'succeeded' AND attempts = 2",
            )
            .get().n,
        2,
    );
    assert.equal(
        env.DB.sqlite.prepare('SELECT count(*) n FROM _serveros_queue').get().n,
        0,
    );
});

void test('a failed webhook batch leaves no partially queued jobs', async (t) => {
    const store = database(t);
    const queue = durableQueue(store.db, async () => {});
    const circular = {};
    circular.self = circular;
    await assert.rejects(
        queue.sendBatch([
            { body: { deliveryId: 'first' } },
            { body: circular },
        ]),
    );
    assert.equal(
        store.db.sqlite.prepare('SELECT count(*) n FROM _serveros_queue').get()
            .n,
        0,
    );
});

void test('upstream API authenticates, sends through SMTP once, and keeps email, contacts and scheduled jobs locally', async (t) => {
    const store = database(t);
    const messages = [];
    const smtp = new SMTPServer({
        disabledCommands: ['AUTH', 'STARTTLS'],
        onData(stream, session, done) {
            let raw = '';
            stream.on('data', (chunk) => {
                raw += chunk;
            });
            stream.on('end', () => {
                messages.push({ raw, envelope: session.envelope });
                done();
            });
        },
    });
    await new Promise((resolve) => smtp.listen(0, '127.0.0.1', resolve));
    t.after(() => new Promise((resolve) => smtp.close(resolve)));
    const EMAIL = smtpBinding({
        SMTP_HOST: '127.0.0.1',
        SMTP_PORT: String(smtp.server.address().port),
        SMTP_REQUIRE_TLS: 'false',
    });
    t.after(() => EMAIL.close());
    const env = {
        DB: store.db,
        EMAIL,
        ADMIN_TOKEN: 'test-admin-token-'.repeat(4),
        PUBLIC_URL: 'https://mail.example.com',
    };
    env.WEBHOOK_QUEUE = durableQueue(store.db, (batch) =>
        worker.queue(batch, env),
    );
    const pending = [];
    const ctx = {
        waitUntil: (promise) => pending.push(promise),
        passThroughOnException() {},
    };
    const request = (path, body, extra = {}) =>
        worker.fetch(
            new Request(`https://mail.example.com${path}`, {
                method: body ? 'POST' : 'GET',
                headers: {
                    Authorization: `Bearer ${env.ADMIN_TOKEN}`,
                    'Content-Type': 'application/json',
                    ...extra,
                },
                ...(body ? { body: JSON.stringify(body) } : {}),
            }),
            env,
            ctx,
        );

    const unauthorized = await worker.fetch(
        new Request('https://mail.example.com/contacts'),
        env,
        ctx,
    );
    assert.equal(unauthorized.status, 401);
    const body = {
        from: 'Example <sender@example.com>',
        to: ['reader@example.com'],
        subject: 'Local SMTP proof',
        text: 'Hello from OrangePost',
    };
    const first = await request('/emails', body, {
        'Idempotency-Key': 'one-send',
    });
    assert.equal(first.status, 200, await first.clone().text());
    const sent = await first.json();
    const repeat = await request('/emails', body, {
        'Idempotency-Key': 'one-send',
    });
    assert.deepEqual(await repeat.json(), sent);
    assert.equal(messages.length, 1);
    assert.match(messages[0].raw, /Subject: Local SMTP proof/);
    assert.equal(messages[0].envelope.mailFrom.address, 'sender@example.com');
    assert.equal(messages[0].envelope.rcptTo[0].address, 'reader@example.com');
    const email = await store.db
        .prepare('SELECT message_id, sent_at FROM emails WHERE id = ?')
        .bind(sent.id)
        .first();
    assert.ok(email.message_id);
    assert.ok(email.sent_at);
    const contact = await request('/contacts', {
        email: 'reader@example.com',
        first_name: 'Reader',
    });
    assert.equal(contact.status, 201, await contact.clone().text());
    const scheduled = await request('/emails', {
        ...body,
        scheduled_at: new Date(Date.now() + 120000).toISOString(),
    });
    assert.equal(scheduled.status, 200, await scheduled.clone().text());
    const id = (await scheduled.json()).id;
    assert.equal(
        (
            await store.db
                .prepare('SELECT status FROM emails WHERE id = ?')
                .bind(id)
                .first()
        ).status,
        'scheduled',
    );
    // Move time forward in the stored job and run the actual upstream scheduled handler.
    await store.db
        .prepare('UPDATE emails SET scheduled_at = ? WHERE id = ?')
        .bind(new Date(Date.now() - 1000).toISOString(), id)
        .run();
    await worker.scheduled({ scheduledTime: Date.now() }, env, ctx);
    await Promise.all(pending);
    assert.equal(messages.length, 2);
    assert.ok(
        await store.db
            .prepare('SELECT sent_at FROM emails WHERE id = ?')
            .bind(id)
            .first('sent_at'),
    );
    console.log(
        'SMTP accepted 2 messages; idempotency prevented duplicate delivery; scheduled email sent by upstream cron.',
    );
});
