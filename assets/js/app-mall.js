/* Del 8 av app.js (filuppdelning, KOM-124): Ordermall (data-js="ordrar-mall"). Fristående toppnivå-IIFE, laddas direkt efter app-rot.js, i den här ordningen. */
(() => {
  function flowBootMall() {
  const root = document.querySelector('[data-js="ordrar-mall"]');
  if (!root) {
    return;
  }
  if (root.dataset.flowBoot === '1') {
    return;
  }
  if (window.__flowMallBound) {
    window.__flowShellFallback = true;
    return;
  }
  window.__flowMallBound = true;
  root.dataset.flowBoot = '1';
  const pick = root.querySelector('[data-js="ordrar-mall-pick"]');
  const name = root.querySelector('[data-js="ordrar-mall-name"]');
  const save = root.querySelector('[data-js="ordrar-mall-save"]');
  const status = root.querySelector('[data-js="ordrar-mall-status"]');
  const kindBox = root.querySelector('.ordrar-mall-kind');
  if (!pick || !name || !save) {
    return;
  }

  function parseMallar() {
    try {
      const data = JSON.parse(root.dataset.mallar || '[]');
      return Array.isArray(data) ? data : [];
    } catch {
      return [];
    }
  }

  let mallar = parseMallar();

  function csrfToken() {
    const meta = document.querySelector('meta[name="csrf"]');
    return meta ? meta.getAttribute('content') || '' : '';
  }

  function currentKind() {
    const on = root.querySelector('.ordrar-mall-kind .chip.is-on');
    return on && on.getAttribute('data-kind') === 'sol' ? 'sol' : 'batteri';
  }

  function setKind(kind) {
    const next = kind === 'sol' ? 'sol' : 'batteri';
    root.querySelectorAll('.ordrar-mall-kind .chip').forEach((chip) => {
      chip.classList.toggle('is-on', chip.getAttribute('data-kind') === next);
    });
  }

  function rowLimit(name, fallback) {
    const n = Number(root.getAttribute(name) || '');
    return Number.isFinite(n) && n > 0 ? n : fallback;
  }

  const rowStart = rowLimit('data-rows-start', 10);
  const rowStep = rowLimit('data-rows-step', 5);
  const rowMax = rowLimit('data-rows-max', 100);

  function linesBox() {
    return root.querySelector('.ordrar-lines');
  }

  function blankRow() {
    const row = document.createElement('div');
    row.className = 'ordrar-line';
    row.innerHTML = '<input type="text" name="line_sku[]" placeholder="Artikelnummer" autocomplete="off">'
      + '<input type="text" name="line_title[]" placeholder="Artikelnamn" autocomplete="off">'
      + '<input type="number" name="line_qty[]" placeholder="Antal" min="0" step="1" inputmode="numeric">';
    return row;
  }

  function syncMore() {
    const more = root.querySelector('[data-js="ordrar-lines-more"]');
    if (!more) {
      return;
    }
    more.hidden = root.querySelectorAll('.ordrar-line').length >= rowMax;
  }

  function ensureRows(count) {
    const box = linesBox();
    if (!box) {
      return [];
    }
    const target = Math.max(1, Math.min(rowMax, count));
    let rows = [...box.querySelectorAll('.ordrar-line')];
    while (rows.length < target) {
      const row = blankRow();
      box.appendChild(row);
      rows.push(row);
    }
    while (rows.length > target) {
      const row = rows.pop();
      if (row) {
        row.remove();
      }
    }
    syncMore();
    return [...box.querySelectorAll('.ordrar-line')];
  }

  function readLines() {
    return [...root.querySelectorAll('.ordrar-line')].map((row) => {
      const sku = row.querySelector('[name="line_sku[]"]');
      const title = row.querySelector('[name="line_title[]"]');
      const qty = row.querySelector('[name="line_qty[]"]');
      const n = Number(String(qty && qty.value ? qty.value : '').replace(/\s/g, '').replace(',', '.'));
      return {
        sku: sku ? String(sku.value || '').trim() : '',
        title: title ? String(title.value || '').trim() : '',
        qty: Number.isFinite(n) ? n : 0,
      };
    }).filter((line) => line.sku || line.title || line.qty);
  }

  function fillLines(lines, mode) {
    const source = Array.isArray(lines) ? lines : [];
    const count = mode === 'mall'
      ? Math.min(rowMax, source.length + 1)
      : Math.min(rowMax, Math.max(rowStart, source.length));
    const rows = ensureRows(count);
    const padded = source.slice(0, rows.length).map((line) => ({
      sku: line && line.sku ? String(line.sku) : '',
      title: line && line.title ? String(line.title) : '',
      qty: line && (line.qty || line.qty === 0) ? line.qty : '',
    }));
    while (padded.length < rows.length) {
      padded.push({ sku: '', title: '', qty: '' });
    }
    rows.forEach((row, i) => {
      const sku = row.querySelector('[name="line_sku[]"]');
      const title = row.querySelector('[name="line_title[]"]');
      const qty = row.querySelector('[name="line_qty[]"]');
      const line = padded[i];
      if (sku) sku.value = line.sku;
      if (title) title.value = line.title;
      if (qty) qty.value = line.qty === 0 || line.qty === '0' ? '' : (line.qty || '');
    });
  }

  function fillMallPick(rows, selectedId) {
    const current = selectedId || pick.value;
    pick.innerHTML = '';
    const blank = document.createElement('option');
    blank.value = '';
    blank.textContent = 'Ny mall';
    pick.appendChild(blank);
    rows.forEach((mall) => {
      if (!mall || !mall.id) {
        return;
      }
      const opt = document.createElement('option');
      opt.value = mall.id;
      opt.textContent = mall.name || '';
      pick.appendChild(opt);
    });
    if (current && [...pick.options].some((o) => o.value === current)) {
      pick.value = current;
    }
  }

  function applyMall(mall) {
    if (!mall) {
      return;
    }
    setKind(mall.kind === 'sol' ? 'sol' : 'batteri');
    name.value = mall.name || '';
    fillLines(mall.lines || [], 'mall');
    if (mall.id) {
      pick.value = mall.id;
    }
  }

  function post(action, extra) {
    const body = new FormData();
    body.set('_csrf', csrfToken());
    body.set('action', action);
    Object.keys(extra || {}).forEach((key) => {
      body.set(key, extra[key]);
    });
    return fetch(root.dataset.action || 'index.php', {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': csrfToken(),
      },
      body,
      credentials: 'same-origin',
    }).then((res) => res.json());
  }

  if (kindBox) {
    kindBox.addEventListener('click', (ev) => {
      const chip = ev.target.closest('.chip');
      if (!chip) {
        return;
      }
      setKind(chip.getAttribute('data-kind') === 'sol' ? 'sol' : 'batteri');
    });
  }

  pick.addEventListener('change', () => {
    const id = pick.value;
    const mall = mallar.find((row) => row && row.id === id);
    if (mall) {
      applyMall(mall);
      return;
    }
    name.value = '';
    fillLines([], 'start');
  });

  const more = root.querySelector('[data-js="ordrar-lines-more"]');
  if (more) {
    more.addEventListener('click', () => {
      ensureRows(root.querySelectorAll('.ordrar-line').length + rowStep);
    });
  }
  syncMore();

  save.addEventListener('click', () => {
    if (status) {
      status.textContent = '';
    }
    post('inkop.save', {
      id: pick.value,
      name: name.value,
      kind: currentKind(),
      lines: JSON.stringify(readLines()),
    }).then((data) => {
      if (!data || !data.ok) {
        if (status) {
          status.textContent = (data && data.error) || 'Kunde inte spara.';
        }
        return;
      }
      const row = data.row || {};
      mallar = Array.isArray(row.mallar) ? row.mallar : mallar;
      root.dataset.mallar = JSON.stringify(mallar);
      fillMallPick(mallar, row.mall ? row.mall.id : '');
      if (row.mall) {
        applyMall(row.mall);
      }
      if (status) {
        status.textContent = 'Mall sparad.';
      }
    }).catch(() => {
      if (status) {
        status.textContent = 'Kunde inte spara.';
      }
    });
  });
  }
  window.flowBootMall = flowBootMall;
  flowBootMall();
})();
