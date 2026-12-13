(() => {
  const form = document.querySelector('[data-ff-ai-settings]');
  if (!form) return;
  const provider = form.querySelector('[data-ff-provider]');
  const models = form.querySelector('[data-ff-model]');
  const feedback = form.querySelector('[data-ff-feedback]');
  const id = form.elements.model;
  const filterModels = () => {
    models.value = '';
    for (const option of models.options) {
      option.hidden = Boolean(option.dataset.provider && option.dataset.provider !== provider.value);
      option.disabled = option.hidden;
    }
  };
  provider.addEventListener('change', () => { id.value = ''; filterModels(); });
  models.addEventListener('change', () => {
    if (models.value) id.value = models.value;
    models.value = '';
  });
  filterModels();

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (form.getAttribute('aria-busy') === 'true') return;
    const data = new FormData(form);
    const operation = event.submitter?.value || 'save';
    data.set('action', 'ff_ai_settings_save');
    data.set('operation', operation);
    const controls = [...form.elements].filter(control => !control.disabled);
    form.setAttribute('aria-busy', 'true');
    controls.forEach(control => { control.disabled = true; });
    feedback.textContent = operation === 'test' ? 'Saving and testing connection…' : 'Saving settings…';
    try {
      const response = await fetch(form.dataset.ajaxUrl, {method: 'POST', credentials: 'same-origin', body: data});
      const result = await response.json();
      const status = result.data || {};
      for (const key of form.querySelectorAll('[data-key-status]')) {
        const name = key.dataset.keyStatus;
        if (typeof status.keys?.[name] === 'boolean') {
          key.textContent = status.keys[name] ? 'Configured' : 'Unconfigured';
          if (result.success || status.settings_saved) form.elements['key_' + name].value = '';
        }
      }
      if ((result.success || status.settings_saved) && typeof status.provider === 'string') {
        provider.value = status.provider;
        id.value = status.model || '';
      }
      if (result.success && operation === 'test' && status.provider) {
        for (const option of [...models.options]) if (option.dataset.provider === status.provider) option.remove();
        for (const [model, meta] of Object.entries(status.models || {})) {
          const details = [meta.image && 'images', meta.pdf && 'PDF', meta.free && 'verified zero-price listing', meta.unverified && 'document support unverified'].filter(Boolean);
          const option = new Option([model, ...details].join(' · '), model);
          option.dataset.provider = status.provider;
          models.add(option);
        }
        filterModels();
      }
      feedback.textContent = status.message || 'Could not save settings. Reopen the settings page and try again.';
    } catch {
      feedback.textContent = 'The server did not confirm the save. Try again or reopen Settings to check the saved status.';
    } finally {
      controls.forEach(control => { control.disabled = false; });
      filterModels();
      form.removeAttribute('aria-busy');
    }
  });
})();
