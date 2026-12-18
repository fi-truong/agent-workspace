import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { chromium } from 'playwright';

const read = (path) =>
    readFile(new URL('../../' + path, import.meta.url), 'utf8');
const [
    typography,
    aiPlus,
    image,
    presentation,
    workspace,
    sections,
    agents,
    chat,
    themes,
    imageScript,
    imageView,
] = await Promise.all([
    read('public/css/lsts-typography.css'),
    read('public/css/ai-plus.css'),
    read('public/css/image-workspace.css'),
    read('public/css/lsts-ai-plus.css'),
    read('public/css/lsts-agent-workspace.css'),
    read('public/css/lsts-ai-sections.css'),
    read('resources/views/ai-plus/agent-workspace/agents/index.blade.php'),
    read('resources/views/ai-plus/agent-workspace/index.blade.php'),
    read('resources/views/partials/theme-switcher.blade.php'),
    read('public/js/image-workspace.js'),
    read('resources/views/ai-plus/agent-workspace/images/index.blade.php'),
]);
const base = typography + aiPlus;
const styles = (markup) =>
    [...markup.matchAll(/<style>([\s\S]*?)<\/style>/g)]
        .map((match) => match[1])
        .join('\n');
const imageComposer = imageView
    .match(/<form class="image-composer"[\s\S]+?<\/form>/)[0]
    .replace(
        /@foreach[\s\S]+?@endforeach/,
        '<option data-supports-edits="false">Flare — Fast</option><option data-supports-edits="true">Sunburst — Precise</option>',
    )
    .replace(/@include\([^\n]+?\) /, '');

async function pageFor(t, width) {
    const browser = await chromium.launch({ headless: true });
    t.after(() => browser.close());

    return browser.newPage({ viewport: { width, height: 740 } });
}

test('keeps the homepage account controls readable in Orange and Burgundy', async (t) => {
    const page = await pageFor(t, 1024);
    await page.setContent(
        `<style>${base}${presentation}</style><body class="lsts-ai-ui lsts-ai-home">
            <div class="crumbbar"><div class="wrap"><div class="role-pill role-pill-account">
                <a href="#" class="role-pill-link"><span class="dot"></span>Viewing as: Example User</a>
                <a href="#" class="admin-panel-link">Admin Panel</a>
                <form class="header-logout-form"><button class="header-logout-btn">Logout</button></form>
            </div></div></div></body>`,
    );

    const contrast = (control) =>
        control.evaluate((element) => {
            const luminance = (color) => {
                const [red, green, blue] = color
                    .match(/[\d.]+/g)
                    .map((value) => {
                        const channel = Number(value) / 255;

                        return channel <= 0.04045
                            ? channel / 12.92
                            : ((channel + 0.055) / 1.055) ** 2.4;
                    });

                return red * 0.2126 + green * 0.7152 + blue * 0.0722;
            };
            const background = element.matches('.role-pill-link')
                ? element.closest('.role-pill')
                : element;
            const text = luminance(getComputedStyle(element).color);
            const surface = luminance(
                getComputedStyle(background).backgroundColor,
            );

            return (
                (Math.max(text, surface) + 0.05) /
                (Math.min(text, surface) + 0.05)
            );
        });

    for (const theme of ['orange', 'burgundy']) {
        await page.evaluate((value) => {
            document.documentElement.dataset.theme = value;
        }, theme);

        for (const selector of [
            '.role-pill-link',
            '.admin-panel-link',
            '.header-logout-btn',
        ]) {
            const control = page.locator(selector);
            assert.ok((await contrast(control)) >= 4.5, `${theme} ${selector}`);
            await control.hover();
            assert.ok(
                (await contrast(control)) >= 4.5,
                `${theme} ${selector} hover`,
            );
        }
    }
});

