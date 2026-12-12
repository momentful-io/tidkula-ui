/* SPDX-License-Identifier: AGPL-3.0-only */
(() => {
  const texts = JSON.parse(document.querySelector('#ui-messages').textContent);
  const theme = document.querySelector('#theme');
  theme.value = document.documentElement.dataset.theme || 'system';
  document.querySelector('.theme-control').hidden = false;
  theme.addEventListener('change', () => {
    document.documentElement.dataset.theme = theme.value;
    try {
      localStorage.setItem('tidkula-theme', theme.value);
    } catch {}
  });
  const toggle = document.querySelector('.menu-toggle');
  const navigation = document.querySelector('#navigation');
  const header = document.querySelector('.site-header');
  const mobile = matchMedia('(max-width: 640px)');
  toggle.hidden = false;

  function syncMenu(open) {
    header.dataset.open = String(open);
    navigation.inert = mobile.matches && !open;
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? texts.menuClose : texts.menuOpen);
  }
  toggle.addEventListener('click', () => syncMenu(toggle.getAttribute('aria-expanded') !== 'true'));
  mobile.addEventListener('change', () => syncMenu(false));
  navigation.addEventListener('click', () => syncMenu(false));
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
      syncMenu(false);
      toggle.focus();
    }
  });
  document.addEventListener('click', event => {
    if (!event.target.closest('.header-inner')) syncMenu(false);
  });
  document.addEventListener('focusin', event => {
    if (!header.contains(event.target)) syncMenu(false);
  });
  syncMenu(false);
  for (const form of document.querySelectorAll('.search-form')) {
    // Empty fields remove criteria, including when a result-page dialog submits immediately.
    form.addEventListener('formdata', event => {
      for (const [name, value] of [...event.formData.entries()])
        if (typeof value === 'string' && !value.trim()) event.formData.delete(name);
    });
    for (const button of form.querySelectorAll('[data-dialog]')) {
      button.hidden = false;
      const key = button.dataset.dialog.replace('filter-', '');
      const fields = form.querySelector(`[data-filter="${key}"]`);
      const dialog = document.createElement('dialog');
      dialog.className = 'filter-dialog';
      dialog.id = button.dataset.dialog;
      const heading = document.createElement('div');
      heading.className = 'dialog-heading';
      const title = document.createElement('h2');
      title.id = `${dialog.id}-title`;
      title.textContent = fields.querySelector('legend').textContent;
      dialog.setAttribute('aria-labelledby', title.id);
      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'dialog-close';
      close.setAttribute('aria-label', texts.cancelClose);
      close.append(document.querySelector('#dialog-close-icon').content.cloneNode(true));
      heading.append(title, close);
      const actions = document.createElement('div');
      actions.className = 'dialog-actions';
      const ok = document.createElement('button');
      ok.type = 'button';
      ok.className = 'primary';
      ok.textContent = texts.ok;
      const cancel = document.createElement('button');
      cancel.type = 'button';
      cancel.className = 'secondary';
      cancel.textContent = texts.cancel;
      const clear = document.createElement('button');
      clear.type = 'button';
      clear.className = 'secondary dialog-clear';
      clear.textContent = texts.clear;
      actions.append(ok, cancel, clear);
      dialog.append(heading, fields, actions);
      form.append(dialog);
      const inputs = [...fields.querySelectorAll('input,select')];
      let saved = [];
      let applied = false;

      function restore() {
        inputs.forEach((input, index) => {
          input.value = saved[index];
          input.setCustomValidity('');
        });
      }
      if (key === 'publisher') {
        const select = inputs[0];
        let next = select.dataset.directory;
        const more = document.createElement('button');
        more.type = 'button';
        more.className = 'secondary publisher-more';
        more.textContent = texts.loadPublishers;
        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        fields.append(more, status);
        async function loadPublishers() {
          if (!next || more.disabled) return;
          more.disabled = true;
          try {
            const url = new URL(next, location.href);
            if (url.origin !== location.origin) throw new Error('Invalid directory');
            const response = await fetch(url, {
              credentials: 'omit',
              redirect: 'error'
            });
            if (!response.ok) throw new Error('Directory unavailable');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            for (const link of page.querySelectorAll('.directory-list a')) {
              const uri = new URL(link.getAttribute('href'), location.href).searchParams.get('id');
              if (uri && ![...select.options].some(option => option.value === uri)) select.add(new Option(link.textContent.trim(), uri));
            }
            next = page.querySelector('.pagination a[rel=next]')?.getAttribute('href');
            more.textContent = texts.morePublishers;
            more.hidden = !next;
            status.textContent = '';
          } catch {
            status.textContent = texts.publishersUnavailable;
          } finally {
            more.disabled = false;
          }
        }
        more.addEventListener('click', loadPublishers);
        button.addEventListener('click', () => {
          if (next === select.dataset.directory) loadPublishers();
        });
      }
      button.addEventListener('click', () => {
        saved = inputs.map(input => input.value);
        clear.hidden = !saved.some(Boolean);
        applied = false;
        dialog.showModal();
        inputs[0]?.focus();
      });

      function dismiss() {
        restore();
        dialog.close();
      }
      close.addEventListener('click', dismiss);
      cancel.addEventListener('click', dismiss);
      dialog.addEventListener('cancel', () => {
        restore();
      });
      dialog.addEventListener('close', () => {
        if (!applied) restore();
        button.focus();
      });
      dialog.addEventListener('click', event => {
        if (event.target === dialog) {
          const rect = dialog.getBoundingClientRect();
          if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dismiss();
        }
      });

      function apply() {
        if (!inputs.every(input => input.reportValidity())) return;
        if (key === 'date' && inputs[0].value && inputs[1].value && inputs[0].value > inputs[1].value) {
          inputs[1].setCustomValidity(texts.invalidDateRange);
          inputs[1].reportValidity();
          return;
        }
        applied = true;
        const values = inputs.map(input => input.tagName === 'SELECT' ? (input.value ? input.selectedOptions[0].textContent.trim() : '') : input.value);
        const value = key === 'date'
          ? (values[0] && values[1] ? values.join(' – ') : values[0] ? texts.dateFrom.replace('%date%', values[0]) : values[1] ? texts.dateTo.replace('%date%', values[1]) : '')
          : values.filter(Boolean).join(' ');
        button.textContent = value || texts.filters[key];
        button.classList.toggle('active', Boolean(value));
        dialog.close();
        if (form.dataset.immediate === 'true') form.requestSubmit();
      }
      inputs.forEach(input => {
        input.addEventListener('input', () => inputs.forEach(field => field.setCustomValidity('')));
        input.addEventListener('keydown', event => {
          if (event.key === 'Enter') {
            event.preventDefault();
            apply();
          }
        });
      });
      ok.addEventListener('click', apply);
      clear.addEventListener('click', () => {
        inputs.forEach(input => {
          input.value = '';
          input.setCustomValidity('');
        });
        apply();
      });
    }
  }
})();
