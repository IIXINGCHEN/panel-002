import { randomUUID } from 'node:crypto';

// Jobs survive process restarts. One process drains them, with upstream retry delays.
export function durableQueue(db, handler, { now = Date.now } = {}) {
    db.sqlite.exec(`CREATE TABLE IF NOT EXISTS _serveros_queue (
        id TEXT PRIMARY KEY, body TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
        available_at INTEGER NOT NULL, dead INTEGER NOT NULL DEFAULT 0
    )`);
    db.sqlite.exec(
        'CREATE INDEX IF NOT EXISTS _serveros_queue_due ON _serveros_queue (dead, available_at)',
    );
    // Terminal jobs keep their payload for seven days after the final attempt.
    const deadRetention = 7 * 24 * 60 * 60 * 1000;
    let draining = false;
    function enqueue(messages) {
        db.sqlite.exec('BEGIN IMMEDIATE');
        try {
            const insert = db.sqlite.prepare(
                'INSERT INTO _serveros_queue (id, body, available_at) VALUES (?, ?, ?)',
            );
            for (const message of messages) {
                insert.run(
                    randomUUID(),
                    JSON.stringify(message.body),
                    now() + (message.delaySeconds ?? 0) * 1000,
                );
            }
            db.sqlite.exec('COMMIT');
        } catch (error) {
            db.sqlite.exec('ROLLBACK');
            throw error;
        }
    }
    return {
        async send(body, options = {}) {
            enqueue([{ body, ...options }]);
        },
        async sendBatch(messages) {
            enqueue(messages);
        },
        async drain() {
            if (draining) return;
            draining = true;
            try {
                db.sqlite
                    .prepare(
                        'DELETE FROM _serveros_queue WHERE dead = 1 AND available_at <= ?',
                    )
                    .run(now() - deadRetention);
                const jobs = db.sqlite
                    .prepare(
                        'SELECT * FROM _serveros_queue WHERE dead = 0 AND available_at <= ? ORDER BY available_at LIMIT 25',
                    )
                    .all(now());
                for (const job of jobs) {
                    const attempts = job.attempts + 1;
                    let acknowledged = false;
                    let delaySeconds = 30;
                    const message = {
                        id: job.id,
                        body: JSON.parse(job.body),
                        attempts,
                        timestamp: new Date(job.available_at),
                        ack() {
                            acknowledged = true;
                        },
                        retry(options = {}) {
                            acknowledged = false;
                            delaySeconds = options.delaySeconds ?? 30;
                        },
                    };
                    try {
                        await handler({
                            queue: 'outbox-webhooks',
                            messages: [message],
                        });
                    } catch (error) {
                        console.error('Webhook queue failed', error);
                    }
                    if (acknowledged)
                        db.sqlite
                            .prepare('DELETE FROM _serveros_queue WHERE id = ?')
                            .run(job.id);
                    else
                        db.sqlite
                            .prepare(
                                'UPDATE _serveros_queue SET attempts = ?, available_at = ?, dead = ? WHERE id = ?',
                            )
                            .run(
                                attempts,
                                attempts >= 9
                                    ? now()
                                    : now() + delaySeconds * 1000,
                                attempts >= 9 ? 1 : 0,
                                job.id,
                            );
                }
            } finally {
                draining = false;
            }
        },
    };
}
