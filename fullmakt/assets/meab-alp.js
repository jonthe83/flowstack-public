(function () {
  var form = document.querySelector('form[data-alp-form]');
  if (!form) return;
  var cfg = {};
  try { cfg = JSON.parse(form.getAttribute('data-alp') || '{}'); } catch (e) {}
  var msgs = cfg.messages || {};
  var fuse = form.elements['matarsakring'];
  var sol = form.elements['sol_kw'];
  var batt = form.elements['batteri_kwh'];
  var aid = form.elements['anlaggnings_id'];
  var els = Array.prototype.slice.call(form.querySelectorAll('input[data-alp-el]'));

  function num(v) {
    v = String(v || '').replace(/[\s ]/g, '');
    if (!/^\d+([.,]\d+)?$/.test(v)) return null;
    var n = parseFloat(v.replace(',', '.'));
    return n > 0 ? n : null;
  }
  function fmt(n) {
    if (Math.abs(n - Math.round(n)) < 0.0001) return String(Math.round(n));
    return String(Math.round(n * 100) / 100).replace('.', ',');
  }
  function set(id, v) { var o = document.getElementById(id); if (o) o.textContent = v || '-'; }

  // Beräknade fält. Servern räknar om allt själv.
  function compute() {
    var a = fuse ? fuse.value : '';
    var kw = cfg.fuseKw && cfg.fuseKw[a];
    set('alp-out-onskad', kw ? a : '');
    set('alp-out-kortslutning', kw ? a : '');
    var mark = cfg.markeffekt;
    set('alp-out-inmatning', kw && mark ? fmt(Math.min(mark, kw)) : '');
  }

  // Returnerar nyckel => 'missing'|'invalid' för det som saknas.
  function problems() {
    var p = {};
    if (aid && String(aid.value).replace(/\D/g, '').length !== 18) p.anlaggnings_id = aid.value.trim() === '' ? 'missing' : 'invalid';
    if (!fuse || !(cfg.fuseKw && cfg.fuseKw[fuse.value])) p.matarsakring = (fuse && fuse.value) ? 'invalid' : 'missing';
    var s = sol ? num(sol.value) : null;
    if (s === null || s > 100) p.sol_kw = (sol && sol.value.trim() !== '') ? 'invalid' : 'missing';
    if (batt) {
      var b = num(batt.value);
      if (b === null || b > 1000) p.batteri_kwh = batt.value.trim() !== '' ? 'invalid' : 'missing';
    }
    var n = els.filter(function (c) { return c.checked; }).length;
    if (n !== 1) p.elkopplare = n === 0 ? 'missing' : 'invalid';
    return p;
  }

  function show(key, kind) {
    var wrap = form.querySelector('[data-field="' + key + '"]');
    var err = document.getElementById('err-' + key);
    if (!wrap || !err) return;
    wrap.classList.toggle('is-invalid', !!kind);
    err.hidden = !kind;
    err.textContent = kind ? ((msgs[key] || {})[kind] || '') : '';
    var inp = wrap.querySelector('input[type=text], select');
    if (inp) inp.setAttribute('aria-invalid', kind ? 'true' : 'false');
  }

  function sync() {
    compute();
    if (typeof window.fullmaktSignatureReady === 'function' && window.fullmaktSignatureReady()) show('underskrift', '');
    if (typeof window.fullmaktSyncSubmit === 'function') window.fullmaktSyncSubmit();
  }

  // Används av app.js: Signera är spärrad tills allt tvingande är ifyllt.
  window.fullmaktExtraReady = function () { return Object.keys(problems()).length === 0; };

  form.addEventListener('input', function (ev) {
    var t = ev.target;
    if (t && t.name && form.querySelector('[data-field="' + t.name + '"]') && !problems()[t.name]) show(t.name, '');
    sync();
  });
  form.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t && t.hasAttribute && t.hasAttribute('data-alp-el') && t.checked) {
      els.forEach(function (c) { if (c !== t) c.checked = false; });
    }
    if (t && t.hasAttribute && t.hasAttribute('data-alp-el')) show('elkopplare', problems().elkopplare || '');
    sync();
  });
  form.addEventListener('focusout', function (ev) {
    var t = ev.target;
    if (!t || !t.name) return;
    var p = problems();
    if (t.name === 'anlaggnings_id' || t.name === 'sol_kw' || t.name === 'batteri_kwh' || t.name === 'matarsakring') show(t.name, p[t.name] || '');
  });

  // Capture: stoppar app.js submit-hanterare om något saknas, visar felen och går till det första.
  form.addEventListener('submit', function (ev) {
    var p = problems();
    var keys = Object.keys(p);
    var sigMissing = typeof window.fullmaktSignatureReady === 'function' && !window.fullmaktSignatureReady();
    if (!keys.length && !sigMissing) return;
    ev.preventDefault();
    ev.stopImmediatePropagation();
    ['anlaggnings_id', 'matarsakring', 'sol_kw', 'batteri_kwh', 'elkopplare'].forEach(function (k) { show(k, p[k] || ''); });
    show('underskrift', sigMissing ? 'missing' : '');
    if (sigMissing) keys.push('underskrift');
    var first = form.querySelector('[data-field="' + keys[0] + '"]');
    if (first) {
      if (first.scrollIntoView) first.scrollIntoView({ block: 'center' });
      var f = first.querySelector('input, select') || (document.getElementById('yta-skriv') && !document.getElementById('yta-skriv').hidden ? document.getElementById('skriv-namn') : document.getElementById('pad'));
      if (f && f.focus) { if (!f.hasAttribute('tabindex') && !/^(INPUT|SELECT|TEXTAREA|BUTTON)$/.test(f.tagName)) f.setAttribute('tabindex', '-1'); f.focus(); }
    }
  }, true);

  document.addEventListener('DOMContentLoaded', sync);
  sync();
})();
