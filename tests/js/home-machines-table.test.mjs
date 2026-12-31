import assert from 'node:assert/strict';
import { resolve } from 'node:path';
import test from 'node:test';
import vue from '@vitejs/plugin-vue';
import { App as InertiaApp } from '@inertiajs/vue3';
import { i18nVue } from 'laravel-vue-i18n';
import { JSDOM } from 'jsdom';
import { createServer } from 'vite';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';

const machine = (id, name, overrides = {}) => ({
    id,
    name,
    provider: 'Hetzner',
    region: 'Falkenstein',
    environment: 'production',
    connection: 'online',
    cpu: 13,
    memory: 28,
    disk: 45,
    services: [],
    total: 0,
    running: 0,
    failing: 0,
    securityUpdates: 0,
    updatesChecked: true,
    lastBackupAt: null,
    ...overrides,
});

const machines = [
    machine(1, 'northwind-production-eu-central-01', {
        securityUpdates: 4,
    }),
    machine(2, 'edge-web-01', {
        provider: 'DigitalOcean',
        region: 'San Francisco',
        securityUpdates: 1,
    }),
    machine(3, 'northwind-web-02', { region: 'London' }),
    machine(4, 'build-runner-04', {
        provider: 'Vultr',
        region: 'Helsinki',
        updatesChecked: false,
    }),
    machine(5, 'staging-db-02', {
        provider: 'DigitalOcean',
        region: 'Amsterdam',
        connection: 'offline',
        total: 7,
        running: 7,
    }),
];

const clean = (text) => text.replace(/\s+/g, ' ').trim();

const render = async () => {
    const vite = await createServer({
        configFile: false,
        envDir: false,
        plugins: [vue()],
        resolve: { alias: { '@': resolve('resources/js') } },
        server: { middlewareMode: true, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true },
    });
    try {
        const { default: HomeInfra } = await vite.ssrLoadModule(
            '/resources/js/components/home/HomeInfra.vue',
        );
        const app = createSSRApp({
            render: () =>
                h(InertiaApp, {
                    initialComponent: HomeInfra,
                    initialPage: {
                        component: 'Home',
                        props: {
                            infra: { machines, more: 0 },
                            slug: 'northwind',
                        },
                        url: '/northwind',
                        version: null,
                    },
                }),
        });
        app.use(i18nVue, { lang: 'en', resolve: () => ({}) });
        return await renderToString(app);
    } finally {
        await vite.close();
    }
};

const table = async () => {
    const { document } = new JSDOM(await render()).window;
    const root = document.querySelector('[role="table"]');
    const rows = [...root.querySelectorAll('[role="row"]')];
    const headings = [
        ...rows[0].querySelectorAll(':scope > [role="columnheader"]'),
    ];
    const body = rows.slice(1).map((row) => ({
        row,
        cells: [...row.querySelectorAll(':scope > [role="cell"]')],
    }));
    const rowFor = (name) =>
        body.find(({ cells }) => clean(cells[0].textContent).includes(name));
    const placeText = (cell) => {
        const copy = cell.cloneNode(true);
        copy.querySelectorAll('svg, img').forEach((icon) => icon.remove());
        return clean(copy.textContent);
    };
    const updatesText = (cell) =>
        [...cell.querySelectorAll('span')]
            .filter(
                (span) => span.children.length === 0 && clean(span.textContent),
            )
            .map((span) => clean(span.textContent));
    return { headings, body, rowFor, placeText, updatesText };
};

await test('the Machines table keeps the wording, place names, offline row and six columns', async () => {
    const { headings, body, rowFor, placeText, updatesText } = await table();

    assert.equal(headings.length, 6);
    assert.equal(body.length, machines.length);
    for (const { cells } of body) {
        assert.equal(cells.length, headings.length);
    }

    assert.deepEqual(
        updatesText(rowFor('northwind-production-eu-central-01').cells[4]),
        ['4 security', '4 security updates'],
    );
    assert.deepEqual(updatesText(rowFor('edge-web-01').cells[4]), [
        '1 security',
        '1 security update',
    ]);
    assert.deepEqual(updatesText(rowFor('northwind-web-02').cells[4]), [
        'No security updates',
    ]);
    assert.deepEqual(updatesText(rowFor('build-runner-04').cells[4]), [
        'Not checked yet',
    ]);

    for (const machine of machines) {
        const where = rowFor(machine.name).cells[1];
        const place = machine.region ?? machine.provider ?? '–';
        assert.equal(where.getAttribute('title'), place);
        assert.equal(placeText(where), place);
    }

    const offline = rowFor('staging-db-02');
    assert.equal(clean(offline.cells[2].textContent), '–');
    assert.equal(
        offline.cells[2].getAttribute('title'),
        'No readings while it’s offline',
    );
    assert.equal(clean(offline.cells[3].textContent), '7 services');
    assert.doesNotMatch(offline.row.textContent, /%|CPU|Memory|Disk/);
});