for (const [
    theme,
    heading,
    surface,
    selected = heading,
    selectedText = 'rgb(255, 255, 255)',
] of [
    [
        'teal',
        'rgb(176, 237, 225)',
        'rgb(16, 31, 30)',
        'rgb(159, 225, 208)',
        'rgb(16, 31, 30)',
    ],
    ['orange', 'rgb(191, 72, 0)', 'rgb(255, 248, 241)'],
    ['burgundy', 'rgb(107, 31, 58)', 'rgb(251, 245, 246)'],
]) {
    test(`uses the ${theme} palette for headings and selected navigation`, async (t) => {
        const page = await pageFor(t, 1024);
        await page.setContent(`
        <html data-theme="${theme}">
        <style>${base}${styles(agents)}${presentation}${workspace}${sections}</style>
        <body class="lsts-ai-ui">
            <div class="lsts-ai-home">
                <header class="hero"><h1 class="title">LSTS AI+</h1></header>
                <a class="card" href="#">Open Agent Workspace</a>
            </div>
            <div class="lsts-ai-agents">
                <nav class="workspace-tabs">
                    <a class="ws-tab" href="#">Chat</a>
                    <a class="ws-tab active" href="#">Agents</a>
                </nav>
                <h1 class="page-title">My Agents</h1>
            </div>
            <div class="lsts-ai-catalog lsts-section-shell">
                <aside class="lsts-section-sidebar">
                    <nav class="lsts-section-nav">
                        <a href="#" aria-current="page">Prompt Library</a>
                    </nav>
                </aside>
                <div class="lsts-section-content">
                    <header class="page-header"><h1>Prompt Library</h1></header>
                </div>
            </div>
        </body>
        </html>
    `);

        const computed = (selector, property) =>
            page
                .locator(selector)
                .evaluate(
                    (element, key) => getComputedStyle(element)[key],
                    property,
                );

        for (const selector of ['.hero h1', '.page-title', '.page-header h1']) {
            assert.equal(await computed(selector, 'color'), heading, selector);
        }

        for (const selector of [
            '.ws-tab.active',
            '.lsts-section-nav [aria-current]',
        ]) {
            assert.equal(
                await computed(selector, 'backgroundColor'),
                selected,
                selector,
            );
            assert.equal(
                await computed(selector, 'color'),
                selectedText,
                selector,
            );
        }

        assert.equal(
            await computed('.ws-tab:not(.active)', 'backgroundColor'),
            'rgba(0, 0, 0, 0)',
        );
        assert.equal(await computed('body', 'backgroundColor'), surface);

        if (theme === 'teal') {
            const layers = await Promise.all(
                ['body', '.lsts-section-sidebar', '.card', '.hero'].map(
                    (selector) => computed(selector, 'backgroundColor'),
                ),
            );

            assert.deepEqual(layers, [
                'rgb(16, 31, 30)',
                'rgb(23, 45, 42)',
                'rgb(32, 59, 54)',
                'rgb(37, 75, 66)',
            ]);
        }
    });
}

