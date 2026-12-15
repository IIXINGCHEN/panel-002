import { DatabaseSync } from 'node:sqlite';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

// The subset of D1 used by the pinned OrangePost release, backed by local SQLite.
export function openDatabase(filename, migrations) {
    const sqlite = new DatabaseSync(filename);
    sqlite.exec(
        'PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000',
    );
    sqlite.exec(
        'CREATE TABLE IF NOT EXISTS _serveros_migrations (name TEXT PRIMARY KEY)',
    );
    for (const name of readdirSync(migrations)
        .filter((name) => name.endsWith('.sql'))
        .sort()) {
        if (
            sqlite
                .prepare('SELECT 1 FROM _serveros_migrations WHERE name = ?')
                .get(name)
        )
            continue;
        sqlite.exec('BEGIN IMMEDIATE');
        try {
            sqlite.exec(readFileSync(join(migrations, name), 'utf8'));
            sqlite
                .prepare('INSERT INTO _serveros_migrations VALUES (?)')
                .run(name);
            sqlite.exec('COMMIT');
        } catch (error) {
            sqlite.exec('ROLLBACK');
            throw error;
        }
    }

    function prepare(sql, values = []) {
        function execute(method) {
            const statement = sqlite.prepare(sql);
            // SQLite's ?1 parameters are named bindings in node:sqlite.
            const args = /\?[1-9]/.test(sql)
                ? [
                      Object.fromEntries(
                          values.map((value, i) => [String(i + 1), value]),
                      ),
                  ]
                : values;
            return statement[method](...args);
        }
        return {
            bind: (...args) =>
                prepare(
                    sql,
                    args.map((value) =>
                        value instanceof ArrayBuffer
                            ? new Uint8Array(value)
                            : value,
                    ),
                ),
            async first(column) {
                const row = execute('get');
                return column ? (row?.[column] ?? null) : (row ?? null);
            },
            async all() {
                return this.execute();
            },
            async run() {
                return this.execute();
            },
            execute() {
                const before = sqlite
                    .prepare('SELECT total_changes() n')
                    .get().n;
                const results = execute('all');
                const changes =
                    sqlite.prepare('SELECT total_changes() n').get().n - before;
                return { success: true, results, meta: { changes } };
            },
        };
    }

    return {
        sqlite,
        prepare,
        async batch(statements) {
            sqlite.exec('BEGIN IMMEDIATE');
            try {
                const results = statements.map((statement) =>
                    statement.execute(),
                );
                sqlite.exec('COMMIT');
                return results;
            } catch (error) {
                sqlite.exec('ROLLBACK');
                throw error;
            }
        },
    };
}
