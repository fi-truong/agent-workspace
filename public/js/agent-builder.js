document.addEventListener('DOMContentLoaded', () => {
    const get = (id) => document.getElementById(`builder-${id}`);
    const root = document.getElementById('agent-builder');

    if (!root) {
        return;
    }

    const files = new Map();
    let pending = [];
    let revision = null;
    let currentDraft = null;
    let started = false;
    let busy = false;
    let saved = false;

    function status(message) {
        get('status').textContent = message;
        get('status').hidden = !message;
    }

    function setBusy(value) {
        busy = value;
        get('send').disabled = value || saved;
        get('create').disabled = value || saved;
        get('files').disabled = value || saved;
    }

    function renderPending() {
        const list = get('pending-files');
        list.replaceChildren();
        list.hidden = pending.length === 0;
        pending.forEach((file, index) => {
            const item = document.createElement('li');
            item.textContent = file.name + ' ';
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = 'Remove';
            remove.setAttribute('aria-label', `Remove ${file.name}`);
            remove.addEventListener('click', () => {
                if (busy || saved) {
                    return;
                }

                pending.splice(index, 1);
                renderPending();
            });
            item.append(remove);
            list.append(item);
        });
    }

    get('files').addEventListener('change', (event) => {
        for (const file of event.target.files) {
            if (
                pending.some((item) => item.name === file.name) ||
                Array.from(files.values()).some(
                    (item) => item.name === file.name,
                )
            ) {
                status('Choose a distinct filename for each Knowledge file.');
                continue;
            }

            pending.push(file);
        }

        event.target.value = '';
        renderPending();
    });

    function appendMessage(text, fromUser = false) {
        const message = document.createElement('p');
        message.className =
            'builder-message' + (fromUser ? ' builder-message-user' : '');
        message.textContent = text;
        get('messages').append(message);
        get('messages').hidden = false;
    }

    function renderKnowledge(sources) {
        const list = get('selected-files');
        list.replaceChildren();
        get('knowledge').hidden = sources.length === 0;

        for (const source of sources) {
            const item = document.createElement('li');
            const label =
                'indexed' in source
                    ? source.indexed
                        ? 'Indexed'
                        : 'No text indexed'
                    : source.readable
                      ? 'Text found'
                      : 'No readable text found in preview';
            item.textContent = `${source.name} · ${label}`;
            list.append(item);
        }
    }

    async function post(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector(
                    'meta[name="csrf-token"]',
                ).content,
            },
            body,
        });

        if (response.status === 404) {
            throw new Error('Agent Builder is unavailable for this account.');
        }

        if (response.status === 413) {
            throw new Error(
                'The upload exceeds the server limit. Try a smaller batch.',
            );
        }

        if (response.status === 401 || response.status === 419) {
            throw new Error('Your session expired. Sign in again to continue.');
        }

        const data = await response.json().catch(() => ({}));

        if (!response.ok) {
            throw new Error(
                Object.values(data.errors || {}).flat()[0] ||
                    data.message ||
                    'Try again.',
            );
        }

        return data;
    }

    get('form').addEventListener('submit', async (event) => {
        event.preventDefault();

        if (busy || saved) {
            return;
        }

        const message = get('message').value.trim();

        if (!message && pending.length === 0) {
            status('Describe your Agent or attach a requested file.');
            get('message').focus();

            return;
        }

        const body = new FormData();
        body.set('flow', root.dataset.flow);
        body.set('started', started ? '1' : '0');
        body.set('message', message);
        body.set('file_count', String(pending.length));
        pending.forEach((file, index) =>
            body.append(`knowledge[${index}]`, file),
        );

        setBusy(true);
        status(
            started
                ? 'Reviewing your answers…'
                : 'Thinking through the key details…',
        );

        try {
            const result = await post(root.dataset.replyUrl, body);
            started = true;

            for (const [index, id] of Object.entries(result.receipts)) {
                files.set(id, pending[Number(index)]);
            }

            appendMessage(
                [message, ...pending.map((file) => file.name)]
                    .filter(Boolean)
                    .join('\n'),
                true,
            );
            appendMessage(result.reply);
            get('message').value = '';
            pending = [];
            renderPending();
            revision = result.revision;
            currentDraft = result.draft;
            get('preview').hidden = !currentDraft;

            if (currentDraft) {
                get('title').textContent = currentDraft.title;
                get('description').textContent = currentDraft.description;
                get('category').textContent =
                    `${currentDraft.group_label} · ${currentDraft.category_label}`;
                get('instructions').textContent = currentDraft.system_prompt;
                renderKnowledge(
                    result.sources.filter((source) =>
                        currentDraft.knowledge_ids.includes(source.id),
                    ),
                );
                get('preview').scrollIntoView({ block: 'nearest' });
            }

            status('');
        } catch (error) {
            status(error.message);
        } finally {
            setBusy(false);
        }
    });

    get('create').addEventListener('click', async () => {
        if (busy || saved || !revision) {
            return;
        }

        if (pending.length || get('message').value.trim()) {
            status('Send your changes before creating the Agent.');

            return;
        }

        const body = new FormData();
        body.set('revision', revision);

        for (const id of currentDraft.knowledge_ids) {
            if (!files.has(id)) {
                status(
                    'A Knowledge file is missing. Start a new Builder session to attach it again.',
                );

                return;
            }

            body.append(`knowledge[${id}]`, files.get(id));
        }

        setBusy(true);
        status('Creating your private Agent…');

        try {
            const result = await post(root.dataset.createUrl, body);
            saved = true;
            get('form').hidden = true;
            get('create').hidden = true;
            get('open').href = result.chat_url;
            get('open').hidden = false;
            get('preview').querySelector('.builder-kicker').textContent =
                'Saved · Private';
            renderKnowledge(result.knowledge);
            files.clear();
            appendMessage('Your private Agent is ready.');
            status('');
            get('open').focus();
        } catch (error) {
            status(error.message);
        } finally {
            setBusy(false);
        }
    });
});
