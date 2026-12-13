(() => {
  const newKey = () => globalThis.crypto.randomUUID?.() ??
    Array.from(globalThis.crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join('');
  const process = async (url, nonce) => {
    const response = await fetch(url, {method: 'POST', headers: {'X-WP-Nonce': nonce}});
    if (!response.ok) throw new Error('Extraction status is unavailable.');
    return response.json();
  };
  document.querySelectorAll('[data-ff-extraction-status]').forEach(box => {
    const button = box.querySelector('button');
    const status = box.querySelector('[role=status]');
    button.addEventListener('click', async () => {
      button.disabled = true;
      status.textContent = 'Processing invoice…';
      try {
        const record = await process(box.dataset.url, box.dataset.nonce);
        if (record.extraction === 'extracted') {
          status.textContent = 'Invoice details saved. Refresh this page to see the latest fields.';
        } else if (record.extraction_error) status.textContent = record.extraction_error;
        else status.textContent = 'Extraction is still queued or another job is running. Check again shortly.';
      } catch {
        status.textContent = 'Could not confirm extraction. Refresh to check its status.';
      } finally { button.disabled = false; }
    });
  });
  document.querySelectorAll('.ff-upload').forEach(form => {
    let file, objectUrl, key, pollTimer;
    const get = selector => form.querySelector(selector);
    const status = get('[data-status]');
    const preview = get('[data-preview]');
    const filename = get('[data-filename]');
    const button = get('[type=submit]');
    const link = get('[data-link]');
    const progress = get('progress');
    const updateSummary = record => {
      const details = [record.vendor, record.total == null ? '' : [record.total, record.currency].filter(Boolean).join(' ')].filter(Boolean);
      const warning = record.duplicate ? ' Possible duplicate.' : '';
      const extraction = ['queued', 'processing'].includes(record.extraction) ? ' Reading invoice details…' :
        record.extraction === 'failed' ? ' Automatic extraction failed. ' + (record.extraction_error || 'An admin can enter the details.') : '';
      status.textContent = 'Saved · ' + [record.ref, ...details].join(' · ') + '.' + warning + extraction;
      if (record.link) {
        link.href = record.link;
        link.hidden = false;
      }
    };
    const poll = async (record, remaining) => {
      if (!record.poll || remaining < 1 || !['queued', 'processing'].includes(record.extraction)) return;
      pollTimer = setTimeout(async () => {
        try {
          const response = await fetch(record.poll, {headers: {'X-WP-Nonce': form.dataset.nonce}});
          if (!response.ok) return;
          let next = await response.json();
          if (next.extraction === 'queued' && next.process && remaining % 5 === 0)
            next = await process(next.process, form.dataset.nonce).catch(() => next);
          updateSummary(next);
          poll(next, remaining - 1);
        } catch { /* The saved invoice is available in the register. */ }
      }, 6000);
    };
    form.querySelectorAll('[data-select]').forEach(control => {
      control.addEventListener('click', () => get('[data-file="' + control.dataset.select + '"]').click());
    });
    form.querySelectorAll('[data-file]').forEach(control => {
      control.addEventListener('change', () => {
        const selected = control.files[0];
        control.value = '';
        if (!selected) return;
        clearTimeout(pollTimer);
        link.hidden = true;
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = undefined;
        preview.hidden = true;
        preview.removeAttribute('src');
        if (selected.size > Number(form.dataset.max)) {
          file = undefined;
          filename.textContent = '';
          status.textContent = 'This file exceeds the upload size limit.';
          return;
        }
        file = selected;
        key = newKey();
        filename.textContent = selected.name;
        status.textContent = '';
        if (selected.type.startsWith('image/')) {
          objectUrl = URL.createObjectURL(selected);
          preview.src = objectUrl;
          preview.hidden = false;
        }
      });
    });
    form.addEventListener('submit', event => {
      event.preventDefault();
      if (!file) { status.textContent = 'Take a photo or choose a file first.'; return; }
      if (button.disabled) return;
      const data = new FormData(form);
      data.append('invoice', file);
      data.append('request_key', key);
      const controls = form.querySelectorAll('button');
      controls.forEach(control => { control.disabled = true; });
      progress.hidden = false;
      progress.value = 0;
      status.textContent = 'Uploading invoice…';
      const request = new XMLHttpRequest();
      request.open('POST', form.dataset.url);
      request.responseType = 'json';
      request.timeout = 120000;
      request.setRequestHeader('X-WP-Nonce', form.dataset.nonce);
      request.upload.onprogress = e => {
        if (e.lengthComputable) progress.value = Math.round(100 * e.loaded / e.total);
      };
      request.onload = () => {
        if (request.status < 200 || request.status >= 300) {
          status.textContent = request.response?.message || 'Upload failed. You can retry the same file.';
          return;
        }
        updateSummary(request.response);
        const record = request.response;
        if (record.extraction === 'queued' && record.process) {
          process(record.process, form.dataset.nonce).then(next => {
            if (key !== data.get('request_key')) return;
            updateSummary(next);
            poll(next, 30);
          }).catch(() => {
            if (key === data.get('request_key')) poll(record, 30);
          });
        } else poll(record, 30);
        file = undefined;
        form.reset();
        filename.textContent = '';
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = undefined;
        preview.hidden = true;
        preview.removeAttribute('src');
      };
      request.onerror = request.ontimeout = () => { status.textContent = 'Connection interrupted. Retry the same file.'; };
      request.onloadend = () => {
        controls.forEach(control => { control.disabled = false; });
        progress.hidden = true;
      };
      request.send(data);
    });
  });
})();