test('keeps the homepage header height stable across quotes on desktop and mobile', async (t) => {
    const page = await pageFor(t, 1280);
    const [homepage, catalog, font] = await Promise.all([
        read('resources/views/ai-plus/index.blade.php'),
        read('app/Support/HomepageQuotes.php'),
        readFile(
            new URL('../../public/fonts/inter-var.woff2', import.meta.url),
        ),
    ]);
    const hero = homepage.match(/<header class="hero">[\s\S]*?<\/header>/)?.[0];
    assert.ok(hero);
    const quotes = Array.from(
        catalog.matchAll(
            /'text' => '(.*?)',\s*'name' => '(.*?)',\s*'role' => '(.*?)',/g,
        ),
        ([, text, name, role]) => ({ text, name, role }),
    );
    assert.equal(quotes.length, 20);
    assert.equal(new Set(quotes.map(({ text }) => text)).size, quotes.length);
    const fontCss = typography.replace(
        /url\([^)]+\)/,
        `url(data:font/woff2;base64,${font.toString('base64')})`,
    );
    await page.setContent(
        `<style>${fontCss}${aiPlus}${presentation}</style><body class="lsts-ai-ui lsts-ai-home">${hero}</body>`,
    );
    await page.evaluate(() => document.fonts.ready);

    const header = page.locator('.hero');
    const title = page.getByRole('heading', { name: 'LSTS AI+' });
    const description = page.locator('.hero .sub');
    const quote = page.locator('.hero-quote');
    assert.equal(await page.locator('.hero a').count(), 0);
    assert.equal(
        await title.evaluate((heading) => getComputedStyle(heading).fontWeight),
        '800',
    );

    for (const width of [1440, 1280, 1024, 800, 799, 390, 360, 320]) {
        await page.setViewportSize({ width, height: 740 });
        const heights = await header.evaluate((element, samples) => {
            const quotation = element.querySelector('blockquote');
            const name = element.querySelector('.hero-quote-name');
            const role = element.querySelector('.hero-quote-role');

            return samples.map((sample) => {
                quotation.textContent = `“${sample.text}”`;
                name.textContent = sample.name;
                role.textContent = sample.role;

                return element.getBoundingClientRect().height;
            });
        }, quotes);
        assert.equal(
            new Set(heights).size,
            1,
            `Height changed at ${width}px: ${heights.join(', ')}`,
        );

        const titleBox = await title.boundingBox();
        const descriptionBox = await description.boundingBox();
        const quoteBox = await quote.boundingBox();

        if (width >= 800) {
            assert.ok(titleBox.x + titleBox.width < quoteBox.x);
            assert.ok(quoteBox.width > titleBox.width);
        } else {
            assert.equal(titleBox.x, quoteBox.x);
            assert.ok(descriptionBox.y + descriptionBox.height < quoteBox.y);
        }

        assert.equal(titleBox.x, descriptionBox.x);
        assert.ok(titleBox.y + titleBox.height < descriptionBox.y);
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth),
            width,
        );
    }
});

test('keeps Christmas styling on the homepage wordmark and adapts it to each theme', async (t) => {
    const page = await pageFor(t, 1024);
    const [homepage, font] = await Promise.all([
        read('resources/views/ai-plus/index.blade.php'),
        readFile(
            new URL('../../public/fonts/inter-var.woff2', import.meta.url),
        ),
    ]);
    const hero = homepage.match(/<header class="hero">[\s\S]*?<\/header>/)?.[0];
    assert.ok(hero);
    const fontCss = typography.replace(
        /url\([^)]+\)/,
        `url(data:font/woff2;base64,${font.toString('base64')})`,
    );

    await page.setContent(`
        <html data-theme="mint">
            <head><style>${fontCss}${aiPlus}${presentation}</style></head>
            <body class="lsts-ai-ui lsts-ai-home">${hero}</body>
        </html>
    `);
    await page.evaluate(() => document.fonts.ready);

    const title = page.getByRole('heading', { name: 'LSTS AI+' });
    const hat = title.locator('.christmas-letter-a > .christmas-hat');
    const star = title.locator('.christmas-letter-i > .christmas-star');
    const holly = title.locator('.christmas-letter-plus > .christmas-holly');
    assert.equal(await title.count(), 1);
    assert.equal(await title.locator('.christmas-letter').count(), 7);
    assert.equal(await hat.count(), 1);
    assert.equal(await star.count(), 1);
    assert.equal(await holly.count(), 1);

    const palettes = [
        ['mint', 'rgb(27, 46, 42)', 'rgb(196, 59, 48)', 'rgb(249, 215, 103)'],
        [
            'teal',
            'rgb(176, 237, 225)',
            'rgb(228, 81, 70)',
            'rgb(255, 225, 136)',
        ],
        ['orange', 'rgb(191, 72, 0)', 'rgb(166, 59, 48)', 'rgb(255, 207, 85)'],
        [
            'burgundy',
            'rgb(107, 31, 58)',
            'rgb(184, 58, 74)',
            'rgb(242, 206, 126)',
        ],
    ];

    for (const [theme, titleColor, hatColor, starColor] of palettes) {
        await page.evaluate((value) => {
            document.documentElement.dataset.theme = value;
        }, theme);

        assert.equal(
            await title.evaluate((element) => getComputedStyle(element).color),
            titleColor,
            `${theme} title color`,
        );
        const hatFill = await hat.evaluate(
            (element) => getComputedStyle(element, '::before').backgroundImage,
        );
        const starFill = await star.evaluate(
            (element) => getComputedStyle(element).backgroundImage,
        );
        assert.ok(hatFill.includes(hatColor), `${theme} hat color`);
        assert.ok(starFill.includes(starColor), `${theme} star color`);
    }

    for (const width of [1440, 1024, 800, 799, 390, 320]) {
        await page.setViewportSize({ width, height: 740 });
        const header = await page.locator('.hero').boundingBox();
        assert.ok(header);

        for (const part of [title, hat, star, holly]) {
            const bounds = await part.boundingBox();
            assert.ok(bounds);
            assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width);
            assert.ok(bounds.y >= header.y);
        }
    }
});

