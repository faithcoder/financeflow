(() => {
  const newKey = () => globalThis.crypto.randomUUID?.() ??
    Array.from(globalThis.crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join('');
  const readStatus = async (url, nonce, id, process = false) => {
    const body = new URLSearchParams({action: 'ff_invoice_status', _ajax_nonce: nonce, id: String(id)});
    if (process) body.set('process', '1');
    const response = await fetch(url, {method: 'POST', credentials: 'same-origin', body});
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.data?.message || 'Extraction status is unavailable.');
    return result.data;
  };
  document.querySelectorAll('[data-ff-extraction-status]').forEach(box => {
    const button = box.querySelector('button');
    const status = box.querySelector('[role=status]');
    button.addEventListener('click', async () => {
      button.disabled = true;
      status.textContent = 'Processing invoice…';
      try {
        const record = await readStatus(box.dataset.url, box.dataset.nonce, box.dataset.id, true);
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
          let next = await readStatus(form.dataset.url, form.dataset.nonce, record.id);
          if (next.extraction === 'queued' && next.process && remaining % 5 === 0)
            next = await readStatus(form.dataset.url, form.dataset.nonce, next.id, true).catch(() => next);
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
      data.set('action', 'ff_invoice_upload');
      data.set('_ajax_nonce', form.dataset.nonce);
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
      request.timeout = 60000;
      request.upload.onload = () => { status.textContent = 'File sent. Waiting for WordPress to save the transaction…'; };
      request.upload.onprogress = e => {
        if (e.lengthComputable) progress.value = Math.round(100 * e.loaded / e.total);
      };
      request.onload = () => {
        const result = request.response;
        if (request.status < 200 || request.status >= 300 || !result?.success || !result.data?.ref) {
          status.textContent = result?.data?.message || 'WordPress did not confirm the upload (HTTP ' + request.status + '). Retry the same file.';
          return;
        }
        const record = result.data;
        updateSummary(record);
        if (record.extraction === 'queued' && record.process) {
          readStatus(form.dataset.url, form.dataset.nonce, record.id, true).then(next => {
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
      request.onerror = () => { status.textContent = 'Connection interrupted. Retry the same file.'; };
      request.ontimeout = () => { status.textContent = 'WordPress did not respond within 60 seconds. Retry the same file to check whether it was saved.'; };
      request.onloadend = () => {
        controls.forEach(control => { control.disabled = false; });
        progress.hidden = true;
      };
      request.send(data);
    });
  });
})();
