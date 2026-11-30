import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { chromium } from 'playwright';

const read = (path) => readFile(new URL(path, import.meta.url), 'utf8');
const template = await read(
    '../../resources/views/ai-plus/agent-workspace/agent-builder.blade.php',
);
const script = await read('../../public/js/agent-builder.js');
const css = await read('../../public/css/agent-builder.css');
const html = template
    .slice(
        template.indexOf('<main'),
        template.indexOf('</main>') + '</main>'.length,
    )
    .replace(/data-reply-url="[^"]+"/, 'data-reply-url="/reply"')
    .replace(/data-create-url="[^"]+"/, 'data-create-url="/create"');

test('keeps a selected document through drafting and saves without asking for another upload', async (t) => {
    const browser = await chromium.launch();
    t.after(() => browser.close());
    const page = await browser.newPage({
        viewport: { width: 390, height: 840 },
    });

    page.setDefaultTimeout(5000);
    let usedFile = false;
    let calls = 0;
    await page.route('http://builder.test/**', async (route) => {
        const { pathname } = new URL(route.request().url());
        if (pathname === '/reply') {
            calls++;
            if (calls === 1) {
                return route.fulfill({
                    json: {
                        reply: 'Please attach the leave policy.',
                        receipts: [],
                        sources: [],
                        draft: null,
                        revision: null,
                    },
                });
            }
            assert.match(route.request().postData(), /leave-policy\.txt/);
            return route.fulfill({
                json: {
                    reply: 'Your draft is ready.',
                    receipts: ['file-1'],
                    revision: 'revision-1',
                    sources: [
                        {
                            id: 'file-1',
                            name: 'leave-policy.txt',
                            readable: true,
                        },
                    ],
                    draft: {
                        title: 'Leave Assistant',
                        description: 'Explains leave policy.',
                        system_prompt: 'Read the approved policy.',
                        group_label: 'School Operations',
                        category_label: 'HR & Staff Support',
                        knowledge_ids: ['file-1'],
                    },
                },
            });
        }
        if (pathname === '/create') {
            const body = route.request().postData();
            usedFile =
                /knowledge\[file-1\]/.test(body) &&
                /Test policy content/.test(body);
            return route.fulfill({
                status: 201,
                json: {
                    chat_url: '/chat',
                    knowledge: [{ name: 'leave-policy.txt', indexed: true }],
                },
            });
        }
        return route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `<!doctype html><meta name="csrf-token" content="test"><style>${css}</style>${html}<script>${script}</script>`,
        });
    });
    await page.goto('http://builder.test/');
    await page
        .getByLabel('What should your Agent do?')
        .fill('Create a staff leave Agent.');
    await page.getByRole('button', { name: 'Send' }).click();
    await page.getByText('Please attach the leave policy.').waitFor();

    await page.locator('#builder-files').setInputFiles({
        name: 'leave-policy.txt',
        mimeType: 'text/plain',
        buffer: Buffer.from('Test policy content'),
    });
    await page.getByRole('button', { name: 'Send' }).click();
    await page.getByRole('heading', { name: 'Leave Assistant' }).waitFor();
    await page.getByText('leave-policy.txt · Text found').waitFor();
    assert.equal(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
        true,
    );
    await page.getByRole('button', { name: 'Create Agent' }).click();
    await page.getByText('leave-policy.txt · Indexed').waitFor();
    assert.equal(
        await page
            .getByRole('link', { name: 'Open Agent chat' })
            .getAttribute('href'),
        '/chat',
    );
    assert.equal(usedFile, true);
});