test('lays out Agent records in rows and keeps actions inside them at narrow widths', async (t) => {
    const page = await pageFor(t, 1024);
    await page.setContent(
        '<style>' +
            base +
            styles(agents) +
            presentation +
            workspace +
            '</style>' +
            '<body class="lsts-ai-ui lsts-ai-agents"><main class="agents-grid"><article class="agent-card">' +
            '<div class="agent-card-header"><div class="agent-title">A long example Agent name on two lines</div></div>' +
            '<p class="agent-classification">School Operations · Academic Scheduling & Coordination</p>' +
            '<div class="agent-description-wrap"><p class="agent-description is-collapsed">' +
            'A descriptive paragraph about a shared Agent. '.repeat(8) +
            '</p><button class="agent-description-toggle">More</button></div>' +
            '<div class="agent-meta"><span class="badge shared">Shared · Multiple audiences</span><span class="updated-at">Updated 5 hours ago</span></div>' +
            '<div class="agent-actions"><button class="btn-icon use-agent">Use in Chat</button><button class="btn-icon edit-agent">Edit</button></div></article></main></body>',
    );
    const title = page.locator('.agent-title');
    const actions = page.locator('.agent-actions');
    assert.match(
        await title.evaluate((element) => getComputedStyle(element).fontFamily),
        /^Inter/,
    );
    assert.ok((await title.boundingBox()).x < (await actions.boundingBox()).x);

    await page.setViewportSize({ width: 320, height: 740 });
    const cardBox = await page.locator('.agent-card').boundingBox();
    const actionBox = await actions.boundingBox();
    assert.ok(actionBox.y > (await title.boundingBox()).y);
    assert.ok(actionBox.y + actionBox.height < cardBox.y + cardBox.height);
    assert.ok(actionBox.x + actionBox.width < cardBox.x + cardBox.width);
});

test('keeps Image Studio history available on mobile and the theme picker clear of Generate', async (t) => {
    const page = await pageFor(t, 1440);
    await page.setContent(
        '<style>' +
            base +
            image +
            presentation +
            workspace +
            styles(themes) +
            '</style>' +
            '<body class="lsts-ai-ui lsts-ai-image"><header class="ai-plus-topbar">LSTS AI+</header>' +
            '<div class="image-workspace"><aside class="image-sidebar"><div class="image-history">Image history</div></aside>' +
            '<main class="image-main"><section class="image-results"></section>' +
            imageComposer +
            '</main></div><div class="theme-switcher"><button class="theme-swatch">Mint</button></div></body>',
    );

    for (const width of [1440, 390, 320]) {
        await page.setViewportSize({ width, height: 740 });
        const action = await page
            .locator('#image-generate-submit')
            .boundingBox();
        const themes = await page.locator('.theme-switcher').boundingBox();
        assert.ok(action.x + action.width < themes.x);
        const prompt = await page.locator('#image-prompt').boundingBox();
        assert.ok(prompt.y + prompt.height <= action.y);
        const composer = await page.locator('.image-composer').boundingBox();
        assert.ok(
            composer.height <= (width > 760 ? 120 : 164),
            `${width}px viewport has a ${composer.height}px composer`,
        );
        assert.equal(await page.locator('.image-history').isVisible(), true);
    }
});

