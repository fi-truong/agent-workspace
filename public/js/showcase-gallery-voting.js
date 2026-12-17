(() => {
    const grid = document.getElementById('grid');
    const endpoint = document.querySelector(
        'meta[name="gallery-vote-url"]',
    )?.content;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const votingOpen =
        document.querySelector('meta[name="gallery-voting-open"]')?.content ===
        '1';

    if (!grid) {
        return;
    }

    const limit = 3;
    let selected = new Set();
    let ready = false;
    let pending = false;
    let message = '';

    const copy = {
        vi: {
            title: 'Bình chọn Agent yêu thích',
            hint: 'Chọn tối đa 3 Agent. Bấm lại vào tim đã chọn để đổi ý.',
            closedTitle: 'Bình chọn đã kết thúc',
            closedHint: 'Cảm ơn mọi người đã tham gia bình chọn.',
            count: (n) => `Đã chọn ${n}/${limit}`,
            max: 'Bạn đã chọn đủ 3 Agent. Bỏ một tim để chọn Agent khác.',
            error: 'Chưa đồng bộ được bình chọn. Vui lòng thử lại.',
            retry: 'Thử lại',
            vote: (name) => `Bình chọn cho ${name}`,
        },
        en: {
            title: 'Vote for your favourite agents',
            hint: 'Choose up to 3 agents. Tap a filled heart to remove your vote.',
            closedTitle: 'Voting has ended',
            closedHint: 'Thank you to everyone who took part.',
            count: (n) => `${n}/${limit} selected`,
            max: 'You’ve chosen 3 agents. Remove a heart to choose another.',
            error: 'Could not sync your votes. Please try again.',
            retry: 'Try again',
            vote: (name) => `Vote for ${name}`,
        },
    };
    const language = () =>
        document.documentElement.lang === 'en' ? 'en' : 'vi';
    const bar = document.createElement('section');
    bar.id = 'gallery-voting';
    bar.className = 'gallery-vote-bar';
    bar.innerHTML = `
        <div>
            <h3></h3>
            <p class="gallery-vote-hint"></p>
            <p class="gallery-vote-status" role="status"></p>
            <button class="gallery-vote-retry" type="button" hidden></button>
        </div>
        <span class="gallery-vote-count" aria-live="polite"></span>`;
    grid.before(bar);
    document
        .querySelector('.nav a[href="#vote"]')
        ?.setAttribute('href', '#gallery-voting');

    const title = bar.querySelector('h3');
    const hint = bar.querySelector('.gallery-vote-hint');
    const status = bar.querySelector('.gallery-vote-status');
    const counter = bar.querySelector('.gallery-vote-count');
    const retry = bar.querySelector('.gallery-vote-retry');
    const heart =
        '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.9 4.8a5.2 5.2 0 0 0-7.4 0L12 6.3l-1.5-1.5a5.2 5.2 0 0 0-7.4 7.4l1.5 1.5L12 21l7.4-7.3 1.5-1.5a5.2 5.2 0 0 0 0-7.4Z"/></svg>';

    if (!votingOpen) {
        function showClosedNotice() {
            const strings = copy[language()];
            title.textContent = strings.closedTitle;
            hint.textContent = strings.closedHint;
            counter.hidden = true;
            status.hidden = true;
            retry.hidden = true;
            grid.querySelectorAll('.gallery-heart').forEach((button) =>
                button.remove(),
            );
        }

        bar.classList.add('gallery-vote-bar--closed');
        showClosedNotice();
        new MutationObserver(showClosedNotice).observe(
            document.documentElement,
            { attributeFilter: ['lang'] },
        );

        return;
    }

    if (!endpoint || !csrf) {
        bar.remove();

        return;
    }

    function update() {
        const lang = language();
        const strings = copy[lang];
        title.textContent = strings.title;
        hint.textContent = strings.hint;
        counter.textContent = ready ? strings.count(selected.size) : '–/3';
        status.textContent = message
            ? strings[message]
            : selected.size >= limit
              ? strings.max
              : '';
        status.hidden = !status.textContent;
        retry.textContent = strings.retry;
        retry.hidden = message !== 'error' || pending;

        grid.querySelectorAll('article.card[id^="agent-"]').forEach((card) => {
            const agent = Number(card.id.slice('agent-'.length));
            const heading = card.querySelector('.ch');
            const name = heading?.querySelector(
                `h3 [lang="${lang}"]`,
            )?.textContent;

            if (!heading || !name || !Number.isInteger(agent)) {
                return;
            }

            let button = heading.querySelector('.gallery-heart');

            if (!button) {
                button = document.createElement('button');
                button.type = 'button';
                button.className = 'gallery-heart';
                button.dataset.agent = agent;
                button.innerHTML = heart;
                heading.append(button);
            }

            const active = selected.has(agent);
            button.setAttribute('aria-label', strings.vote(name));
            button.setAttribute('aria-pressed', String(active));
            button.setAttribute(
                'aria-disabled',
                String(
                    pending || !ready || (!active && selected.size >= limit),
                ),
            );
        });
    }

    async function sync(agent) {
        if (pending) {
            return;
        }

        pending = true;
        update();

        try {
            const headers = { Accept: 'application/json' };
            const options = { headers, cache: 'no-store' };

            if (agent !== undefined) {
                headers['Content-Type'] = 'application/json';
                headers['X-CSRF-TOKEN'] = csrf;
                options.method = 'PUT';
                options.body = JSON.stringify({
                    agent_number: agent,
                    selected: !selected.has(agent),
                });
            }

            const response = await fetch(endpoint, options);

            if (!response.ok && response.status !== 409) {
                throw new Error('Vote request failed');
            }

            const data = await response.json();

            if (!Array.isArray(data.selected)) {
                throw new Error('Vote response is missing selections');
            }

            selected = new Set(data.selected);
            ready = true;
            message = response.ok ? '' : 'max';
        } catch {
            message = 'error';
        } finally {
            pending = false;
            update();
        }
    }

    grid.addEventListener('click', (event) => {
        const button = event.target.closest('.gallery-heart');

        if (!button || button.getAttribute('aria-disabled') === 'true') {
            return;
        }

        sync(Number(button.dataset.agent));
    });
    retry.addEventListener('click', () => sync());
    new MutationObserver(update).observe(grid, { childList: true });
    new MutationObserver(update).observe(document.documentElement, {
        attributeFilter: ['lang'],
    });
    window.addEventListener('focus', () => sync());
    sync();
})();
