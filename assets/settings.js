(() => {
  const provider = document.querySelector('[data-ff-provider]');
  const models = document.querySelector('[data-ff-model]');
  if (!provider || !models) return;
  const id = models.form.elements.model;
  const update = () => {
    models.value = '';
    for (const option of models.options) {
      option.hidden = Boolean(option.dataset.provider && option.dataset.provider !== provider.value);
      option.disabled = option.hidden;
    }
  };
  provider.addEventListener('change', () => { id.value = ''; update(); });
  models.addEventListener('change', () => {
    if (models.value) id.value = models.value;
    models.value = '';
  });
  update();
})();