test('opens a generated image at viewport and original size, with keyboard dismissal', async (t) => {
    const page = await pageFor(t, 1440);
    const imageUrl = await page.evaluate(() => {
        const canvas = document.createElement('canvas');
        canvas.width = 1800;
        canvas.height = 1200;

        return canvas.toDataURL();
    });
    const entries = [
        {
            content: `![Image](${imageUrl})`,
            prompt: 'Illustrated campus',
            message_id: 42,
            is_latest: true,
        },
    ];
    const dialog = imageView.match(
        /<dialog class="image-preview"[\s\S]+?<\/dialog>/,
    )[0];
    await page.setContent(`
        <style>${base}${image}${presentation}${workspace}body{margin:0;}</style>
        <body class="lsts-ai-ui lsts-ai-image">
        <div class="image-workspace"><main class="image-main">
        <section class="image-results" id="image-results"></section>
        ${imageComposer}</main></div>${dialog}
        <script>window.__IMAGE_INITIAL_RESULTS__ = ${JSON.stringify(entries)};${imageScript}</script></body>
    `);

    const opener = page.getByRole('button', { name: 'View full image' });
    const preview = page.getByRole('dialog', {
        name: 'Generated image preview',
    });
    const original = preview.getByRole('img', { name: 'Illustrated campus' });
    await opener.focus();
    await page.keyboard.press('Enter');
    await original.waitFor({ state: 'visible' });
    assert.equal(await original.getAttribute('src'), imageUrl);
    const fitted = await original.boundingBox();
    assert.ok(fitted.width > (await opener.boundingBox()).width);
    assert.ok(fitted.height < 740);

    const actualSize = preview.getByRole('button', { name: 'Actual size' });
    await actualSize.click();
    assert.equal(await actualSize.getAttribute('aria-pressed'), 'true');
    assert.equal((await original.boundingBox()).width, 1800);
    await page.keyboard.press('Escape');
    await preview.waitFor({ state: 'hidden' });
    assert.equal(
        await opener.evaluate((button) => button === document.activeElement),
        true,
    );

    await page.setViewportSize({ width: 390, height: 740 });
    await opener.click();
    assert.equal(await actualSize.getAttribute('aria-pressed'), 'false');
    assert.ok((await original.boundingBox()).width < 390);
    await preview.getByRole('button', { name: 'Close image preview' }).click();
    await preview.waitFor({ state: 'hidden' });
    assert.equal(
        await page.getByText('Editing image', { exact: true }).isVisible(),
        true,
    );
});

