document.addEventListener('DOMContentLoaded', () => {
  const form = document.getElementById('image-generation-form');
  const promptInput = document.getElementById('image-prompt');
  const submit = document.getElementById('image-generate-submit');
  const results = document.getElementById('image-results');
  const empty = document.getElementById('image-empty');
  const referenceInput = document.getElementById('image-reference-input');
  const referenceTrigger = document.getElementById('image-reference-trigger');
  const referencePreviews = document.getElementById('image-reference-previews');
  const modelSelect = document.getElementById('image-model-select');
  const activeSourceBox = document.getElementById('image-active-source');
  const startNewButton = document.getElementById('image-start-new');
  const preview = document.getElementById('image-preview');
  const previewImage = document.getElementById('image-preview-original');
  const previewStage = document.getElementById('image-preview-stage');
  const previewSize = document.getElementById('image-preview-size');
  const workspace = document.querySelector('.image-workspace');
  const sidebar = document.querySelector('.image-sidebar');
  const workspaceResizer = document.querySelector('.image-workspace-resizer');
  const sidebarWidthStorageKey = 'ai-plus.image-workspace-sidebar-width';
  let conversationId = window.__IMAGE_CONVERSATION_ID__ || null;
  let referenceImages = [];
  let activeSource = null;

  if (!form || !promptInput || !submit || !results) return;

  function sidebarWidthLimits() {
    return { min: 220, max: Math.min(480, Math.max(220, window.innerWidth - 420)) };
  }

  function applySidebarWidth(width, persist = false) {
    if (!workspace || window.innerWidth <= 760) return;
    const { min, max } = sidebarWidthLimits();
    const safeWidth = Math.round(Math.min(max, Math.max(min, width)));
    workspace.style.setProperty('--workspace-sidebar-width', `${safeWidth}px`);
    workspaceResizer?.setAttribute('aria-valuemin', String(min));
    workspaceResizer?.setAttribute('aria-valuemax', String(max));
    workspaceResizer?.setAttribute('aria-valuenow', String(safeWidth));
    if (persist) {
      try {
        localStorage.setItem(sidebarWidthStorageKey, String(safeWidth));
      } catch (_) {
        // Resizing still works when browser storage is unavailable.
      }
    }
  }

  function restoreSidebarWidth() {
    if (!workspace) return;
    if (window.innerWidth <= 760) {
      workspace.style.removeProperty('--workspace-sidebar-width');
      return;
    }
    let savedWidth = 0;
    try {
      savedWidth = Number(localStorage.getItem(sidebarWidthStorageKey));
    } catch (_) {
      // Use the CSS default when browser storage is unavailable.
    }
    if (Number.isFinite(savedWidth) && savedWidth > 0) {
      applySidebarWidth(savedWidth);
    } else if (sidebar) {
      applySidebarWidth(sidebar.getBoundingClientRect().width);
    }
  }

  if (workspaceResizer && sidebar) {
    let resizing = false;
    workspaceResizer.addEventListener('pointerdown', (event) => {
      if (window.innerWidth <= 760) return;
      resizing = true;
      workspaceResizer.setPointerCapture(event.pointerId);
      workspaceResizer.classList.add('is-resizing');
      document.body.classList.add('image-workspace-resizing');
      event.preventDefault();
    });
    workspaceResizer.addEventListener('pointermove', (event) => {
      if (resizing) applySidebarWidth(event.clientX);
    });
    const finishResize = (event) => {
      if (!resizing) return;
      resizing = false;
      workspaceResizer.classList.remove('is-resizing');
      document.body.classList.remove('image-workspace-resizing');
      applySidebarWidth(sidebar.getBoundingClientRect().width, true);
      if (workspaceResizer.hasPointerCapture(event.pointerId)) workspaceResizer.releasePointerCapture(event.pointerId);
    };
    workspaceResizer.addEventListener('pointerup', finishResize);
    workspaceResizer.addEventListener('pointercancel', finishResize);
    workspaceResizer.addEventListener('keydown', (event) => {
      if (!['ArrowLeft', 'ArrowRight'].includes(event.key) || window.innerWidth <= 760) return;
      event.preventDefault();
      const direction = event.key === 'ArrowRight' ? 1 : -1;
      applySidebarWidth(sidebar.getBoundingClientRect().width + direction * 16, true);
    });
  }
  restoreSidebarWidth();
  window.addEventListener('resize', restoreSidebarWidth);

  function resizePromptInput() {
    promptInput.style.height = 'auto';
    promptInput.style.height = `${promptInput.scrollHeight + promptInput.offsetHeight - promptInput.clientHeight}px`;
  }

  promptInput.addEventListener('input', resizePromptInput);
  window.addEventListener('resize', resizePromptInput);
  resizePromptInput();

  function scrollResultsToLatest() {
    results.scrollTop = results.scrollHeight;
  }

  let previewOpener = null;

  function setActualSize(actualSize) {
    previewStage.classList.toggle('is-actual-size', actualSize);
    previewSize.setAttribute('aria-pressed', String(actualSize));
    previewStage.scrollTo(0, 0);
  }

  previewSize?.addEventListener('click', () => {
    setActualSize(previewSize.getAttribute('aria-pressed') !== 'true');
  });
  preview?.addEventListener('click', (event) => {
    if (event.target === preview) {
      preview.close();
    }
  });
  preview?.addEventListener('close', () => {
    previewImage.removeAttribute('src');
    previewOpener?.focus({preventScroll: true});
    previewOpener = null;
  });

  function appendImage({url, prompt, messageId, downloadUrl, isLatest = false}) {
    if (empty) empty.remove();
    const turn = document.createElement('article');
    turn.className = 'image-turn';
    const userMessage = document.createElement('div');
    userMessage.className = 'image-user-message';
    userMessage.textContent = prompt || 'Create an image';
    const assistantMessage = document.createElement('div');
    assistantMessage.className = 'image-assistant-message';
    const card = document.createElement('article');
    card.className = 'generated-image-card';
    if (messageId) card.dataset.messageId = messageId;
    const image = document.createElement('img');
    image.src = url;
    image.alt = prompt || 'Generated image';
    if (!isLatest) {
      image.loading = 'lazy';
    }

    const openPreview = document.createElement('button');
    openPreview.type = 'button';
    openPreview.className = 'generated-image-preview';
    openPreview.setAttribute('aria-label', 'View full image');
    openPreview.setAttribute('aria-haspopup', 'dialog');
    openPreview.append(image);
    openPreview.addEventListener('click', () => {
      previewOpener = openPreview;
      previewImage.src = image.currentSrc || image.src;
      previewImage.alt = image.alt;
      setActualSize(false);
      preview.showModal();
    });
    const actions = document.createElement('div');
    actions.className = 'generated-image-actions';
    const download = document.createElement('a');
    download.textContent = 'Download PNG';
    download.href = downloadUrl || url;
    download.download = 'ai-plus-image.png';
    const copy = document.createElement('button');
    copy.type = 'button';
    copy.textContent = 'Copy prompt';
    copy.addEventListener('click', () => copyPrompt(prompt));
    const edit = document.createElement('button');
    edit.type = 'button';
    edit.className = 'image-edit-button';
    edit.textContent = 'Edit this image';
    edit.addEventListener('click', () => setActiveSource({messageId, url, prompt}, true));
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'image-delete-button';
    remove.textContent = 'Delete';
    remove.addEventListener('click', () => deleteImage(card, messageId, remove));
    actions.append(download, copy, edit, remove);
    card.append(openPreview, actions);
    assistantMessage.append(card);
    turn.append(userMessage, assistantMessage);
    results.append(turn);

    if (isLatest) {
      setActiveSource({messageId, url, prompt}, false);

      if (!image.complete) {
        image.addEventListener('load', () => {
          if (card.classList.contains('is-active-source') && results.lastElementChild === turn) {
            scrollResultsToLatest();
          }
        }, {once: true});
      }
    }

    scrollResultsToLatest();
  }

  function setActiveSource(source, focusPrompt) {
    if (!source?.messageId || !activeSourceBox) return;
    activeSource = source;
    if (focusPrompt) {
      referenceImages = [];
      renderReferencePreviews();
    }
    document.querySelectorAll('.generated-image-card.is-active-source').forEach((card) => card.classList.remove('is-active-source'));
    document.querySelector(`.generated-image-card[data-message-id="${source.messageId}"]`)?.classList.add('is-active-source');
    activeSourceBox.hidden = false;
    activeSourceBox.innerHTML = '';
    const image = document.createElement('img');
    image.src = source.url;
    image.alt = '';
    const text = document.createElement('span');
    text.textContent = 'Editing image';
    const clear = document.createElement('button');
    clear.type = 'button';
    clear.textContent = 'Clear';
    clear.setAttribute('aria-label', 'Clear selected image');
    clear.addEventListener('click', clearActiveSource);
    activeSourceBox.append(image, text, clear);
    syncModelForReferences();
    if (focusPrompt) promptInput.focus();
  }

  function clearActiveSource() {
    activeSource = null;
    if (activeSourceBox) {
      activeSourceBox.hidden = true;
      activeSourceBox.replaceChildren();
    }
    document.querySelectorAll('.generated-image-card.is-active-source').forEach((card) => card.classList.remove('is-active-source'));
    syncModelForReferences();
  }

  async function copyPrompt(prompt) {
    try {
      await navigator.clipboard.writeText(prompt || '');
    } catch (_) {
      const fallback = document.createElement('textarea');
      fallback.value = prompt || '';
      document.body.appendChild(fallback);
      fallback.select();
      document.execCommand('copy');
      fallback.remove();
    }
  }

  async function deleteImage(card, messageId, button) {
    if (!messageId || !await WebUI.confirm('This cannot be undone.', {
      title: 'Delete generated image', confirmText: 'Delete image', danger: true,
    })) return;
    button.disabled = true;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    try {
      const response = await fetch(`/ai-plus/agent-workspace/images/${messageId}`, {
        method: 'DELETE', headers: {'X-CSRF-TOKEN': csrf, Accept: 'application/json'},
      });
      if (!response.ok) throw new Error();
      const data = await response.json();
      const turn = card.closest('.image-turn');
      turn?.remove();
      if (activeSource?.messageId === messageId) clearActiveSource();
      if (data.conversation_deleted) window.location.assign('/ai-plus/agent-workspace/images');
    } catch (_) {
      button.disabled = false;
      await WebUI.notice('This image could not be deleted. Please try again.', { title: 'Could not delete image' });
    }
  }

  function imageUrlFromMarkdown(content) {
    const match = /!\[[^\]]*\]\(([^)]+)\)/.exec(content || '');
    return match ? match[1] : null;
  }

  (window.__IMAGE_INITIAL_RESULTS__ || []).forEach((entry) => {
    const url = imageUrlFromMarkdown(entry.content);
    if (url) appendImage({url, prompt: entry.prompt, messageId: entry.message_id, downloadUrl: entry.download_url, isLatest: entry.is_latest});
  });
  scrollResultsToLatest();

  document.querySelectorAll('.image-prompt-examples button').forEach((button) => {
    button.addEventListener('click', () => {
      promptInput.value = button.textContent.trim();
      resizePromptInput();
      promptInput.focus();
    });
  });

  startNewButton?.addEventListener('click', () => {
    conversationId = null;
    clearActiveSource();
    referenceImages = [];
    renderReferencePreviews();
    promptInput.value = '';
    promptInput.style.height = '';
    window.history.replaceState({}, '', '/ai-plus/agent-workspace/images');
    promptInput.focus();
  });

  document.querySelectorAll('.image-session-delete').forEach((button) => {
    button.addEventListener('click', async (event) => {
      event.preventDefault();
      event.stopPropagation();
      if (!await WebUI.confirm('All generated images in this session will be removed. Token usage remains in your monthly total.', {
        title: 'Delete image session', confirmText: 'Delete session', danger: true,
      })) return;
      const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      button.disabled = true;
      try {
        const response = await fetch(`/ai-plus/agent-workspace/conversations/${button.dataset.conversationId}`, {
          method: 'DELETE', headers: {'X-CSRF-TOKEN': csrf, Accept: 'application/json'},
        });
        if (!response.ok) throw new Error('This image session could not be deleted. Please try again.');
        window.location.assign('/ai-plus/agent-workspace/images');
      } catch (error) {
        button.disabled = false;
        await WebUI.notice(error.message || 'We could not reach the server. Please try again.', { title: 'Could not delete session' });
      }
    });
  });

  function renderReferencePreviews() {
    if (!referencePreviews) return;
    referencePreviews.innerHTML = '';
    referenceImages.forEach((reference, index) => {
      const wrap = document.createElement('div');
      wrap.className = 'image-reference-preview';
      const image = document.createElement('img');
      image.src = reference.dataUrl;
      image.alt = reference.name;
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.textContent = '×';
      remove.title = `Remove ${reference.name}`;
      remove.addEventListener('click', () => {
        referenceImages.splice(index, 1);
        renderReferencePreviews();
      });
      wrap.append(image, remove);
      referencePreviews.append(wrap);
    });
    referencePreviews.hidden = referenceImages.length === 0;
    syncModelForReferences();
  }

  function syncModelForReferences() {
    promptInput.placeholder = activeSource ? 'Describe what to change…' : 'Describe an image to create…';
    if (!modelSelect) return;
    const hasReferences = referenceImages.length > 0 || activeSource !== null;
    const sunburst = [...modelSelect.options].find((option) => option.dataset.supportsEdits === 'true');
    if (hasReferences && sunburst) {
      modelSelect.value = sunburst.value;
      modelSelect.disabled = true;
    } else {
      modelSelect.disabled = false;
    }
  }

  function addReferenceImage(file) {
    if (!file) return;
    if (![...(modelSelect?.options || [])].some((option) => option.dataset.supportsEdits === 'true')) {
      WebUI.notice('Image editing is not currently enabled by the administrator.', { title: 'Image editing unavailable' });
      return;
    }
    if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
      WebUI.notice('Reference images must be PNG, JPEG, or WebP files.', { title: 'Unsupported reference image' });
      return;
    }
    const reader = new FileReader();
    reader.onload = () => {
      referenceImages.push({name: file.name || 'Reference image', dataUrl: reader.result});
      renderReferencePreviews();
    };
    reader.readAsDataURL(file);
  }

  referenceTrigger?.addEventListener('click', () => referenceInput?.click());
  referenceInput?.addEventListener('change', () => {
    [...referenceInput.files].forEach(addReferenceImage);
    referenceInput.value = '';
  });
  promptInput.addEventListener('paste', (event) => {
    [...(event.clipboardData?.items || [])].forEach((item) => {
      if (item.type.startsWith('image/')) {
        event.preventDefault();
        addReferenceImage(item.getAsFile());
      }
    });
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const prompt = promptInput.value.trim();
    if (!prompt || submit.disabled) return;

    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    submit.disabled = true;
    submit.setAttribute('aria-busy', 'true');
    form.setAttribute('aria-busy', 'true');
    if (referenceTrigger) referenceTrigger.disabled = true;
    if (modelSelect) modelSelect.disabled = true;
    submit.textContent = 'Generating…';
    const progress = document.createElement('div');
    progress.className = 'image-generating';
    progress.textContent = 'Creating your image…';
    results.append(progress);
    scrollResultsToLatest();

    try {
      const response = await fetch('/ai-plus/agent-workspace/generate-image', {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json'},
        body: JSON.stringify({prompt, conversation_id: conversationId, reference_images: referenceImages.map((image) => image.dataUrl), source_message_id: activeSource?.messageId, model: modelSelect?.value}),
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Image generation failed. Please try again.');

      const quota = data.token_quota;
      const quotaText = document.querySelector('[data-token-quota]');
      if (quota && quotaText) {
        const format = (units) => (Number(units) / 1000).toLocaleString(undefined, { maximumFractionDigits: 3 });
        quotaText.textContent = `${format(quota.used)} / ${format(quota.limit)} credits used`;
      }

      conversationId = data.conversation_id;
      appendImage({url: data.image_url, prompt: data.prompt, messageId: data.image_message_id, downloadUrl: data.download_url, isLatest: true});
      promptInput.value = '';
      promptInput.style.height = '';
      referenceImages = [];
      renderReferencePreviews();
      window.history.replaceState({}, '', `/ai-plus/agent-workspace/images?conversation_id=${conversationId}`);
    } catch (error) {
      await WebUI.notice(error.message || 'Image generation failed. Please try again.', { title: 'Could not generate image' });
    } finally {
      progress.remove();
      submit.disabled = false;
      submit.removeAttribute('aria-busy');
      form.removeAttribute('aria-busy');
      if (referenceTrigger) referenceTrigger.disabled = false;
      syncModelForReferences();
      submit.innerHTML = 'Generate image <span>→</span>';
    }
  });
});
