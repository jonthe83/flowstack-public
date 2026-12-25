/* Manuell Skicka offert i kundkortet. En fetch med format=json och tidsgräns i stället för en sid-post som kan hänga.
   Svaret (lyckat eller fel) visas under offertknapparna. Knappen blir klickbar igen vid fel och vid tidsgräns.
   Dubblettvarning: har en offert redan gått (data-dup) frågar en ruta i sidan, inte window.confirm. */
(function (root) {
  var LABELS = { sol: 'Solceller', batteri: 'Batteri', elbilsladdare: 'Elbilsladdare', laddbox: 'Elbilsladdare' };
  var TIMEOUT_MS = 30000;
  var TIMEOUT_TEXT = 'Utskicket tog för lång tid. Inget nytt försök görs automatiskt. Kontrollera Skickat innan du försöker igen.';

  /* Texten i bekräftelsen: dubblettvarningen när en offert redan gått, annars den vanliga frågan. */
  function flowQuoteConfirmText(form) {
    var dup = form.getAttribute('data-dup') || '';
    var key = (form.querySelector('input[name=product]') || {}).value || '';
    var map = {};
    try { map = JSON.parse(form.getAttribute('data-senders') || '{}'); } catch (e) { map = {}; }
    var to = form.getAttribute('data-to') || '';
    var from = map[key] || '';
    var text = 'Skicka offert ' + (LABELS[key] || key) + (to ? ' till ' + to : '') + (from ? ' från ' + from : '') + '?';
    var warn = form.getAttribute('data-warn') || '';
    if (warn) { text = 'Offerten bör inte skickas: ' + warn + '. ' + text; }
    if (dup) { return dup + ' ' + text; }
    if (form.getAttribute('data-sent') === '1') {
      var prev = form.getAttribute('data-prev') || '';
      text = 'En offert är redan skickad' + (prev ? ' (tidigare produkt: ' + prev + ')' : '') + '. ' + text;
    }
    if (form.getAttribute('data-risk') === '1') {
      text = 'Ett tidigare utskick kan ha gått (osäker markering). Kontrollera Skickat först. ' + text;
    }
    return text;
  }

  function statusEl(form) {
    var n = form.parentNode;
    while (n && n.querySelector) {
      var s = n.querySelector('[data-quote-status]');
      if (s) { return s; }
      n = n.parentNode;
    }
    return null;
  }

  function showStatus(form, text, state) {
    var el = statusEl(form);
    if (!el) { return; }
    el.textContent = text;
    el.setAttribute('data-state', state);
    if (el.removeAttribute) { el.removeAttribute('hidden'); }
  }

  function setBusy(form, busy) {
    var b = form.querySelector('button');
    if (busy) {
      form.setAttribute('data-busy', '1');
      if (b) { b.setAttribute('aria-busy', 'true'); b.disabled = true; b.textContent = 'Skickar…'; }
    } else {
      form.removeAttribute('data-busy');
      if (b) {
        b.removeAttribute('aria-busy');
        b.disabled = false;
        var label = form.getAttribute('data-label') || '';
        b.textContent = label !== '' ? label : (form.getAttribute('data-sent') === '1' ? 'Skicka offert igen' : 'Skicka offert');
      }
    }
  }

  /* Ruta i sidan med Skicka/Avbryt. Byggs med textContent, aldrig innerHTML. */
  function defaultAsk(form, text, sendLabel, onSend, onCancel) {
    var doc = form.ownerDocument || root.document;
    var box = doc.createElement('div');
    box.className = 'ix-quote-confirm';
    box.setAttribute('role', 'alertdialog');
    var p = doc.createElement('p');
    p.textContent = text;
    var yes = doc.createElement('button');
    yes.type = 'button';
    yes.className = 'ix-btn is-primary';
    yes.textContent = sendLabel;
    var no = doc.createElement('button');
    no.type = 'button';
    no.className = 'ix-btn';
    no.textContent = 'Avbryt';
    function close() { if (box.parentNode) { box.parentNode.removeChild(box); } }
    yes.addEventListener('click', function () { close(); onSend(); });
    no.addEventListener('click', function () { close(); onCancel(); });
    box.appendChild(p);
    box.appendChild(yes);
    box.appendChild(no);
    form.appendChild(box);
    if (yes.focus) { yes.focus(); }
  }

  function defaultReload(text) {
    if (!root.ixLoadThread || !root.ixPaintThread || !root.location) { return; }
    var here = new URL(root.location.href);
    root.ixLoadThread(here, true).then(function (j) {
      root.ixPaintThread(j, here, true);
      var s = root.document.querySelector('[data-quote-status]');
      if (s) { s.textContent = text; s.setAttribute('data-state', 'ok'); s.removeAttribute('hidden'); }
    }).catch(function () {});
  }

  /* env (valfritt, för test): fetch, setTimeout, clearTimeout, AbortController, ask, reload, FormData. */
  function flowQuoteSubmit(form, ev, opts, env) {
    opts = opts || {};
    env = env || {};
    if (ev && ev.preventDefault) { ev.preventDefault(); }
    if (form.getAttribute('data-busy') === '1') { return false; }
    var select = opts.syncSelect && root.document ? root.document.querySelector('[data-case-product] select') : null;
    var p = form.querySelector('input[name=product]');
    if (p && select) { p.value = select.value; }
    if (!p || !p.value) { showStatus(form, 'Välj en produkt innan offerten skickas.', 'err'); return false; }
    if (form.getAttribute('data-no-mail') === '1') { showStatus(form, 'Saknar mejl.', 'err'); return false; }
    var ask = env.ask || defaultAsk;
    var dup = !!form.getAttribute('data-dup');
    var text = flowQuoteConfirmText(form);
    var warnText = form.getAttribute('data-warn') || '';
    var warn = !!warnText;
    /* De orsaker användaren ser och bekräftar: data-warn-reasons (exakta, '||'-separerade), annars hela data-warn. */
    var shown = warn ? splitReasons(form.getAttribute('data-warn-reasons') || warnText) : [];
    ask(form, text, dup ? 'Skicka igen' : (warn ? 'Skicka ändå' : 'Skicka'), function () {
      flowQuoteSend(form, env, shown);
    }, function () { resetOverride(form); });
    return false;
  }

  function splitReasons(s) {
    return String(s || '').split('||').map(function (r) { return r.trim(); }).filter(function (r) { return r !== ''; });
  }

  function hiddenInput(form, name) {
    var el = form.querySelector('input[name=' + name + ']');
    if (!el) {
      var doc = form.ownerDocument || root.document;
      el = doc.createElement('input');
      el.type = 'hidden';
      el.name = name;
      form.appendChild(el);
    }
    return el;
  }

  /* Bekräftade orsaker följer med bara denna post: confirm_override=1 och confirm_reason med exakt de orsaker användaren sett. */
  function applyOverride(form, confirmed) {
    if (!confirmed || confirmed.length === 0) { return; }
    hiddenInput(form, 'confirm_override').value = '1';
    hiddenInput(form, 'confirm_reason').value = confirmed.join('||');
  }

  /* Nollställs så fort fetchen är klar (lyckat, fel, tidsgräns) och vid Avbryt: ingen bekräftelse läcker till nästa klick. */
  function resetOverride(form) {
    var co = form.querySelector('input[name=confirm_override]');
    var cr = form.querySelector('input[name=confirm_reason]');
    if (co) { co.value = '0'; }
    if (cr) { cr.value = ''; }
  }

  function flowQuoteSend(form, env, confirmed) {
    env = env || {};
    confirmed = confirmed || [];
    var doFetch = env.fetch || root.fetch;
    var setT = env.setTimeout || root.setTimeout;
    var clearT = env.clearTimeout || root.clearTimeout;
    var Ctl = env.AbortController || root.AbortController;
    var Form = env.FormData || root.FormData;
    var reload = env.reload || defaultReload;
    var cr = form.querySelector('input[name=confirm_risk]');
    if (cr && (form.getAttribute('data-risk') === '1' || form.getAttribute('data-dup'))) { cr.value = '1'; }
    var ctl = Ctl ? new Ctl() : null;
    var timedOut = false;
    var timer = setT(function () { timedOut = true; if (ctl) { ctl.abort(); } }, env.timeoutMs || TIMEOUT_MS);
    var action = form.getAttribute('action') || '';
    var url = action + (action.indexOf('?') < 0 ? '?' : '&') + 'format=json';
    setBusy(form, true);
    showStatus(form, 'Skickar…', 'busy');
    var finish = function () { clearT(timer); resetOverride(form); };
    applyOverride(form, confirmed);
    return doFetch(url, { method: 'POST', body: new Form(form), headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: ctl ? ctl.signal : undefined })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j || {} }; }, function () { return { ok: false, j: {} }; }); })
      .then(function (x) {
        finish();
        if (x.ok && x.j.needs_confirm) {
          /* Servern vill ha en bekräftelse (affärsvarning): inget är skickat. Fråga, och skicka om med confirm_override=1 vid Skicka ändå. */
          setBusy(form, false);
          var st = statusEl(form);
          if (st) { st.textContent = ''; st.removeAttribute('data-state'); if (st.setAttribute) { st.setAttribute('hidden', ''); } }
          var ask = env.ask || defaultAsk;
          var q = x.j.message || ('Offerten bör inte skickas: ' + (x.j.reason || '') + '. Vill du skicka den ändå?');
          var reason = x.j.reason || '';
          if (reason !== '' && confirmed.indexOf(reason) >= 0) {
            /* Samma orsak är redan bekräftad men servern frågar igen: skicka inte om i en slinga. */
            showStatus(form, 'Offerten skickades inte: ' + reason + '.', 'err');
            return;
          }
          /* Lägg till den nya orsaken till de redan bekräftade. En ytterligare obekräftad spärr ger en ny fråga. */
          ask(form, q, 'Skicka ändå', function () { flowQuoteSend(form, env, reason !== '' ? confirmed.concat([reason]) : confirmed); }, function () { resetOverride(form); });
          return;
        }
        if (x.ok && x.j.ok !== false) {
          var msg = x.j.flash || 'Offerten skickades.';
          if (x.j.sent) {
            form.setAttribute('data-sent', '1');
            form.removeAttribute('data-risk');
            form.removeAttribute('data-dup');
          }
          setBusy(form, false);
          showStatus(form, msg, x.j.sent ? 'ok' : 'err');
          if (x.j.sent) { reload(msg); }
          return;
        }
        setBusy(form, false);
        showStatus(form, x.j.error || x.j.message || 'Offerten skickades inte.', 'err');
      })
      .catch(function () {
        finish();
        setBusy(form, false);
        showStatus(form, timedOut ? TIMEOUT_TEXT : 'Kunde inte skicka offerten. Kontrollera anslutningen och Skickat innan du försöker igen.', 'err');
      });
  }

  var api = { flowQuoteSubmit: flowQuoteSubmit, flowQuoteSend: flowQuoteSend, flowQuoteConfirmText: flowQuoteConfirmText };
  Object.keys(api).forEach(function (name) { root[name] = api[name]; });
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
})(typeof window !== 'undefined' ? window : globalThis);