test('lets users resize the Image Studio sidebar on desktop and hide the handle on mobile', async (t) => {
    assert.match(imageView, /class="image-workspace-resizer"/);

    const page = await pageFor(t, 1440);
    await page.setContent(
        '<style>' +
            base +
            image +
            presentation +
            workspace +
            'body{margin:0;}' +
            '</style>' +
            '<body class="lsts-ai-ui lsts-ai-image"><div class="image-workspace">' +
            '<aside class="image-sidebar">Image history</aside>' +
            '<div class="image-workspace-resizer" role="separator" aria-valuenow="256" tabindex="0"></div>' +
            '<main class="image-main"><section class="image-results" id="image-results"></section>' +
            '<form id="image-generation-form"><textarea id="image-prompt"></textarea>' +
            '<button id="image-generate-submit" type="submit">Generate</button></form></main></div>' +
            '<script>' +
            imageScript +
            '</script></body>',
    );

    const sidebar = page.locator('.image-sidebar');
    const resizer = page.locator('.image-workspace-resizer');
    const initialWidth = (await sidebar.boundingBox()).width;
    const handleBox = await resizer.boundingBox();
    await page.mouse.move(handleBox.x + handleBox.width / 2, handleBox.y + 30);
    await page.mouse.down();
    await page.mouse.move(380, handleBox.y + 30, { steps: 5 });
    await page.mouse.up();

    assert.ok((await sidebar.boundingBox()).width > initialWidth + 80);
    assert.equal(await resizer.getAttribute('aria-valuenow'), '380');

    await resizer.focus();
    await page.keyboard.press('ArrowLeft');
    assert.equal(await resizer.getAttribute('aria-valuenow'), '364');

    await page.setViewportSize({ width: 390, height: 740 });
    assert.equal(await resizer.isVisible(), false);
    assert.ok((await sidebar.boundingBox()).width > 350);
});

test('uses two editor columns on desktop, stacks them on mobile and keeps Save visible', async (t) => {
    const page = await pageFor(t, 1440);
    await page.setContent(
        '<style>' +
            base +
            styles(agents) +
            presentation +
            workspace +
            '</style>' +
            '<body class="lsts-ai-ui lsts-ai-agents"><div id="agent-modal" class="modal-overlay"><div class="modal">' +
            '<header class="modal-header"><h3>Create Agent</h3></header><form id="agent-form">' +
            '<section class="agent-form-panel"><h4>Agent details</h4><label for="title">Title</label><input id="title"></section>' +
            '<section class="agent-form-panel"><h4>Instructions and resources</h4>' +
            '<div class="form-group"><label>A field</label><textarea rows="8"></textarea></div>'.repeat(
                8,
            ) +
            '</section>' +
            '<div class="modal-footer"><button class="btn btn-primary">Save</button></div></form></div></div></body>',
    );
    const [details, resources] = await page.locator('.agent-form-panel').all();
    assert.ok(
        (await resources.boundingBox()).x > (await details.boundingBox()).x,
    );

    await page.setViewportSize({ width: 390, height: 740 });
    assert.ok(
        (await resources.boundingBox()).y > (await details.boundingBox()).y,
    );

    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: 740 });
        const modal = await page.locator('.modal').boundingBox();
        const save = await page
            .getByRole('button', { name: 'Save' })
            .boundingBox();
        assert.ok(
            save.y >= modal.y && save.y + save.height <= modal.y + modal.height,
        );
    }
});

test('aligns Chat messages and the composer and uses vertical navigation on desktop', async (t) => {
    const page = await pageFor(t, 1280);
    await page.setContent(
        '<style>' +
            base +
            styles(chat) +
            presentation +
            workspace +
            '</style>' +
            '<body class="lsts-ai-ui lsts-ai-chat"><div class="app"><aside class="sidebar">' +
            '<nav class="workspace-tabs"><a class="ws-tab active" href="#">Chat</a><a class="ws-tab" href="#">Agents</a></nav></aside>' +
            '<main class="main"><div id="chat-messages" style="padding:24px;display:flex;flex-direction:column">' +
            '<div class="chat-msg-wrap" style="max-width:85%;align-self:flex-start;"><div class="chat-bubble">Assistant reply</div></div></div>' +
            '<div class="input-area"><div class="input-wrapper"><textarea></textarea></div></div></main></div></body>',
    );
    const tabs = page.locator('.workspace-tabs');
    assert.equal(
        await tabs.evaluate(
            (element) => getComputedStyle(element).flexDirection,
        ),
        'column',
    );

    await page.setViewportSize({ width: 390, height: 740 });
    assert.equal(
        await tabs.evaluate(
            (element) => getComputedStyle(element).flexDirection,
        ),
        'row',
    );

    for (const width of [390, 1280]) {
        await page.setViewportSize({ width, height: 740 });
        const reply = await page.locator('.chat-msg-wrap').boundingBox();
        const composer = await page.locator('.input-wrapper').boundingBox();
        assert.ok(Math.abs(reply.x - composer.x) < 1);
        assert.ok(Math.abs(reply.width - composer.width) < 1);
    }
});

