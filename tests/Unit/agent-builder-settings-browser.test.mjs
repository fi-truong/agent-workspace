import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { chromium } from 'playwright';

const read = (path) => readFile(new URL(path, import.meta.url), 'utf8');

test('lets an admin choose multiple testers and submits only the selected accounts', async (t) => {
    const adminView = await read(
        '../../resources/views/admin/agent-builder/index.blade.php',
    );
    const picker = adminView
        .slice(
            adminView.indexOf('<div class="form-group builder-test-accounts"'),
            adminView.indexOf(
                "    @include('admin.partials.field-error', ['field' => 'enabled'])",
            ),
        )
        .replace(/data-search-url="[^"]+"/, 'data-search-url="/test-accounts"')
        .replace(/^[ \t]*@.*$/gm, '')
        .replace(/\{\{ \$tester->id \}\}/g, '1')
        .replace(/\{\{ \$tester->name \}\}/g, 'Original Tester')
        .replace(/\{\{ \$tester->email \}\}/g, 'original@example.test')
        .replace(/^.*\$messages\[0\].*$/m, '');
    const adminScript = await read('../../public/js/admin-agent-builder.js');
    const browser = await chromium.launch();
    t.after(() => browser.close());
    const page = await browser.newPage({
        viewport: { width: 390, height: 840 },
    });
    page.setDefaultTimeout(5000);

    const users = [
        { id: 1, name: 'Original Tester', email: 'original@example.test' },
        { id: 2, name: 'Second Tester', email: 'second@example.test' },
        { id: 3, name: 'Third Tester', email: 'third@example.test' },
    ];
    const queries = [];
    let saved;
    await page.route('http://admin-builder.test/**', (route) => {
        const url = new URL(route.request().url());

        if (url.pathname === '/test-accounts') {
            queries.push(url.searchParams.get('q'));

            return route.fulfill({ json: { users } });
        }

        if (url.pathname === '/save') {
            saved = new URLSearchParams(route.request().postData());

            return route.fulfill({ body: 'Saved' });
        }

        return route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `<!doctype html><form method="post" action="/save">${picker}<button>Save access settings</button></form><script>${adminScript}</script>`,
        });
    });

    await page.goto('http://admin-builder.test/');
    const search = page.getByRole('searchbox', { name: 'Test accounts' });
    const results = page.locator('#builder-tester-results');
    const list = page.getByRole('list', { name: 'Selected test accounts' });
    await search.fill('Second');
    await search.press('Enter');
    await results.getByRole('button', { name: /Second Tester/ }).click();
    assert.equal(await list.getByRole('listitem').count(), 2);
    await search.fill('third@example.test');
    await results.getByRole('button', { name: /Third Tester/ }).waitFor();
    assert.equal(
        await results.getByRole('button', { name: /Second Tester/ }).count(),
        0,
    );
    await results.getByRole('button', { name: /Third Tester/ }).click();
    await list.getByRole('button', { name: 'Remove Original Tester' }).click();
    await page.getByRole('button', { name: 'Save access settings' }).click();
    await page.getByText('Saved', { exact: true }).waitFor();

    assert.deepEqual(queries, ['Second', 'third@example.test']);
    assert.equal(saved.get('tester_list_present'), '1');
    assert.deepEqual(saved.getAll('tester_ids[]'), ['2', '3']);
});
