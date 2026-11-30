(() => {
    const picker = document.querySelector('[data-builder-test-accounts]');
    const search = picker.querySelector('#builder-tester-search');
    const status = picker.querySelector('#builder-tester-status');
    const results = picker.querySelector('#builder-tester-results');
    const selected = picker.querySelector('[data-selected-testers]');
    const rowTemplate = picker.querySelector('[data-tester-row]');
    let searchTimer;
    let searchController;

    function resetSearch() {
        clearTimeout(searchTimer);
        searchController?.abort();
        results.replaceChildren();
        status.textContent = '';
    }

    function addTester(user) {
        const row = rowTemplate.content.cloneNode(true);
        row.querySelector('input').value = user.id;
        row.querySelector('strong').textContent = user.name;
        row.querySelector('small').textContent = user.email;
        row.querySelector('button').setAttribute(
            'aria-label',
            `Remove ${user.name}`,
        );
        selected.append(row);
        search.value = '';
        resetSearch();
        status.textContent = 'Test account added. Save to apply.';
        search.focus();
    }

    selected.addEventListener('click', (event) => {
        const button = event.target.closest('[data-remove-tester]');
        if (button) {
            button.closest('li').remove();
            search.value = '';
            resetSearch();
            status.textContent = 'Test account removed. Save to apply.';
            search.focus();
        }
    });

    search.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
        }
    });

    search.addEventListener('input', () => {
        resetSearch();
        const term = search.value.trim();
        if ([...term].length < 2) {
            status.textContent = term ? 'Enter at least 2 characters.' : '';
            return;
        }

        status.textContent = 'Searching…';
        searchController = new AbortController();
        const { signal } = searchController;
        searchTimer = setTimeout(async () => {
            const url = new URL(picker.dataset.searchUrl, window.location.href);
            url.searchParams.set('q', term);
            try {
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                    signal,
                });
                if (!response.ok) {
                    throw new Error('Search failed');
                }
                const { users } = await response.json();
                if (signal.aborted) {
                    return;
                }

                const selectedIds = new Set(
                    [...selected.querySelectorAll('input')].map(
                        (input) => input.value,
                    ),
                );
                const matches = users.filter(
                    (user) => !selectedIds.has(String(user.id)),
                );
                status.textContent = matches.length
                    ? 'Select an account to add.'
                    : 'No other matching accounts.';
                for (const user of matches) {
                    const button = document.createElement('button');
                    const email = document.createElement('small');
                    button.type = 'button';
                    button.className = 'btn-secondary';
                    button.textContent = user.name;
                    email.textContent = user.email;
                    button.append(email);
                    button.addEventListener('click', () => addTester(user));
                    results.append(button);
                }
            } catch {
                if (!signal.aborted) {
                    status.textContent = 'Search failed. Try again.';
                }
            }
        }, 250);
    });
})();