test('renders Vietnamese headings and controls with the same bundled Inter font', async (t) => {
    const page = await pageFor(t, 1024);
    const font = await readFile(
        new URL('../../public/fonts/inter-var.woff2', import.meta.url),
    );
    await page.route('https://lsts.test/fonts/inter-var.woff2?*', (route) =>
        route.fulfill({ contentType: 'font/woff2', body: font }),
    );
    await page.route('https://lsts.test/css/lsts-typography.css', (route) =>
        route.fulfill({ contentType: 'text/css', body: typography }),
    );
    await page.route('https://lsts.test/', (route) =>
        route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body:
                '<link rel="stylesheet" href="/css/lsts-typography.css"><body class="lsts-ai-ui">' +
                '<h1>Chính sách và Hướng dẫn sử dụng AI</h1><button>Tiếng Việt</button></body>',
        }),
    );

    await page.goto('https://lsts.test/');
    await page.evaluate(() => document.fonts.ready);
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('DOM.enable');
    await cdp.send('CSS.enable');
    const { root } = await cdp.send('DOM.getDocument');

    for (const selector of ['h1', 'button']) {
        const { nodeId } = await cdp.send('DOM.querySelector', {
            nodeId: root.nodeId,
            selector,
        });
        const { fonts } = await cdp.send('CSS.getPlatformFontsForNode', {
            nodeId,
        });
        assert.equal(fonts.length, 1);
        assert.match(fonts[0].familyName, /^Inter/);
        assert.equal(fonts[0].isCustomFont, true);
    }
});

test('keeps section navigation and catalog rows usable across mobile and desktop', async (t) => {
    const page = await pageFor(t, 1440);
    const prompts = await read(
        'resources/views/ai-plus/prompt-library/index.blade.php',
    );
    await page.setContent(
        '<style>' +
            base +
            styles(prompts) +
            presentation +
            sections +
            '</style>' +
            '<body class="lsts-ai-ui lsts-ai-catalog"><div class="lsts-section-shell">' +
            '<aside class="lsts-section-sidebar"><nav class="lsts-section-nav">' +
            '<a href="#">Agent Workspace</a><a href="#" aria-current="page">Prompt Library</a>' +
            '<a href="#">AI Policy &amp; Guidelines</a></nav></aside>' +
            '<div class="lsts-section-content"><header class="page-header"><div class="wrap"><h1>Prompt Library</h1></div></header>' +
            '<main class="content"><div class="wrap"><div class="prompt-grid"><article class="prompt-card">' +
            '<div class="prompt-summary"><h2 class="prompt-title">Plan an interdisciplinary lesson</h2></div>' +
            '<div class="prompt-content"><p class="prompt-preview">A topic and measurable outcomes</p>' +
            '<details class="prompt-details"><summary>View full prompt</summary><div class="prompt-full-text">Specify context and the desired output.</div></details></div>' +
            '<div class="prompt-footer"><button class="copy-btn">Copy Prompt</button></div>' +
            '</article></div></div></main></div></div></body>',
    );

    const nav = page.locator('.lsts-section-nav');
    const heading = page.getByRole('heading', { name: 'Prompt Library' });
    const summary = page.locator('.prompt-summary');
    const copy = page.getByRole('button', { name: 'Copy Prompt' });
    assert.ok((await nav.boundingBox()).x < (await heading.boundingBox()).x);
    assert.ok((await summary.boundingBox()).x < (await copy.boundingBox()).x);

    await page.setViewportSize({ width: 360, height: 780 });
    const navBox = await nav.boundingBox();
    assert.ok(navBox.y + navBox.height <= (await heading.boundingBox()).y);
    assert.ok((await summary.boundingBox()).y < (await copy.boundingBox()).y);
    await page.getByText('View full prompt').click();
    assert.equal(await page.locator('.prompt-preview').isVisible(), false);
    assert.equal(
        await page
            .getByText('Specify context and the desired output.')
            .isVisible(),
        true,
    );
    assert.equal(
        await page.evaluate(() => document.documentElement.scrollWidth),
        360,
    );
});

