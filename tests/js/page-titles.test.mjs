import assert from 'node:assert/strict';
import { resolve } from 'node:path';
import test from 'node:test';
import vue from '@vitejs/plugin-vue';
import { App as InertiaApp } from '@inertiajs/vue3';
import { i18nVue } from 'laravel-vue-i18n';
import { createServer } from 'vite';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';

const viteFor = async (t) => {
    const vite = await createServer({
        configFile: false,
        envDir: false,
        plugins: [vue()],
        resolve: { alias: { '@': resolve('resources/js') } },
        server: { middlewareMode: true, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true },
    });
    t.after(() => vite.close());

    return vite;
};

const load = async (vite, path) =>
    (await vite.ssrLoadModule(`/resources/js/${path}`)).default;

const plain = (html) =>
    html
        .replace(/<!--[\s\S]*?-->/g, '')
        .replace(/<[^>]+>/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

const headings = (html) =>
    [...html.matchAll(/<h1\b([^>]*)>([\s\S]*?)<\/h1>/g)].map(
        ([, attrs, body]) => ({
            text: plain(body),
            srOnly: /\bsr-only\b/.test(attrs),
        }),
    );

const buttons = (html) =>
    [...html.matchAll(/<button\b[^>]*>([\s\S]*?)<\/button>/g)].map(([, body]) =>
        plain(body),
    );

const render = async (component, props, slots = {}) => {
    const app = createSSRApp({ render: () => h(component, props, slots) });
    app.use(i18nVue, { lang: 'en', resolve: () => ({}) });
    return renderToString(app);
};

const workspace = { name: 'Northwind Lab', slug: 'northwind-lab' };

const inertia = (design) => ({
    auth: {
        user: { dashboard_design: design === 'new' ? 'new' : null },
    },
    workspace,
    docsUrl: 'https://docs.serveros.test',
    brand: {
        source: 'https://github.com/serveroshq/panel',
        roadmap: 'https://serveros.com/roadmap',
    },
});

const renderPage = async (component, props, design) => {
    const app = createSSRApp({
        render: () =>
            h(InertiaApp, {
                initialComponent: component,
                initialPage: {
                    component: 'Page',
                    props: { ...inertia(design), ...props },
                    url: '/northwind-lab',
                    version: null,
                },
            }),
    });
    app.use(i18nVue, { lang: 'en', resolve: () => ({}) });
    return renderToString(app);
};

await test('WorkspacePage shows the title, intro and action quiet asks for', async (t) => {
    const vite = await viteFor(t);
    const WorkspacePage = await load(
        vite,
        'components/workspace/WorkspacePage.vue',
    );
    const slots = {
        default: () => h('p', 'Page body'),
        actions: () => h('button', 'Do it'),
    };
    const props = { title: 'Logs', description: 'Every line' };

    const visible = await render(WorkspacePage, props, slots);
    assert.deepEqual(headings(visible), [{ text: 'Logs', srOnly: false }]);
    assert.match(plain(visible), /Every line/);
    assert.deepEqual(buttons(visible), ['Do it']);
    assert.match(plain(visible), /Page body/);

    const quiet = await render(WorkspacePage, { ...props, quiet: true }, slots);
    assert.deepEqual(headings(quiet), [{ text: 'Logs', srOnly: true }]);
    assert.doesNotMatch(plain(quiet), /Every line/);
    assert.deepEqual(buttons(quiet), []);
    assert.match(plain(quiet), /Page body/);

    const quietIntro = await render(
        WorkspacePage,
        { ...props, quiet: true, quietIntro: true },
        slots,
    );
    assert.deepEqual(headings(quietIntro), [{ text: 'Logs', srOnly: true }]);
    assert.match(plain(quietIntro), /Every line/);
    assert.deepEqual(buttons(quietIntro), ['Do it']);
});

const steps = [
    'machine',
    'service',
    'monitor',
    'backups',
    'agent',
    'members',
    'security',
].map((key) => ({
    key,
    title: key,
    body: 'Step body',
    href: `/northwind-lab/${key}`,
    done: false,
}));

const pages = [
    {
        name: 'Help',
        path: 'pages/workspace/Help.vue',
        heading: 'Help',
        intro: 'Stuck on something? Ask AI, read the docs or ask the people who make ServerOS.',
        props: { workspace },
    },
    {
        name: 'Setup guide',
        path: 'pages/workspace/SetupGuide.vue',
        heading: 'Setup guide',
        intro: 'Seven steps for a new workspace. Do them in any order.',
        props: {
            workspace,
            guide: {
                groups: [
                    {
                        key: 'connect',
                        title: 'Connect your servers',
                        steps,
                    },
                ],
            },
            hidden: false,
            results: {},
            discordUrl: null,
        },
    },
    {
        name: 'Config as code',
        path: 'pages/workspace/code/WorkspaceCode.vue',
        heading: 'Your setup as files',
        intro: 'ServerOS writes down what runs on your machines as YAML files',
        props: {
            workspace,
            code: {
                files: [{ path: 'servers.yml', lines: ['project: test'] }],
                machines: 1,
                services: 0,
                monitors: 0,
                projects: 0,
                secrets: 0,
                open: null,
            },
            github: {
                enabled: false,
                connected: false,
                account: null,
                connectUrl: null,
            },
            repository: null,
            defaults: { branch: 'main', folder: '' },
            canManage: false,
            needsLook: [],
        },
    },
    {
        name: 'Fixes',
        path: 'pages/workspace/Fixes.vue',
        heading: 'Fixes',
        intro: 'The agent reads a machine’s logs and state, explains what’s wrong and proposes a fix. Nothing runs until you approve it.',
        props: {
            fixes: [],
            selected: null,
            machines: [],
            can: { start: true },
            twoFactor: true,
            planAllows: true,
            allowed: [],
            allowance: { used: 0, limit: 10 },
        },
    },
];

await test('the four pages hide their title on the new dashboard only', async (t) => {
    const vite = await viteFor(t);
    for (const entry of pages) {
        const component = await load(vite, entry.path);

        for (const design of ['new', 'original']) {
            const html = await renderPage(component, entry.props, design);
            const label = `${entry.name} on ${design}`;
            const found = headings(html);

            assert.equal(found.length, 1, `${label}: one h1`);
            assert.equal(found[0].text, entry.heading, `${label}: h1 text`);
            assert.equal(
                found[0].srOnly,
                design === 'new',
                `${label}: sr-only only on the new dashboard`,
            );
            assert.ok(
                plain(html).includes(entry.intro),
                `${label}: intro text`,
            );

            if (entry.name === 'Fixes') {
                assert.ok(
                    buttons(html).includes('Look into something'),
                    `${label}: Fixes action button`,
                );
            }
        }
    }
});
