/*
 * Nyhetsbrev: den visuella editorn (vy=designa). Laddas bara på editorsidan.
 * GrapesJS 0.23.9 + preset-newsletter 1.0.2 ligger i assets/vendor/grapesjs/ (ingen CDN, ingen telemetri, ingen uppladdning).
 * Designen läses ur <script type="application/json" id="utsk-design-data"> som DATA och sparas i dolda fält i ett
 * vanligt formulär (nyhetsbrev.design_save). Servern saneras alltid om. Inget här litar på det som kommer från servern som markup.
 */
(function () {
  'use strict';

  var dataEl = document.getElementById('utsk-design-data');
  var root = document.querySelector('[data-view="designa"]');
  if (!dataEl || !root) {
    return;
  }
  if (typeof window.grapesjs === 'undefined') {
    // Sparaknapparna är disabled från PHP och förblir det: inget formulär kan postas med tomma fält.
    var fel = root.querySelector('[data-design="fel"]');
    if (fel) {
      fel.textContent = 'Editorn kunde inte startas (skriptet laddades inte). Ladda om sidan. Inget har ändrats.';
      fel.hidden = false;
    }
    return;
  }
  var data;
  try {
    data = JSON.parse(dataEl.textContent || '{}');
  } catch (e) {
    data = {};
  }
  var readonly = !!data.readonly;
  var palette = Array.isArray(data.palette) ? data.palette : [];
  var maxHtml = typeof data.max_html === 'number' ? data.max_html : 80000;
  var maxJson = typeof data.max_json === 'number' ? data.max_json : 1500000;
  var errEl = root.querySelector('[data-design="fel"]');
  var statusEl = root.querySelector('[data-design="status"]');
  var dirty = false;
  var version = 0; // ökar vid varje ändring; sparandet nollar dirty bara om versionen är oförändrad vid svaret
  var loading = false; // true medan en inläst design sätter sig (GrapesJS update-händelser därefter räknas inte som ändringar)
  var ready = false;

  var FONT = 'font-family:Arial,Helvetica,sans-serif;';
  var TBL = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tbody>';
  var END = '</tbody></table>';
  var TEXT = 'padding:8px 24px;' + FONT + 'font-size:16px;line-height:1.5;color:#222222';
  var BLOCKS = [
    { id: 'text', label: 'Text', category: 'Innehåll', content: TBL + '<tr><td data-gjs-type="text" style="' + TEXT + '">Skriv din text här.</td></tr>' + END },
    { id: 'rubrik', label: 'Rubrik', category: 'Innehåll', content: TBL + '<tr><td data-gjs-type="text" style="padding:24px 24px 8px 24px;' + FONT + 'color:#111111"><h1 style="margin:0;font-size:26px;line-height:1.25">Rubrik</h1></td></tr>' + END },
    { id: 'bild', label: 'Bild (https-adress)', category: 'Innehåll', activate: true, content: TBL + '<tr><td align="center" style="padding:8px 24px"><img src="" alt="" width="552" style="display:block;max-width:100%;height:auto;border:0"></td></tr>' + END },
    { id: 'knapp', label: 'Knapp', category: 'Innehåll', content: TBL + '<tr><td style="padding:16px 24px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tbody><tr><td bgcolor="#1f4d3a" style="background-color:#1f4d3a;border-radius:6px"><a href="" style="display:inline-block;padding:12px 22px;' + FONT + 'font-size:16px;color:#ffffff;text-decoration:none">Knapptext</a></td></tr></tbody></table></td></tr>' + END },
    { id: 'kolumner', label: 'Två kolumner', category: 'Layout', content: TBL + '<tr><td width="50%" valign="top" data-gjs-type="text" style="' + TEXT + '">Kolumn 1</td><td width="50%" valign="top" data-gjs-type="text" style="' + TEXT + '">Kolumn 2</td></tr>' + END },
    { id: 'avdelare', label: 'Avdelare', category: 'Layout', content: TBL + '<tr><td style="padding:8px 24px"><hr style="border:0;border-top:1px solid #dddddd;margin:0"></td></tr>' + END },
    { id: 'fornamn', label: 'Hej {{fornamn}}', category: 'Innehåll', content: TBL + '<tr><td data-gjs-type="text" style="' + TEXT + '">Hej {{fornamn}},</td></tr>' + END }
  ];

  var SV = {
    assetManager: { addButton: 'Lägg till bild', inputPlh: 'https://…', modalTitle: 'Välj bild', uploadTitle: '' },
    styleManager: { empty: 'Markera ett element för att formatera det.' },
    traitManager: { empty: 'Markera ett element för att se inställningarna.', label: 'Inställningar' },
    domComponents: { names: { '': 'Ruta', wrapper: 'Brev', text: 'Text', image: 'Bild', link: 'Länk', row: 'Rad', cell: 'Cell' } },
    deviceManager: { device: 'Enhet', devices: { desktop: 'Dator', mobile: 'Mobil' } },
    panels: { buttons: { titles: { preview: 'Förhandsgranska', fullscreen: 'Helskärm', 'sw-visibility': 'Visa ramar', undo: 'Ångra', redo: 'Gör om' } } }
  };


  function showError(msg) {
    if (!errEl) {
      return;
    }
    errEl.textContent = msg;
    errEl.hidden = !msg;
    if (msg && statusEl) {
      statusEl.hidden = true;
    }
    if (msg && errEl.scrollIntoView) {
      errEl.scrollIntoView({ block: 'nearest' });
    }
  }
  function showStatus(msg) {
    if (!statusEl) {
      return;
    }
    statusEl.textContent = msg;
    statusEl.hidden = !msg;
    if (msg && errEl) {
      errEl.hidden = true;
    }
  }
  function bytes(text) {
    return new TextEncoder().encode(text).length;
  }

  /* Ingen validering av design_json här: servern är enda porten (vid skrivning och vid läsning, se data.design_error). */

  var editor = window.grapesjs.init({
    container: '#gjs',
    height: '640px',
    width: 'auto',
    fromElement: false,
    storageManager: false,
    telemetry: false,
    cssIcons: '',
    plugins: ['grapesjs-preset-newsletter'],
    pluginsOpts: { 'grapesjs-preset-newsletter': { inlineCss: true } },
    assetManager: { upload: false, assets: [], noAssets: 'Inga bilder. Skriv en https-adress ovan.' },
    i18n: { locale: 'sv', detectLocale: false, messages: { sv: SV } },
    deviceManager: { devices: [{ id: 'desktop', name: 'Dator' }, { id: 'mobile', name: 'Mobil', width: '375px' }] },
    canvas: { styles: [], scripts: [] },
    protectedCss: ''
  });
  root.classList.toggle('is-readonly', readonly);

  function installBlocks() {
    editor.Blocks.getAll().reset();
    BLOCKS.forEach(function (b) {
      editor.Blocks.add(b.id, { label: b.label, category: b.category, content: b.content, activate: !!b.activate, select: true, attributes: { title: b.label } });
    });
  }

  function removePresetExtras() {
    try {
      editor.Panels.removeButton('options', 'gjs-open-import-template');
    } catch (e) { /* finns inte */ }
    try {
      var devices = editor.Panels.getPanel('devices-c');
      if (devices) {
        devices.set('visible', false);
      }
    } catch (e2) { /* finns inte */ }
  }

  /* Ger true när designen laddades (eller inget fanns att ladda), false när laddningen avbröts (inget fail-open). */
  function loadDesign(src) {
    if (typeof src.design_error === 'string' && src.design_error !== '') {
      showError(src.design_error + ' Designen laddades inte och kan inte sparas över härifrån. Inget har ändrats på servern.');
      return false;
    }
    var raw = typeof src.design_json === 'string' ? src.design_json.trim() : '';
    var html = typeof src.design_html === 'string' ? src.design_html : '';
    if (raw === '' || raw === '{}' || raw === '[]') {
      // Ingen editorfil (tom design eller en startmall): servern har redan sanerat design_html.
      editor.setComponents(html.trim() !== '' ? html : '');
      return true;
    }
    var proj = null;
    try {
      proj = JSON.parse(raw);
    } catch (e) {
      proj = null;
    }
    if (!proj || typeof proj !== 'object' || !Array.isArray(proj.pages)) {
      showError('Designfilen går inte att läsa. Den laddades inte. Inget har ändrats på servern.');
      return false;
    }
    editor.loadProjectData(proj);
    return true;
  }

  function lockReadonly() {
    // Skrivskyddat: iframen tar emot pekare (så att scroll fungerar) men inget går att markera, redigera eller dra.
    editor.getWrapper().onAll(function (c) {
      c.set({ selectable: false, hoverable: false, editable: false, draggable: false, droppable: false, removable: false, copyable: false, highlightable: false });
    });
    editor.on('component:add', function (c) {
      c.set({ selectable: false, hoverable: false, editable: false, draggable: false, droppable: false, removable: false });
    });
    // Länkar i canvas navigerar aldrig och tangenter når inte editorn.
    var doc = editor.Canvas.getDocument();
    if (doc) {
      doc.addEventListener('click', function (ev) {
        if (ev.target && ev.target.closest && ev.target.closest('a')) {
          ev.preventDefault();
        }
      }, true);
      doc.addEventListener('keydown', function (ev) {
        if (ev.key !== 'PageDown' && ev.key !== 'PageUp' && ev.key !== 'ArrowDown' && ev.key !== 'ArrowUp' && ev.key !== 'Home' && ev.key !== 'End' && ev.key !== ' ') {
          ev.stopPropagation();
          ev.preventDefault();
        }
      }, true);
    }
  }

  /* Webbläsaren skriver ut förkortningar (margin:0) som alla delegenskaper, vilket spränger storleksgränsen.
   * Här slimmas stilarna: bara det servern släpper igenom (data.css_props) och fyra lika sidor blir en förkortning. */
  var CSS_OK = {};
  (Array.isArray(data.css_props) ? data.css_props : []).forEach(function (n) {
    CSS_OK[n] = true;
  });
  /* Delar på ; utanför citat och parenteser (url(data:...;base64,...), 'Font; namn'). */
  function splitDecls(text) {
    var out = [];
    var buf = '';
    var depth = 0;
    var quote = '';
    for (var i = 0; i < text.length; i++) {
      var ch = text.charAt(i);
      if (quote) {
        if (ch === quote) {
          quote = '';
        }
      } else if (ch === '"' || ch === "'") {
        quote = ch;
      } else if (ch === '(') {
        depth++;
      } else if (ch === ')') {
        depth = Math.max(0, depth - 1);
      } else if (ch === ';' && depth === 0) {
        out.push(buf);
        buf = '';
        continue;
      }
      buf += ch;
    }
    out.push(buf);
    return out;
  }
  function slimStyle(text) {
    var map = {};
    var order = [];
    splitDecls(text).forEach(function (decl) {
      var pos = decl.indexOf(':');
      if (pos < 0) {
        return;
      }
      var name = decl.slice(0, pos).trim().toLowerCase();
      var value = decl.slice(pos + 1).trim().replace(/\s+/g, ' ');
      if (name === '' || value === '') {
        return;
      }
      if (!(name in map)) {
        order.push(name);
      }
      map[name] = value;
    });
    ['margin', 'padding'].forEach(function (base) {
      var sides = ['top', 'right', 'bottom', 'left'].map(function (x) {
        return map[base + '-' + x];
      });
      if (sides.every(function (v) { return v !== undefined; })) {
        ['top', 'right', 'bottom', 'left'].forEach(function (x) { delete map[base + '-' + x]; });
        map[base] = sides[0] === sides[1] && sides[1] === sides[2] && sides[2] === sides[3] ? sides[0] : sides.join(' ');
        order.push(base);
      }
    });
    var bs = ['top', 'right', 'bottom', 'left'].map(function (x) { return map['border-' + x + '-style']; });
    if (bs.every(function (v) { return v === 'none'; })) {
      ['top', 'right', 'bottom', 'left'].forEach(function (x) {
        delete map['border-' + x + '-style'];
        delete map['border-' + x + '-width'];
        delete map['border-' + x + '-color'];
      });
      map.border = '0';
      order.push('border');
    }
    return order.filter(function (n, i) { return map[n] !== undefined && CSS_OK[n] && order.indexOf(n) === i; })
      .map(function (n) { return n + ':' + map[n]; }).join(';');
  }
  function slim(html) {
    var doc = new DOMParser().parseFromString(html, 'text/html');
    Array.prototype.forEach.call(doc.body.querySelectorAll('[style]'), function (el) {
      var next = slimStyle(el.getAttribute('style') || '');
      if (next === '') {
        el.removeAttribute('style');
      } else {
        el.setAttribute('style', next);
      }
    });
    return doc.body.innerHTML;
  }

  function inlinedHtml() {
    var html = editor.runCommand('gjs-get-inlined-html');
    return slim(typeof html === 'string' ? html : editor.getHtml());
  }

  function problems(html, json) {
    var doc = new DOMParser().parseFromString(html, 'text/html');
    var imgs = doc.querySelectorAll('img');
    for (var i = 0; i < imgs.length; i++) {
      if (!/^https:\/\//i.test(imgs[i].getAttribute('src') || '')) {
        return 'En bild saknar https-adress. Dubbelklicka på bilden och skriv adressen, eller ta bort bilden.';
      }
    }
    var links = doc.querySelectorAll('a');
    for (var j = 0; j < links.length; j++) {
      var href = (links[j].getAttribute('href') || '').trim();
      if (!/^(https:\/\/|mailto:|tel:|\{\{)/i.test(href)) {
        return 'Länken eller knappen "' + (links[j].textContent || '').trim() + '" saknar adress. Markera den och fyll i länken (https://…).';
      }
    }
    if (bytes(html) > maxHtml) {
      return 'Designen är för stor (' + Math.round(bytes(html) / 1000) + ' kB av högst ' + Math.round(maxHtml / 1000) + ' kB). Ta bort innehåll.';
    }
    if (bytes(json) > maxJson) {
      return 'Designfilen är för stor (högst ' + Math.round(maxJson / 1000000 * 10) / 10 + ' MB). Ta bort innehåll.';
    }
    return '';
  }

  /* Fyller dolda fält. Postar aldrig tomt: ett tomt html-fält ger fel i stället för att nolla en sparad design. */
  function fill(form) {
    var html = inlinedHtml();
    var json = JSON.stringify(editor.getProjectData());
    if (html.trim() === '' || json.trim() === '') {
      showError('Designen är tom. Lägg in något innan du sparar.');
      return false;
    }
    var bad = problems(html, json); // samma kontroll för design och mall: en mall med bild utan adress hade nekats av servern
    if (bad) {
      showError(bad);
      return false;
    }
    form.elements.html.value = html;
    form.elements.design_json.value = json;
    showError('');
    return true;
  }

  var OK_FLASH = { 'Utskick. Designen är sparad.': 1, 'Utskick. Mallen är sparad.': 1, 'Utskick. Mallen är inläst.': 1, 'Utskick. Mallen är arkiverad.': 1 };
  var busy = false;
  var bypassUnload = false;

  function setBusy(on) {
    busy = on;
    Array.prototype.forEach.call(root.querySelectorAll('form[data-fetch] button[type="submit"]'), function (b) {
      if (on) {
        b.disabled = true;
      } else if (!b.hasAttribute('data-needs-editor') || ready) {
        b.disabled = false;
      }
    });
  }

  function refreshTemplates(html) {
    var doc = new DOMParser().parseFromString(html, 'text/html');
    var fresh = doc.querySelector('.utsk-design-templates');
    var cur = root.querySelector('.utsk-design-templates');
    if (fresh && cur) {
      cur.innerHTML = fresh.innerHTML;
      setBusy(false);
    }
  }

  /* Läser in en design och nollar dirty först när GrapesJS update-händelserna efter inläsningen lugnat sig. */
  function loadSettled(src) {
    loading = true;
    var ok = loadDesign(src);
    window.setTimeout(function () {
      loading = false;
      if (ok) {
        dirty = false;
        version++;
      }
    }, 200);
    return ok;
  }

  /* Skickar ett formulär med fetch (samma CSRF-fält). Dirty nollas först vid ett godkänt svar; vid fel visas
   * servern svenska text i editorn och allt arbete finns kvar. */
  function send(form) {
    var action = (form.elements.action || {}).value || '';
    var isDesign = action === 'nyhetsbrev.design_save';
    var isTemplateSave = action === 'nyhetsbrev.template_save';
    if (action === 'nyhetsbrev.template_use') {
      var box = form.elements.replace_ok;
      if (dirty && !(box && box.checked)) {
        showError('Du har osparade ändringar. Bocka i "Ersätt nuvarande design" om mallen ska ersätta dem.');
        return;
      }
    }
    if ((isDesign || isTemplateSave) && !fill(form)) {
      return;
    }
    if (typeof window.fetch !== 'function') {
      bypassUnload = true; // äldre webbläsare: vanligt formulär
      form.submit();
      return;
    }
    var sentVersion = version;
    setBusy(true);
    showStatus('Sparar…');
    window.fetch(form.getAttribute('action'), { method: 'POST', body: new URLSearchParams(new FormData(form)), credentials: 'same-origin', redirect: 'follow' })
      .then(function (resp) {
        var flash = '';
        try {
          flash = new URL(resp.url).searchParams.get('flash') || '';
        } catch (e) {
          flash = '';
        }
        return resp.text().then(function (text) {
          return { flash: flash, text: text, ok: resp.ok };
        });
      })
      .then(function (res) {
        if (!res.ok || !OK_FLASH[res.flash]) {
          showError((res.flash || 'Servern svarade inte som väntat. Inget sparades.').replace(/^Utskick\. /, '') + ' Dina ändringar finns kvar i editorn.');
          setBusy(false);
          return;
        }
        var msg = res.flash.replace(/^Utskick\. /, '');
        if (isDesign) {
          if (version === sentVersion) {
            dirty = false; // inget har ändrats under tiden: allt är sparat
          } else {
            msg += ' Du har ändrat något efter att du tryckte Spara. Spara igen.';
          }
        } else if (action === 'nyhetsbrev.template_use') {
          var m = /<script type="application\/json" id="utsk-design-data">([\s\S]*?)<\/script>/.exec(res.text);
          var fresh = null;
          try {
            fresh = m ? JSON.parse(m[1]) : null;
          } catch (e) {
            fresh = null;
          }
          if (fresh && loadSettled(fresh)) {
            // dirty nollas när GrapesJS update-händelser lugnat sig (loadSettled)
          } else {
            showError('Mallen lästes in på servern men kunde inte visas. Ladda om sidan.');
            setBusy(false);
            return;
          }
        }
        if (action !== 'nyhetsbrev.design_save') {
          refreshTemplates(res.text);
        }
        showStatus(msg);
        setBusy(false);
      })
      .catch(function () {
        showError('Nätverksfel. Inget sparades. Dina ändringar finns kvar i editorn.');
        setBusy(false);
      });
  }

  root.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form || !form.hasAttribute || !form.hasAttribute('data-fetch')) {
      return;
    }
    ev.preventDefault(); // allt går via send(): inget formulär postas av webbläsaren med tomma fält
    if (busy || (form.querySelector('[data-needs-editor]') && !ready)) {
      return;
    }
    send(form);
  });

  window.addEventListener('beforeunload', function (ev) {
    if (dirty && !readonly && !bypassUnload) {
      ev.preventDefault();
      ev.returnValue = '';
    }
  });

  Array.prototype.forEach.call(root.querySelectorAll('[data-design-device]'), function (btn) {
    btn.addEventListener('click', function () {
      editor.setDevice(btn.getAttribute('data-design-device'));
      Array.prototype.forEach.call(root.querySelectorAll('[data-design-device]'), function (other) {
        other.setAttribute('aria-pressed', other === btn ? 'true' : 'false');
      });
    });
  });

  /* Färgval: kundens palett, till text eller bakgrund på markerat element. */
  var colorBox = root.querySelector('[data-design-colors]');
  if (colorBox && !readonly) {
    var mode = 'color';
    var sel = document.createElement('select');
    sel.setAttribute('aria-label', 'Färg gäller');
    [['color', 'Textfärg'], ['background-color', 'Bakgrund']].forEach(function (o) {
      var op = document.createElement('option');
      op.value = o[0];
      op.textContent = o[1];
      sel.appendChild(op);
    });
    sel.addEventListener('change', function () {
      mode = sel.value;
    });
    colorBox.appendChild(sel);
    palette.forEach(function (hex) {
      if (!/^#[0-9a-fA-F]{6}$/.test(hex)) {
        return;
      }
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'utsk-swatch';
      b.style.background = hex;
      b.setAttribute('aria-label', 'Färg ' + hex);
      b.addEventListener('click', function () {
        var target = editor.getSelected();
        if (!target) {
          showError('Markera ett element först.');
          return;
        }
        var style = {};
        style[mode] = hex;
        target.addStyle(style);
        showError('');
      });
      colorBox.appendChild(b);
    });
  }

  editor.onReady(function () {
    installBlocks();
    removePresetExtras();
    editor.on('update', function () {
      if (!loading) {
        dirty = true;
        version++;
      }
    });
    var okLoad = loadSettled(data);
    if (readonly) {
      lockReadonly();
    }
    if (okLoad) {
      ready = true;
      Array.prototype.forEach.call(root.querySelectorAll('[data-needs-editor]'), function (b) {
        b.disabled = false; // först nu går det att spara eller läsa in en mall
      });
    }
    root.setAttribute('data-ready', okLoad ? '1' : 'fel');
  });
  /* Testkrok: bara med ?test=1 i adressen (webbläsartestet), aldrig annars. */
  if (/[?&]test=1(&|$)/.test(window.location.search)) {
    window.__utskDesignEditor = editor;
  }
})();