test('reflows the template, showcase, policy, support and usage layouts on mobile', async (t) => {
    const page = await pageFor(t, 1440);
    const cases = [
        {
            view: 'agent-templates/index',
            screen: 'catalog',
            content:
                '<div class="template-grid"><article class="template-card"><div class="template-preview">T</div>' +
                '<div class="template-body"><h3 class="template-title">Classroom Planner</h3><p>Describe an activity.</p></div>' +
                '<div class="template-footer"><button class="use-btn">Use Template</button></div></article></div>',
            left: '.template-body',
            right: '.template-footer',
        },
        {
            view: 'sharing-showcase/index',
            screen: 'catalog',
            content:
                '<div class="showcase-grid"><article class="showcase-card"><div class="showcase-header">Teaching Team</div>' +
                '<div class="showcase-body"><h2>Planning a school activity</h2><a class="view-btn" href="#">View Details</a></div></article></div>',
            left: '.showcase-header',
            right: '.showcase-body',
        },
        {
            view: 'ai-policy/index',
            screen: 'document',
            content:
                '<div class="wrap policy-reading-layout"><nav class="toc-nav"><div class="wrap"><div class="toc-links">' +
                '<a class="toc-link" href="#overview-vi">Tổng quan</a></div></div></nav><main class="content"><div class="wrap">' +
                '<section class="section" id="overview-vi"><h2>Tổng quan</h2></section></div></main></div>',
            left: '.policy-reading-layout .content',
            right: '.toc-nav',
            rightFirstOnMobile: true,
        },
        {
            view: 'support/index',
            screen: 'document',
            content:
                '<div class="wrap support-grid"><div class="faq-section"><h2>Frequently Asked Questions</h2></div>' +
                '<div class="contact-section"><h2>Submit a Request</h2><input class="form-input" aria-label="Subject"></div></div>',
            left: '.faq-section',
            right: '.contact-section',
        },
        {
            view: 'my-usage/index',
            screen: 'document',
            content:
                '<div class="two-col"><div class="activity-section"><h2>Recent Activity</h2></div>' +
                '<div class="top-tasks"><h2>Top Task Types</h2></div></div>',
            left: '.activity-section',
            right: '.top-tasks',
        },
    ];

    for (const {
        view,
        screen,
        content,
        left,
        right,
        rightFirstOnMobile,
    } of cases) {
        const markup = await read(`resources/views/ai-plus/${view}.blade.php`);
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.setContent(
            '<style>' +
                base +
                styles(markup) +
                presentation +
                sections +
                '</style>' +
                `<body class="lsts-ai-ui lsts-ai-${screen}"><div class="lsts-section-shell"><aside class="lsts-section-sidebar"></aside>` +
                `<div class="lsts-section-content">${content}</div></div></body>`,
        );

        const leftPanel = page.locator(left);
        const rightPanel = page.locator(right);
        assert.ok(
            (await leftPanel.boundingBox()).x <
                (await rightPanel.boundingBox()).x,
            view,
        );

        await page.setViewportSize({ width: 360, height: 780 });
        const [first, second] = rightFirstOnMobile
            ? [rightPanel, leftPanel]
            : [leftPanel, rightPanel];
        assert.ok(
            (await first.boundingBox()).y < (await second.boundingBox()).y,
            view,
        );
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth),
            360,
            view,
        );
    }
});
