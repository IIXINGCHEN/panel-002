import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import test from 'node:test';
import { buildSync } from 'esbuild';

void test(
    'the shipped image starts, serves the dashboard and API, sends SMTP and persists data',
    { timeout: 600000 },
    async (t) => {
        const context = mkdtempSync(join(tmpdir(), 'orangepost-image-'));
        t.after(() => rmSync(context, { recursive: true, force: true }));
        // Use exactly the files the marketplace sends, including its Dockerfile.
        const files = JSON.parse(
            execFileSync(
                'php',
                [
                    '-r',
                    'echo json_encode((require "resources/service-templates/orangepost.php")["files"], JSON_THROW_ON_ERROR);',
                ],
                { cwd: '../../..', encoding: 'utf8' },
            ),
        );
        for (const [name, content] of Object.entries(files)) {
            mkdirSync(join(context, name, '..'), { recursive: true });
            writeFileSync(join(context, name), content);
        }
        const name = `orangepost-smoke-${randomBytes(6).toString('hex')}`;
        const image = `${name}:test`;
        const volume = `${name}-data`;
        const smtpName = `${name}-smtp`;
        const docker = (...args) =>
            execFileSync('docker', args, { encoding: 'utf8', timeout: 420000 });
        t.after(() => {
            for (const args of [
                ['rm', '-f', name],
                ['rm', '-f', smtpName],
                ['volume', 'rm', volume],
                ['image', 'rm', image],
            ]) {
                try {
                    docker(...args);
                } catch {
                    /* A failure before creation leaves nothing to remove. */
                }
            }
        });
        execFileSync('docker', ['build', '--tag', image, context], {
            stdio: 'inherit',
            timeout: 420000,
        });
        // Share a network namespace with the SMTP fixture, avoiding host gateway or bridge firewall dependencies.
        const fixture = join(context, 'smtp-fixture.cjs');
        buildSync({
            stdin: {
                contents: `
                    const { SMTPServer } = require('smtp-server');
                    const { createServer } = require('node:http');
                    const messages = [];
                    new SMTPServer({
                        disabledCommands: ['AUTH', 'STARTTLS'],
                        onData(stream, session, done) {
                            let raw = '';
                            stream.on('data', chunk => { raw += chunk; });
                            stream.on('end', () => { messages.push({ raw, envelope: session.envelope }); done(); });
                        },
                    }).listen(2525, '0.0.0.0');
                    createServer((req, res) => {
                        res.setHeader('Content-Type', 'application/json');
                        res.end(JSON.stringify(messages));
                    }).listen(2526, '0.0.0.0');
                `,
                resolveDir: process.cwd(),
            },
            bundle: true,
            platform: 'node',
            format: 'cjs',
            outfile: fixture,
        });
        docker(
            'create',
            '--name',
            smtpName,
            '--publish',
            '127.0.0.1::8787',
            '--entrypoint',
            'node',
            image,
            '/tmp/smtp-fixture.cjs',
        );
        docker('cp', fixture, `${smtpName}:/tmp/smtp-fixture.cjs`);
        docker('start', smtpName);
        const received = () =>
            JSON.parse(
                docker(
                    'exec',
                    smtpName,
                    'node',
                    '-e',
                    "fetch('http://127.0.0.1:2526').then(r => r.text()).then(console.log)",
                ),
            );
        for (let attempt = 0; ; attempt++) {
            try {
                received();
                break;
            } catch (error) {
                if (attempt >= 30) throw error;
                await delay(200);
            }
        }
        const token = randomBytes(32).toString('hex');
        docker(
            'run',
            '--detach',
            '--name',
            name,
            '--network',
            `container:${smtpName}`,
            '--mount',
            `type=volume,source=${volume},target=/data`,
            '--env',
            `ADMIN_TOKEN=${token}`,
            '--env',
            'PUBLIC_URL=http://localhost:8787',
            '--env',
            'SMTP_HOST=127.0.0.1',
            '--env',
            'SMTP_PORT=2525',
            '--env',
            'SMTP_REQUIRE_TLS=false',
            image,
        );
        const root = `http://${docker('port', smtpName, '8787/tcp').trim()}`;
        const request = (path, body, authenticated = true, timeout = 30000) =>
            fetch(root + path, {
                method: body ? 'POST' : 'GET',
                headers: {
                    ...(authenticated
                        ? { Authorization: `Bearer ${token}` }
                        : {}),
                    'Content-Type': 'application/json',
                },
                ...(body ? { body: JSON.stringify(body) } : {}),
                signal: AbortSignal.timeout(timeout),
            });
        const healthy = async () => {
            const deadline = Date.now() + 60000;
            while (Date.now() < deadline) {
                try {
                    const response = await request(
                        '/health',
                        undefined,
                        false,
                        1000,
                    );
                    if (response.ok && (await response.json()).ok === true)
                        return;
                } catch {
                    /* The HTTP listener may still be starting. */
                }
                await delay(200);
            }
            throw new Error(
                `Image did not become healthy: ${docker('inspect', '--format', '{{json .State}}', name)} ${docker('logs', name)}`,
            );
        };
        await healthy();
        console.log('PASS image startup and health');
        assert.equal(
            docker('inspect', '--format', '{{.Config.User}}', name).trim(),
            'node',
        );
        const dashboard = await request('/');
        assert.equal(dashboard.status, 200);
        const html = await dashboard.text();
        assert.match(html, /<html/);
        const script = html.match(/src="([^"]+\.js)"/);
        assert.ok(script, 'dashboard must reference a built script');
        assert.equal((await request(script[1])).status, 200);
        assert.equal((await request('/dashboard/deep-link')).status, 200);
        assert.equal(
            (await request('/contacts', undefined, false)).status,
            401,
        );
        const missing = await request('/contacts/does-not-exist');
        assert.equal(missing.status, 404);
        assert.match(missing.headers.get('content-type'), /application\/json/);
        console.log(
            'PASS dashboard, built asset, SPA fallback, API authentication and 404',
        );
        const sent = await request('/emails', {
            from: 'sender@example.com',
            to: ['reader@example.com'],
            subject: 'Shipped image SMTP proof',
            text: 'Hello from the shipped image',
        });
        assert.equal(sent.status, 200, await sent.clone().text());
        const messages = received();
        assert.equal(messages.length, 1);
        assert.match(messages[0].raw, /Subject: Shipped image SMTP proof/);
        assert.equal(
            messages[0].envelope.rcptTo[0].address,
            'reader@example.com',
        );
        const created = await request('/contacts', {
            email: 'persistent@example.com',
        });
        assert.equal(created.status, 201, await created.clone().text());
        docker('restart', name);
        await healthy();
        const contacts = await request('/contacts');
        assert.equal(contacts.status, 200);
        assert.match(await contacts.text(), /persistent@example.com/);
        console.log(
            'PASS shipped image: non-root startup, /health, dashboard and built asset, SPA fallback, API auth/404, SMTP delivery, persistence after restart.',
        );
    },
);
