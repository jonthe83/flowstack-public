/* Del 5 av app.js (filuppdelning, KOM-124): Offert, spara-fältet (data-js="offert-save-bar"). Fristående toppnivå-IIFE, laddas direkt efter app-offert-ev.js, i den här ordningen. */
(() => {
  function flowBootOffertSave() {
  const bar = document.querySelector('[data-js="offert-save-bar"]');
  const btn = document.querySelector('[data-js="offert-save"]');
  if (!bar || !btn) {
    return;
  }
  if (bar.dataset.flowBoot === '1') {
    return;
  }
  if (window.__flowOffertSaveBound) {
    window.__flowShellFallback = true;
    return;
  }
  window.__flowOffertSaveBound = true;
  bar.dataset.flowBoot = '1';

  function parseStandard() {
    try {
      const data = JSON.parse(bar.dataset.standard || '{}');
      return data && typeof data === 'object' ? data : {};
    } catch {
      return {};
    }
  }

  let standard = parseStandard();

  function numValue(el) {
    if (el.type === 'checkbox') {
      return el.checked ? 1 : 0;
    }
    const raw = String(el.value || '').replace(/\s/g, '').replace(',', '.');
    const n = Number(raw);
    return Number.isFinite(n) ? n : 0;
  }

  function currentValues() {
    const values = {};
    document.querySelectorAll('[data-js="offert"] [data-in], [data-js="offert-ev"] [data-in]').forEach((el) => {
      const key = el.dataset.in || '';
      if (!key || key === 'c23' || (key === 'g27' && el.dataset.auto === '1')) {
        return;
      }
      values[key] = numValue(el);
    });
    const typ = document.querySelector('[data-js="offert"] input[name="sigen_typ"]:checked');
    const kw = document.querySelector('[data-js="offert"] input[name="sigen_kw"]:checked');
    if (typ && typ.value) {
      values.sigen_typ = typ.value;
    }
    if (kw && kw.value) {
      values.sigen_kw = kw.value;
    }
    return values;
  }

  function sameNum(a, b) {
    return Math.round(Number(a)) === Math.round(Number(b));
  }

  function sameValue(key, a, b) {
    if (key === 'sigen_typ' || key === 'sigen_kw') {
      const left = a === undefined || a === null ? '' : String(a);
      const right = b === undefined || b === null ? '' : String(b);
      return left === right;
    }
    return sameNum(a, b);
  }

  function isDirty() {
    const cur = currentValues();
    const g27el = document.querySelector('[data-js="offert"] [data-in="g27"]');
    const g27Auto = !!(g27el && g27el.dataset.auto === '1');
    return Object.keys(standard).some((key) => (key === 'c23' || (key === 'g27' && g27Auto)) ? false : !sameValue(key, cur[key], standard[key]));
  }

  function syncSave() {
    const dirty = isDirty();
    bar.hidden = !dirty;
    bar.classList.toggle('is-on', dirty);
  }

  function csrfToken() {
    const meta = document.querySelector('meta[name="csrf"]');
    return meta ? meta.getAttribute('content') || '' : '';
  }

  function saveErrorEl() {
    let note = bar.querySelector('[data-js="offert-save-error"]');
    if (!note) {
      note = document.createElement('p');
      note.className = 'offert-save-error';
      note.setAttribute('role', 'alert');
      note.dataset.js = 'offert-save-error';
      note.hidden = true;
      bar.prepend(note);
    }
    return note;
  }

  function clearSaveError() {
    const note = bar.querySelector('[data-js="offert-save-error"]');
    if (!note) {
      return;
    }
    note.textContent = '';
    note.hidden = true;
  }

  function showSaveError(message) {
    const note = saveErrorEl();
    note.textContent = message || 'Kunde inte spara standard.';
    note.hidden = false;
    bar.hidden = false;
    bar.classList.add('is-on');
  }

  function saveStandard() {
    const values = currentValues();
    const body = new FormData();
    body.set('action', 'offert.defaults');
    body.set('_csrf', csrfToken());
    Object.keys(values).forEach((key) => {
      body.set(key, String(values[key]));
    });
    clearSaveError();
    btn.setAttribute('aria-busy', 'true');
    fetch(bar.dataset.action || 'index.php?p=offert', {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': csrfToken(),
        Accept: 'application/json',
      },
    }).then(async (res) => {
      let data = {};
      try {
        data = await res.json();
      } catch {
        data = {};
      }
      if (res.status === 503 || (data && (data.busy || data.retry))) {
        throw new Error('Servern är upptagen. Försök igen.');
      }
      if (!res.ok || (data && data.ok === false)) {
        const msg = data && typeof data.error === 'string' && data.error !== ''
          ? data.error
          : 'Kunde inte spara standard.';
        throw new Error(msg);
      }
      return data;
    }).then(() => {
      clearSaveError();
      standard = values;
      bar.dataset.standard = JSON.stringify(values);
      syncSave();
    }).catch((err) => {
      const msg = err && typeof err.message === 'string' && err.message !== ''
        ? err.message
        : 'Kunde inte spara standard.';
      showSaveError(msg);
    }).finally(() => {
      btn.removeAttribute('aria-busy');
    });
  }

  document.addEventListener('input', (event) => {
    if (event.target && event.target.matches && event.target.matches('[data-in]')) {
      syncSave();
    }
  });
  document.addEventListener('change', (event) => {
    const target = event.target;
    if (target && target.matches && target.matches('[data-in], input[name="sigen_typ"], input[name="sigen_kw"]')) {
      syncSave();
    }
  });
  document.addEventListener('click', (event) => {
    if (event.target && event.target.closest && event.target.closest('[data-js="offert-step"]')) {
      requestAnimationFrame(syncSave);
    }
  });
  btn.addEventListener('click', (event) => {
    event.preventDefault();
    saveStandard();
  });
  syncSave();
  }
  window.flowBootOffertSave = flowBootOffertSave;
  flowBootOffertSave();
})();
