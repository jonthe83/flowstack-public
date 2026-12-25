/* Gemensam sökkomponent (ES5, inga beroenden). Exponerar window.FlowSearch.
 * fold: gemener + å/ä/ö/ø/æ och accenter viks, samma som PHP flow_norm_fold.
 * attach: debounce, IME-säker inmatning, AbortController för serveranrop, lokal filtrering i en rAF-genomgång.
 * Ingen replaceState per tangent: URL:en skrivs först när debounce löpt ut. */
(function (w, d) {
  'use strict';

  var LABELS = { auto: 'Auto', mina: 'Mina', alla: 'Alla', allt: 'Även stängda' };
  var LABELS_CORE = { auto: 'Automatiskt', mina: 'Mina', alla: 'Alla', allt: 'Med avslutade' };
  /* Kundtexter (tenant ≥ 2) väljs när PHP markerat sidan med data-copy-core (flow_copy_attr()). Flow får de gamla. */
  function copyCore() { return !!d.querySelector('[data-copy-core="1"]'); }
  var cache = typeof WeakMap === 'function' ? new WeakMap() : null;

  function fold(s) {
    s = String(s == null ? '' : s).toLowerCase();
    if (s.normalize) {
      s = s.normalize('NFD').replace(/[̀-ͯ]/g, '');
    }
    return s.replace(/å|ä/g, 'a').replace(/ö/g, 'o').replace(/ø/g, 'o').replace(/æ/g, 'ae')
      .replace(/\s+/g, ' ').trim();
  }

  function textOf(el, getText) {
    if (cache) {
      var hit = cache.get(el);
      if (hit !== undefined) {
        return hit;
      }
    }
    var t = fold(getText(el));
    if (cache) {
      cache.set(el, t);
    }
    return t;
  }

  /* Snabblistan startar först vid 3 tecken, eller 4 siffror för telefon. Ingen server medan man skriver. */
  function quickOk(raw) {
    if (/^[\d\s+().\-]+$/.test(raw)) {
      return raw.replace(/\D/g, '').length >= 4;
    }
    return raw.length >= 3;
  }

  function matches(text, terms) {
    for (var i = 0; i < terms.length; i++) {
      if (text.indexOf(terms[i]) === -1) {
        return false;
      }
    }
    return true;
  }

  /* En genomgång: sätter hidden på varje element och returnerar antal synliga. */
  function filterList(items, getText, needle) {
    var terms = fold(needle).split(' ').filter(Boolean);
    var shown = 0;
    for (var i = 0; i < items.length; i++) {
      var el = items[i];
      var ok = !terms.length || matches(textOf(el, getText), terms);
      if (el.hidden !== !ok) {
        el.hidden = !ok;
      }
      if (ok) {
        shown++;
      }
    }
    return shown;
  }

  function scopeChips(container, scopes, current, onChange) {
    if (!container) {
      return;
    }
    container.innerHTML = '';
    scopes.forEach(function (s) {
      var b = d.createElement('button');
      b.type = 'button';
      b.className = 'chip';
      b.setAttribute('data-scope', s);
      b.setAttribute('aria-pressed', s === current ? 'true' : 'false');
      b.textContent = (copyCore() ? LABELS_CORE : LABELS)[s] || s;
      b.addEventListener('click', function () {
        [].forEach.call(container.querySelectorAll('[data-scope]'), function (x) {
          x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
        });
        if (onChange) {
          onChange(s);
        }
      });
      container.appendChild(b);
    });
  }

  /* Snabblistan under rutan: högst 8 träffar och alltid sista raden «↵ Sök överallt». Texter från servern sätts som text, aldrig som HTML. */
  function quickList(box, hits, q, onAll) {
    if (!box) {
      return;
    }
    box.innerHTML = '';
    var ul = d.createElement('ul');
    ul.className = 'flow-quick';
    hits.forEach(function (h) {
      var li = d.createElement('li');
      var a = d.createElement('a');
      a.href = h.href;
      a.textContent = h.t;
      li.appendChild(a);
      if (h.r2) {
        var sub = d.createElement('span');
        sub.className = 'flow-quick-sub';
        sub.textContent = ' ' + h.r2;
        li.appendChild(sub);
      }
      ul.appendChild(li);
    });
    var foot = d.createElement('li');
    var btn = d.createElement('button');
    btn.type = 'button';
    btn.className = 'flow-quick-all';
    btn.textContent = '↵ Sök överallt efter «' + q + '»';
    btn.addEventListener('click', function () { if (onAll) { onAll(q); } });
    foot.appendChild(btn);
    ul.appendChild(foot);
    box.appendChild(ul);
  }

  var MODULE_LABELS = { inkorg: 'Inkorg', paminnelse: 'Påminnelse', kalender: 'Kalender', order: 'Administrativt flöde', fullmakt: 'E-signering' };
  // Kundnamnet för påminnelser = flow_reminders_app_name() i PHP («Sälj & Marknad» för tenant ≥ 2).
  var MODULE_LABELS_CORE = { paminnelse: 'Sälj', order: 'Order' };
  function moduleLabel(k) { return (copyCore() && MODULE_LABELS_CORE[k]) || MODULE_LABELS[k]; }

  /* Steg 3: kontakter i valt bolag först (med modulchip), sedan övriga träffar. Ett eget anrop, bara när steg 1–2 gav 0.
     Serverns svar (intent=search) läses som text. Returnerar en Promise, eller null om anropet inte kan göras. */
  function step3(box, q, utom, signal) {
    if (!box || typeof w.fetch !== 'function') {
      return null;
    }
    var url = 'index.php?p=sok&intent=search&q=' + encodeURIComponent(q) + (utom ? '&utom=' + encodeURIComponent(utom) : '');
    return w.fetch(url, { credentials: 'same-origin', signal: signal, headers: { Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        box.innerHTML = '';
        var head = d.createElement('p');
        head.className = 'crm-search-fallback';
        head.textContent = 'Ingen träff här. Kanske finns kontakten i någon annan modul:';
        box.appendChild(head);
        (data.kontakter || []).forEach(function (c) {
          var row = d.createElement('div');
          row.className = 'flow-step3-contact';
          var a = d.createElement('a');
          a.href = c.href;
          a.textContent = c.titel;
          row.appendChild(a);
          var mods = c.moduler || {};
          Object.keys(mods).forEach(function (k) {
            if (!mods[k] || !moduleLabel(k)) { return; }
            var chip = d.createElement('a');
            chip.className = 'chip flow-step3-chip';
            chip.href = c.href;
            chip.textContent = moduleLabel(k) + ' ' + mods[k];
            row.appendChild(chip);
          });
          box.appendChild(row);
        });
        (data.ovriga || []).forEach(function (o) {
          var row = d.createElement('div');
          row.className = 'flow-step3-other';
          var a = d.createElement('a');
          a.href = o.href;
          a.textContent = o.titel;
          row.appendChild(a);
          var tag = d.createElement('span');
          tag.className = 'flow-step3-tag';
          tag.textContent = (moduleLabel(o.modul) || o.modul) + (o.marke ? ' · ' + o.marke : '');
          row.appendChild(tag);
          box.appendChild(row);
        });
        if (!(data.kontakter || []).length && !(data.ovriga || []).length) {
          var none = d.createElement('p');
          none.textContent = 'Inga träffar i andra moduler heller.';
          box.appendChild(none);
        }
        return data;
      });
  }

  function readSticky(key) {
    try {
      return key ? w.localStorage.getItem('flowSearchScope:' + key) || '' : '';
    } catch (e) {
      return '';
    }
  }

  function writeSticky(key, value) {
    try {
      if (key) {
        w.localStorage.setItem('flowSearchScope:' + key, value);
      }
    } catch (e) {}
  }

  function attach(input, opts) {
    opts = opts || {};
    var debounce = typeof opts.debounce === 'number' ? opts.debounce : 200;
    var scope = opts.scope || readSticky(opts.key) || (opts.scopes ? opts.scopes[0] : 'auto');
    var timer = 0;
    var gen = 0;
    var ctrl = null;
    var composing = false;
    var quickItems = null;
    var quickLoading = false;
    var ctx = { scope: scope };
    var localRaf = 0;
    function local(needle, raw) {
      if (!opts.onLocal) { return; }
      /* En rAF-genomgång per debounce: ny anropning ersätter den som väntar. */
      if (localRaf) { w.cancelAnimationFrame(localRaf); }
      localRaf = w.requestAnimationFrame(function () { localRaf = 0; opts.onLocal(needle, raw); });
    }

    function minFor(q) {
      if (/@/.test(q) || (/\d/.test(q) && /^[\d\s+().\-]+$/.test(q))) {
        return 1;
      }
      return typeof opts.minLen === 'number' ? opts.minLen : 2;
    }

    function ensureQuick() {
      if (!opts.quick || quickItems || quickLoading) {
        return;
      }
      var res = opts.quick.load();
      var prep = function (arr) {
        quickItems = (arr || []).map(function (item) {
          return { item: item, t: fold(opts.quick.text(item)) };
        });
      };
      if (res && typeof res.then === 'function') {
        quickLoading = true;
        res.then(function (arr) { prep(arr); quickLoading = false; }, function () { quickLoading = false; });
      } else {
        prep(res);
      }
    }

    function quickRun(raw, needle) {
      if (!opts.quick || !quickItems) {
        return;
      }
      var show = quickOk(raw);
      var terms = fold(needle).split(' ').filter(Boolean);
      var max = opts.quick.max || 8;
      var hits = [];
      for (var i = 0; show && i < quickItems.length && hits.length < max; i++) {
        if (matches(quickItems[i].t, terms)) {
          hits.push(quickItems[i].item);
        }
      }
      if (opts.quick.container) {
        quickList(opts.quick.container, show ? hits : [], raw, opts.quick.onAll);
      } else if (hits.length && opts.quick.render) {
        opts.quick.render(hits);
      }
    }

    function fetchServer(q) {
      if (!opts.endpoint || typeof w.fetch !== 'function') {
        return;
      }
      gen += 1;
      var my = gen;
      if (ctrl) { try { ctrl.abort(); } catch (e) {} }
      ctrl = w.AbortController ? new w.AbortController() : null;
      var sep = opts.endpoint.indexOf('?') === -1 ? '?' : '&';
      var url = opts.endpoint + sep + 'q=' + encodeURIComponent(q) + '&scope=' + encodeURIComponent(scope);
      w.fetch(url, { credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined, headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (my === gen && opts.render) { opts.render(data, ctx); }
        })
        .catch(function () {});
    }

    /* Efter debounce: lokal filtrering (onLocal(vikt, råtext), tom ⇒ visa allt), URL via onUrl(q),
       och serveranrop om endpoint finns. Under minLen filtreras inget, men tom sträng visar allt. */
    function run() {
      timer = 0;
      if (composing) { return; }
      var raw = String(input.value || '');
      var q = raw.trim();
      if (!q) {
        if (ctrl) { try { ctrl.abort(); } catch (e) {} }
        gen += 1;
        local('', '');
        if (opts.onClear) { opts.onClear(ctx); }
        if (opts.onUrl) { opts.onUrl(''); }
        return;
      }
      if (q.length < minFor(q)) {
        local('', '');
        return;
      }
      var needle = fold(q);
      local(needle, q);
      ensureQuick();
      quickRun(q, needle);
      if (opts.onUrl) { opts.onUrl(q); }
      if (opts.onQuery) { opts.onQuery(q, ctx); }
      fetchServer(q);
    }

    function schedule() {
      if (timer) { w.clearTimeout(timer); }
      timer = w.setTimeout(run, debounce);
    }

    function onInput() { if (!composing) { schedule(); } }
    function onStart() { composing = true; }
    function onEnd() { composing = false; schedule(); }
    function onKey(e) {
      if (e.key === 'Escape' && input.value) {
        input.value = '';
        schedule();
      }
    }
    function onFocus() { ensureQuick(); }

    input.addEventListener('input', onInput);
    input.addEventListener('compositionstart', onStart);
    input.addEventListener('compositionend', onEnd);
    input.addEventListener('keydown', onKey);
    input.addEventListener('focus', onFocus);

    if (opts.chips) {
      scopeChips(opts.chips, opts.scopes || ['auto'], scope, function (s) {
        scope = s;
        writeSticky(opts.key, s);
        ctx.scope = s;
        schedule();
      });
    }

    return {
      destroy: function () {
        if (timer) { w.clearTimeout(timer); }
        if (ctrl) { try { ctrl.abort(); } catch (e) {} }
        input.removeEventListener('input', onInput);
        input.removeEventListener('compositionstart', onStart);
        input.removeEventListener('compositionend', onEnd);
        input.removeEventListener('keydown', onKey);
        input.removeEventListener('focus', onFocus);
      },
      setScope: function (s) {
        scope = s;
        ctx.scope = s;
        writeSticky(opts.key, s);
        schedule();
      },
      query: function () {
        return String(input.value || '').trim();
      }
    };
  }

  /* Snabblistan (data-flow-quick="<modul>"): läser JSON-taggen en gång och filtrerar lokalt. Inga serveranrop.
     Inputen får data-flow-quick-for="<modul>". Enter och «Sök överallt» går via formuläret (eller data-flow-quick-url). */
  function bindQuick(input) {
    var modul = input.getAttribute('data-flow-quick-for');
    var src = d.querySelector('script[data-flow-quick="' + modul + '"]');
    if (!src) { return; }
    var items = null;
    var box = d.createElement('div');
    box.className = 'flow-quick-box';
    var anchor = input.closest('.apple-search') || input.parentNode;
    if (anchor && anchor.parentNode) { anchor.parentNode.insertBefore(box, anchor.nextSibling); }
    function loadItems() {
      if (items) { return items; }
      try {
        var data = JSON.parse(src.textContent || '{}');
        items = (data.live ? data.rader || [] : []).map(function (r) {
          return { item: r, t: fold([r.t, r.r2, r.d].join(' ')) };
        });
      } catch (e) { items = []; }
      return items;
    }
    function goAll(q) {
      var form = input.form;
      var url = input.getAttribute('data-flow-quick-url');
      if (url) { w.location.assign(url + (url.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(q)); return; }
      if (form && form.requestSubmit) { form.requestSubmit(); } else if (form) { form.submit(); }
    }
    function run() {
      var raw = String(input.value || '');
      var show = raw.trim() !== '' && quickOk(raw.trim());
      var terms = fold(raw).split(' ').filter(Boolean);
      var hits = [];
      var list = show ? loadItems() : [];
      for (var i = 0; show && i < list.length && hits.length < 8; i++) {
        if (matches(list[i].t, terms)) { hits.push(list[i].item); }
      }
      if (!show) { box.innerHTML = ''; return; }
      quickList(box, hits, raw.trim(), goAll);
    }
    input.addEventListener('input', function () { if (!input.__flowComp) { run(); } });
    input.addEventListener('compositionstart', function () { input.__flowComp = true; });
    input.addEventListener('compositionend', function () { input.__flowComp = false; run(); });
    input.addEventListener('keydown', function (e) { if (e.key === 'Escape') { box.innerHTML = ''; } });
    d.addEventListener('click', function (e) { if (!box.contains(e.target) && e.target !== input) { box.innerHTML = ''; } });
  }

  function bindQuicks() {
    if (!d || typeof d.querySelectorAll !== 'function') { return; }
    [].forEach.call(d.querySelectorAll('[data-flow-quick-for]'), bindQuick);
  }

  /* Omfångslänkarna (nav[data-flow-scope-key]) är vanliga länkar, så de fungerar utan JS. Valet sparas per modul,
     och en sökning utan scope i adressen följer det sparade valet. */
  function bindScopeLinks() {
    if (!d || typeof d.querySelectorAll !== 'function') { return; }
    [].forEach.call(d.querySelectorAll('nav[data-flow-scope-key]'), function (nav) {
      var key = nav.getAttribute('data-flow-scope-key');
      var links = nav.querySelectorAll('a[data-scope]');
      var current = '';
      [].forEach.call(links, function (a) {
        if (a.getAttribute('aria-current') === 'true') { current = a.getAttribute('data-scope'); }
        a.addEventListener('click', function () { writeSticky(key, a.getAttribute('data-scope')); });
      });
      var saved = readSticky(key);
      var hasScope = /[?&]scope=/.test(w.location.search);
      if (!hasScope && saved && saved !== current) {
        [].forEach.call(links, function (a) {
          if (a.getAttribute('data-scope') === saved) { w.location.replace(a.href); }
        });
      }
    });
  }

  /* Steg 3 bunden till data-flow-step3="<modul>" och data-q (servern ritar elementet bara när steg 1–2 gav 0). */
  function bindStep3() {
    if (!d || typeof d.querySelectorAll !== 'function') { return; }
    [].forEach.call(d.querySelectorAll('[data-flow-step3]'), function (box) {
      step3(box, box.getAttribute('data-q') || '', box.getAttribute('data-flow-step3'));
    });
  }
  function bindAll() { bindStep3(); bindQuicks(); bindScopeLinks(); }
  if (d && d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', bindAll); } else { bindAll(); }

  w.FlowSearch = {
    fold: fold,
    filterList: filterList,
    attach: attach,
    scopeChips: scopeChips,
    quickList: quickList,
    step3: step3,
    bindQuick: bindQuick,
    readScope: readSticky,
    writeScope: writeSticky
  };
})(window, document);
