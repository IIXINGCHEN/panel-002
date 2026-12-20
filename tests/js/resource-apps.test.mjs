import assert from 'node:assert/strict';
import { resolve } from 'node:path';
import test from 'node:test';
import vue from '@vitejs/plugin-vue';
import { i18nVue } from 'laravel-vue-i18n';
import { createServer } from 'vite';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';

await test('the resource cell shows one app by name and a count for several apps', async (t) => {
    const vite = await createServer({
        configFile: false,
        envDir: false,
        plugins: [vue()],
        resolve: { alias: { '@': resolve('resources/js') } },
        server: { middlewareMode: true, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true },
    });
    t.after(() => vite.close());
    const { default: ResourceApps } = await vite.ssrLoadModule(
        '/resources/js/components/projects/ResourceApps.vue',
    );
    const render = (...names) => {
        const links = names.map((name, id) => ({
            other: name
                ? { id, name, image: 'node:22', icon: '/' + id + '.png' }
                : undefined,
        }));
        const app = createSSRApp(ResourceApps, { name: 'data', links });
        app.use(i18nVue, { lang: 'en', resolve: () => ({}) });
        return renderToString(app);
    };
    assert.match(await render(), /–/);
    const one = await render('storefront', null);
    assert.match(one, /storefront/);
    assert.doesNotMatch(one, /<button/);
    const two = await render('storefront', 'worker');
    assert.match(two, /Used by 2 apps/);
    const many = await render('storefront', 'worker', 'reports', 'admin');
    assert.match(many, /aria-haspopup="dialog"/);
    assert.match(many, /Used by 4 apps/);
    assert.doesNotMatch(many, /storefront|worker|reports|admin/);
    assert.equal(many.match(/<img /g)?.length, 3);
});
