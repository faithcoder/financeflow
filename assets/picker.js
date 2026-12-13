(() => {
  const config = document.querySelector('[data-ff-pick="folder"]');
  if (!config) return;
  const status = document.querySelector('[data-picker-status]');
  document.querySelectorAll('[data-ff-pick]').forEach(button => button.addEventListener('click', async () => {
    status.textContent = 'Opening Google Picker…';
    try {
      const response = await fetch(config.dataset.url, {method: 'POST', headers: {'X-WP-Nonce': config.dataset.nonce}});
      const result = await response.json();
      if (!response.ok) throw Error(result.message || 'Google connection is unavailable.');
      if (!window.gapi) throw Error('Google Picker could not load.');
      window.gapi.load('picker', {callback: () => {
        const pick = google.picker;
        const folder = button.dataset.ffPick === 'folder';
        const view = new pick.DocsView(folder ? pick.ViewId.FOLDERS : pick.ViewId.SPREADSHEETS);
        if (folder) view.setIncludeFolders(true).setSelectFolderEnabled(true);
        new pick.PickerBuilder().addView(view).setOAuthToken(result.token).setDeveloperKey(result.key)
          .setAppId(result.project).setOrigin(location.origin).setCallback(data => {
            if (data.action === pick.Action.PICKED) {
              button.form.elements[button.dataset.ffPick].value = data.docs[0].id;
              status.textContent = 'Destination selected. Save and test the settings.';
            } else if (data.action === pick.Action.CANCEL) status.textContent = '';
          }).build().setVisible(true);
      }, onerror: () => { status.textContent = 'Google Picker could not load.'; }});
    } catch (error) { status.textContent = error.message; }
  }));
})();
