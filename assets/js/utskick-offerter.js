/*
 * Utskick > Offerter: förhandsvisningens läge (KOM-111).
 * Läge: normal | hidden | full, på [data-mall-layout] som data-preview.
 * localStorage-nyckel: flow.utskick.offerter.preview (bara normal eller hidden; helskärm är tillfällig och sparas aldrig).
 * Saknas Storage (privat läge) gäller valet bara den här sidvisningen.
 * Esc eller «Stäng helskärm» går tillbaka till föregående läge (annars normal).
 */
(function () {
  'use strict';
  var KEY = 'flow.utskick.offerter.preview';
  // Roten hämtas på nytt vid varje läge: shell.js byter main.innerHTML när en mall väljs, så en cachad nod kopplas loss.
  function rot() { return document.querySelector('[data-mall-layout]'); }
  function lage() {
    var r = rot();
    return (r && r.getAttribute('data-preview')) || 'normal';
  }
  var mode = lage();
  var prev = mode === 'full' ? 'normal' : mode;

  function save(m) {
    if (m !== 'normal' && m !== 'hidden') { return; }
    try { window.localStorage.setItem(KEY, m); } catch (e) { /* bara sessionen */ }
  }
  function set(m) {
    if (m !== 'normal' && m !== 'hidden' && m !== 'full') { m = 'normal'; }
    mode = lage();
    if (m === 'full' && mode !== 'full') { prev = mode; }
    mode = m;
    var root = rot();
    if (root) { root.setAttribute('data-preview', m); }
    save(m === 'full' ? prev : m);
  }
  function back() { set(prev === 'full' ? 'normal' : prev); }

  document.addEventListener('click', function (ev) {
    var b = ev.target && ev.target.closest ? ev.target.closest('[data-mall-preview-set]') : null;
    if (!b) { return; }
    var v = b.getAttribute('data-mall-preview-set');
    if (v === 'back') { back(); } else { set(v); }
    var meny = b.closest('[data-mall-meny]');
    if (meny) { meny.removeAttribute('open'); }
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') { return; }
    if (lage() === 'full') { back(); return; }
    var open = document.querySelector('[data-mall-meny][open]');
    if (open) { open.removeAttribute('open'); }
  });

  // Osparat i spara-formuläret: varna innan navigering eller annan POST. Tål att formuläret saknas.
  var form = document.getElementById('mall-spara-form');
  if (!form) { return; }
  function snap() {
    var out = [];
    for (var i = 0; i < form.elements.length; i++) {
      var el = form.elements[i];
      if (!el.name) { continue; }
      out.push(el.name + '=' + ((el.type === 'checkbox' || el.type === 'radio') ? (el.checked ? '1' : '0') : el.value));
    }
    return out.join('\n');
  }
  var base = snap();
  var saving = false;
  function dirty() { return !saving && snap() !== base; }
  var MSG = 'Kasta osparade ändringar?';
  window.addEventListener('beforeunload', function (ev) {
    if (dirty()) { ev.preventDefault(); ev.returnValue = ''; }
  });
  form.addEventListener('submit', function () { saving = true; });
  window.addEventListener('pageshow', function () { saving = false; });
  document.addEventListener('click', function (ev) {
    var a = ev.target && ev.target.closest ? ev.target.closest('[data-mall-lista] a[href]') : null;
    if (!a || !dirty()) { return; }
    var href = a.getAttribute('href') || '';
    if (a.target === '_blank' || a.hasAttribute('download') || href === '' || href.charAt(0) === '#') { return; }
    if (!window.confirm(MSG)) { ev.preventDefault(); return; }
    saving = true; // undvik webbläsarens beforeunload efter godkänd confirm
  });
  document.addEventListener('submit', function (ev) {
    if (ev.target === form) { return; }
    if (!dirty()) { return; }
    if (!window.confirm(MSG)) { ev.preventDefault(); return; }
    saving = true;
  });

  // Förhandsvisning medan man skriver (KOM-111 PR 3): debounce, läsande anrop, ingen sparning.
  // Rör inte saving eller base, så osparat-varningen gäller som förut. Fel eller avbrott lämnar senaste visningen.
  var subj = form.elements.subject;
  var bodyEl = form.elements.body;
  var mallEl = form.elements.mall;
  var visning = document.querySelector('.mall-forhands');
  var amneEl = document.querySelector('[data-mall-forh-amne]');
  var csrfEl = form.elements._csrf;
  if (!visning || !subj || !bodyEl || typeof window.fetch !== 'function') { return; }
  var timer = null;
  var ctrl = null;
  var seq = 0;
  function visaFel() {
    var fel = visning.querySelector('.mall-forh-fel');
    if (!fel) {
      fel = document.createElement('p');
      fel.className = 'notis-audit mall-forh-fel';
      visning.insertBefore(fel, visning.firstChild);
    }
    fel.textContent = 'Förhandsvisningen kunde inte uppdateras.';
  }
  function hamta() {
    if (ctrl && typeof ctrl.abort === 'function') { ctrl.abort(); }
    ctrl = typeof window.AbortController === 'function' ? new window.AbortController() : null;
    var mitt = ++seq;
    var data = new window.URLSearchParams();
    data.set('action', 'offert.mall_forhands');
    data.set('mall', mallEl ? mallEl.value : '');
    data.set('subject', subj.value);
    data.set('body', bodyEl.value);
    data.set('_csrf', csrfEl ? csrfEl.value : '');
    var opt = { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, body: data };
    if (ctrl) { opt.signal = ctrl.signal; }
    window.fetch(form.getAttribute('action') || window.location.href, opt)
      .then(function (r) { return r.json().catch(function () { return null; }); })
      .then(function (j) {
        if (mitt !== seq) { return; }
        if (!j || !j.ok) { visaFel(); return; }
        visning.innerHTML = j.html;
        if (amneEl) { amneEl.textContent = j.subject; }
      })
      .catch(function (err) {
        // Avbruten hämtning (nyare skrivning tog över) är inget fel. Övrigt: kort text, senaste visningen står kvar.
        if (mitt !== seq || (err && err.name === 'AbortError')) { return; }
        visaFel();
      });
  }
  function planera() {
    if (timer) { window.clearTimeout(timer); }
    timer = window.setTimeout(hamta, 350);
  }
  subj.addEventListener('input', planera);
  bodyEl.addEventListener('input', planera);
})();
