import { serve } from '@hono/node-server';
import { serveStatic } from '@hono/node-server/serve-static';
import { Hono } from 'hono';
import { mkdirSync } from 'node:fs';
import { openDatabase } from './database.mjs';
import { durableQueue } from './queue.mjs';
import { smtpBinding } from './smtp.mjs';
import worker from '../worker.mjs';

if ((process.env.ADMIN_TOKEN?.length ?? 0) < 32)
    throw new Error('ADMIN_TOKEN must have at least 32 characters');
mkdirSync('/data', { recursive: true });
const DB = openDatabase('/data/orangepost.sqlite', './migrations');
// Cache is an optional optimization in the Worker; read assets directly from SQLite here.
globalThis.caches = {
    default: {
        async match() {
            return undefined;
        },
        async put() {},
        async delete() {
            return false;
        },
    },
};
const EMAIL = smtpBinding(process.env);
const env = { ...process.env, DB, EMAIL };
env.WEBHOOK_QUEUE = durableQueue(DB, (batch) => worker.queue(batch, env));
const pending = new Set();
const context = {
    waitUntil(promise) {
        const task = Promise.resolve(promise)
            .catch((error) => console.error('Background task failed', error))
            .finally(() => pending.delete(task));
        pending.add(task);
    },
    passThroughOnException() {},
};

// Keep API 404/405 responses intact. Only dashboard URLs fall back to index.html.
const app = new Hono();
const api =
    /^\/(emails|audiences|broadcasts|automations|events|chatgpt|templates|assets|suppressions|api-keys|webhooks|domains|stats|contacts|segments|topics|contact-properties|settings|logs|usage|t|u|a|health)(\/|$)/;
app.all('*', async (c, next) =>
    api.test(c.req.path) ? worker.fetch(c.req.raw, env, context) : next(),
);
app.use('*', serveStatic({ root: './dashboard/dist' }));
app.get('*', serveStatic({ path: './dashboard/dist/index.html' }));
const server = serve({ fetch: app.fetch, hostname: '0.0.0.0', port: 8787 });
const queueTimer = setInterval(
    () => context.waitUntil(env.WEBHOOK_QUEUE.drain()),
    1000,
);
let runningCron = false;
const cronTimer = setInterval(() => {
    if (runningCron) return;
    runningCron = true;
    context.waitUntil(
        (async () => {
            try {
                const tasks = [];
                await worker.scheduled({ scheduledTime: Date.now() }, env, {
                    ...context,
                    waitUntil: (task) => tasks.push(task),
                });
                await Promise.all(tasks);
            } catch (error) {
                console.error('Scheduled jobs failed', error);
            } finally {
                runningCron = false;
            }
        })(),
    );
}, 60000);
for (const signal of ['SIGTERM', 'SIGINT'])
    process.on(signal, () => {
        clearInterval(queueTimer);
        clearInterval(cronTimer);
        server.close(async () => {
            await Promise.allSettled(pending);
            EMAIL.close();
            DB.sqlite.close();
            process.exit(0);
        });
    });
