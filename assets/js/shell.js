/* Väntan utan skelettblock. Innehållet står kvar nedtonat och en tunn
   linje visas först efter WAIT_MS. Ligger här så Inkorgen kan använda den. */
(function () {
  if (window.flowWait) {
    return;
  }
  var WAIT_MS = 300;
  var WAIT_MAX_MS = 15000;
  var tokens = typeof WeakMap === 'function' ? new WeakMap() : null;
  var bar = null;
  var barTok = null;
  var watch = 0;

  function hideBar(tok) {
    if (barTok && tok && barTok !== tok) {
      return;
    }
    barTok = null;
    if (watch) {
      clearInterval(watch);
      watch = 0;
    }
    if (bar) {
      bar.hidden = true;
    }
  }

  function placeBar(tok) {
    var el = tok.el;
    if (tok.ended || !el.isConnected) {
      return;
    }
    if (!bar) {
      bar = document.createElement('div');
      bar.id = 'flow-wait';
      bar.setAttribute('aria-hidden', 'true');
      document.body.appendChild(bar);
    }
    var r = el.getBoundingClientRect();
    /* shortcut: följer inte skroll, flytta vid behov */
    bar.style.top = Math.max(0, r.top) + 'px';
    bar.style.left = Math.max(0, r.left) + 'px';
    bar.style.width = r.width + 'px';
    bar.hidden = false;
    barTok = tok;
    if (watch) {
      clearInterval(watch);
    }
    /* Ett missat done (till exempel när elementet byttes ut) läker av sig självt. */
    watch = setInterval(function () {
      if (tok.ended || !el.isConnected || !el.hasAttribute('data-flow-wait')) {
        hideBar(tok);
      }
    }, 250);
  }

  function done(tok) {
    if (!tok || tok.ended) {
      return;
    }
    tok.ended = true;
    clearTimeout(tok.t1);
    clearTimeout(tok.t2);
    if (tokens && tokens.get(tok.el) === tok) {
      tokens.delete(tok.el);
      tok.el.removeAttribute('data-flow-wait');
      if (tok.dim) {
        tok.el.removeAttribute('inert');
      }
    }
    hideBar(tok);
  }

  function start(el, opts) {
    if (!el) {
      return null;
    }
    var dim = !opts || opts.dim !== false;
    var prev = tokens ? tokens.get(el) : null;
    if (prev) {
      done(prev);
    }
    var tok = { el: el, dim: dim, ended: false, t1: 0, t2: 0 };
    if (tokens) {
      tokens.set(el, tok);
    }
    el.setAttribute('data-flow-wait', dim ? 'dim' : 'bar');
    /* Samma villkor som isSearchField() i skalets IIFE längre ner – håll dem lika. */
    var typingHere = (function () {
      var a = document.activeElement;
      if (!a || a.tagName !== 'INPUT' || !el || !el.contains(a)) {
        return false;
      }
      var type = String(a.getAttribute('type') || 'text').toLowerCase();
      return type === 'search' || (type === 'text' && (a.getAttribute('name') === 'q' || a.hasAttribute('data-flow-quick-for')));
    })();
    if (dim && !typingHere) {
      /* KOM-140: inert på main tar fokus från sökrutan användaren skriver i. Hoppa över inert då. */
      el.setAttribute('inert', '');
    }
    tok.t1 = setTimeout(function () {
      placeBar(tok);
    }, WAIT_MS);
    tok.t2 = setTimeout(function () {
      done(tok);
    }, WAIT_MAX_MS);
    return tok;
  }

  function node(cls, text) {
    var d = document.createElement('div');
    d.className = cls;
    d.textContent = text;
    return d;
  }

  /* Radens uppgifter ritas direkt. Bara textContent, aldrig HTML-sträng. */
  function fill(el, d) {
    if (!el) {
      return null;
    }
    d = d || {};
    var box = document.createElement('div');
    box.className = 'flow-pending';
    box.setAttribute('data-flow-pending', '1');
    if (d.kicker) {
      box.appendChild(node('flow-pending-kicker', d.kicker));
    }
    if (d.title) {
      box.appendChild(node('flow-pending-title', d.title));
    }
    if (d.sub) {
      box.appendChild(node('flow-pending-sub', d.sub));
    }
    el.replaceChildren(box);
    return start(el, { dim: false });
  }

  window.flowWait = { start: start, done: done, fill: fill, WAIT_MS: WAIT_MS };
})();
/* Skalnavigering: menyn ligger kvar, innehållet byts.
   Sparad HTML yngre än DRAW_MS (5 min) ritas direkt från minnet eller
   sessionStorage. Svaret hämtas alltid bakom och byts tyst när det kommer.
   Det är inte en skrivning. En POST eller annan skrivande fetch tömmer cachen.
   Inkorgen har egen pushState. Tillbaka där laddar inte om dokumentet.
   Formulär, POST, Fortnox och utskick lämnas till vanlig sidladdning. */
(function () {
  if (!window.history || typeof history.pushState !== 'function') {
    return;
  }
  var main0 = document.querySelector('main.main');
  if (!main0 || !document.querySelector('meta[name="csrf"]')) {
    return;
  }
  window.flowShell = true;

  var HOVER_MS = 65;
  /* Rita sparad HTML i fem minuter. Hämtningen bakom görs ändå. */
  var DRAW_MS = 5 * 60 * 1000;
  /* Vila-förhämtning behöver inte göras om varje gång man byter flik. */
  var IDLE_MS = 60000;
  /* Kort stillhet efter senaste klicket. Scroll avbryter inte. En i taget. */
  var QUIET_MS = 1500;
  /* Högst en förhämtning åt gången och högst fyra per fliksession (max_user_connections). */
  var PREFETCH_MAX = 4;
  /* Högst två hämtningar samtidigt. Förhämtning väntar tills inget annat pågår. */
  var FETCH_MAX = 2;
  var PREFETCH_KEY = 'flow.prefetch.n';
  /* Inkorg och Påminnelser skriver sessionen på GET och ingår inte.
     Kalender och Ordrar först: de är tyngst på ett kallt klick. */
  var IDLE_PAGES = ['bookings', 'ordrar', 'offert', 'utskick'];
  var STORE = 'flow.view.';
  var idleGen = 0;

  var idleHandle = 0;
  var idleTimer = 0;
  var lastActive = Date.now();
  var gen = 0;
  var mem = new Map();
  var etags = new Map();
  var warm = null;
  var paintArmed = false;
  var doneFor = -1;
  var viewEpoch = 0;
  var inflight = new Map();
  var listCtrls = [];
  var heldListHtml = '';
  var heldListKey = '';
  var listQuery = '';
  var listQueryGen = 0;
  var listQueryTouched = false;
  var lastHtml = '';
  window.flowNav = {
    current: function () { return gen; },
    hasOrder: function () { return !!urlOrderId(location.href); }
  };
  window.flowBackground = {
    ctrl: null,
    take: function () {
      if (this.ctrl) {
        return null;
      }
      this.ctrl = new AbortController();
      return this.ctrl;
    },
    release: function (ctrl) {
      if (ctrl && this.ctrl === ctrl) {
        this.ctrl = null;
      }
    },
    abort: function () {
      var ctrl = this.ctrl;
      this.ctrl = null;
      if (ctrl) {
        try { ctrl.abort(); } catch (e) {}
      }
    },
    busy: function () {
      return !!this.ctrl;
    }
  };
  var hoverTimer = 0;
  var hoverEl = null;
  var prevNav = '';

  if (/[?&]_t=1(?:&|$)/.test(location.search)) {
    window.__flowT = 1;
  }

  function pageOf(url) {
    try {
      return new URL(url, location.href).searchParams.get('p') || 'reminders';
    } catch (e) {
      return '';
    }
  }

  /* Kundens sidor med egen menypost skrivs av servern (flow-nav-pages, krok pages nav). */
  function kundNav(p) {
    var el = document.getElementById('flow-nav-pages');
    var map;
    try {
      map = JSON.parse((el && el.textContent) || '{}') || {};
    } catch (e) {
      map = {};
    }
    return Object.prototype.hasOwnProperty.call(map, p) ? map[p] : null;
  }

  function navKey(p) {
    if (p === 'reminder' || p === 'purchase') {
      return 'reminders';
    }
    if (p === 'kalkyl') {
      return 'offert';
    }
    var own = kundNav(p);
    if (own !== null) {
      return own;
    }
    if (['logg', 'bugg', 'fel', 'zapier', 'notes', 'kontakter', 'notiser', 'utskick', 'fullmakter', 'sack', 'jordtag', 'solkampanj', 'installningar', 'inloggdiag', 'kunder'].indexOf(p) !== -1) {
      return 'links';
    }
    return p;
  }

  function isInbox(p) {
    return p === 'inkorg' || p.indexOf('inkorg-') === 0;
  }

  /* ws är time() på personlänkar och byts varje svar. Nyckeln utan ws
     så samma vy ritas från minnet när bara stämpeln hunnit ändras. */
  function keyOf(url) {
    var u = new URL(url, location.href);
    u.searchParams.delete('_t');
    u.searchParams.delete('ws');
    u.hash = '';
    return u.pathname + u.search;
  }

  /* Listlänken #steg-bekrafta ska ligga kvar i adressfältet. Cachen är utan hash. */
  function shellUrl(url) {
    var u = new URL(url, location.href);
    u.searchParams.delete('_t');
    var hash = /^#steg-[a-z]+$/.test(u.hash) ? u.hash : '';
    return u.pathname + u.search + hash;
  }

  function urlOrderId(url) {
    try {
      var id = new URL(url, location.href).searchParams.get('id') || '';
      return /^[1-9]\d*$/.test(id) ? id : '';
    } catch (e) {
      return '';
    }
  }

  function htmlIsOrder(html) {
    return typeof html === 'string' && (html.indexOf('data-v3-root') !== -1 || html.indexOf('ordrar is-open') !== -1);
  }

  function htmlIsList(html) {
    return typeof html === 'string' && html.indexOf('ordrar-board') !== -1 && !htmlIsOrder(html);
  }

  function isListUrl(url) {
    return pageOf(url) === 'ordrar' && !urlOrderId(url);
  }

  function isRemindersPage(url) {
    var p = pageOf(url);
    return p === 'reminders' || p === 'reminder';
  }

  /* Sidans egna ark, samma urval som flow_page_style_hrefs. tokens/app/flash ligger redan i dokumentet. */
  function pageStyleHrefs(url) {
    var p = pageOf(url);
    var extra = [];
    if (p === 'purchase' || p === 'reminders' || p === 'reminder') {
      extra.push('/assets/css/kop.css');
    }
    if (p === 'reminders' || p === 'reminder' || p === 'kontakter') {
      extra.push('/assets/css/paminnelser.css');
      extra.push('/assets/css/paminnelser-del2.css');
      extra.push('/assets/css/paminnelser-del3.css');
      extra.push('/assets/css/paminnelser-del4.css');
    }
    if (p === 'bookings') {
      extra.push('/assets/css/bokning-sheet.css');
      extra.push('/assets/css/kalender.css');
      extra.push('/assets/css/kalender-smart.css'); // reglerna träffar bara kundens (tenant ≥ 2) klasser och attribut
    }
    if (p === 'ordrar') {
      extra.push('/assets/css/ordrar.css');
      extra.push('/assets/css/ordrar-v3.css');
    }
    if (p === 'notiser' || p === 'utskick') {
      extra.push('/assets/css/notiser.css');
    }
    if (p === 'utskick') {
      extra.push('/assets/css/utskick-segment.css'); // bara kundens (tenant ≥ 2) klasser
    }
    if (p === 'notes') {
      extra.push('/assets/css/notes.css');
      extra.push('/assets/css/notes-team.css'); // reglerna träffar bara kundens (tenant ≥ 2) sida
    }
    if (p === 'links') {
      extra.push('/assets/css/ovrigt.css');
    }
    if (p === 'inkorg' || p.indexOf('inkorg-') === 0) {
      extra.push('/assets/css/inkorg.css');
      extra.push('/assets/css/inkorg-del2.css');
      extra.push('/assets/css/inkorg-del3.css');
      extra.push('/assets/css/inkorg-del4.css');
    }
    return extra;
  }

  function listSnapKey(url) {
    try {
      var u = new URL(url, location.href);
      return u.pathname
        + '?p=' + (u.searchParams.get('p') || '')
        + '&co=' + (u.searchParams.get('co') || '')
        + '&who=' + (u.searchParams.get('who') || '')
        + '&job=' + (u.searchParams.get('job') || '');
    } catch (e) {
      return '';
    }
  }

  function htmlIsSkeleton(html) {
    if (typeof html === 'string' && (html.indexOf('data-flow-pending') !== -1 || html.indexOf('data-flow-wait') !== -1)) {
      return true;
    }
    if (typeof html !== 'string' || html.indexOf('flow-skel') === -1) {
      return false;
    }
    /* En gråad lista har fortfarande ordrar-board men inga rader. */
    if (htmlIsOrder(html) || html.indexOf('ordrar-row') !== -1) {
      return false;
    }
    return true;
  }

  /* Minnet och sessionStorage får bara ritas om HTML:en hör till adressen.
     En order får inte bli en lista, och en lista inte en order. */
  function cacheUsable(hit, url) {
    if (!hit || !hit.data || hit.data.ok !== true || typeof hit.data.html !== 'string') {
      return false;
    }
    var html = hit.data.html;
    if (!html || htmlIsSkeleton(html)) {
      return false;
    }
    if (urlOrderId(url)) {
      return htmlIsOrder(html);
    }
    if (isListUrl(url)) {
      return htmlIsList(html);
    }
    return !htmlIsOrder(html);
  }

  function viewHtml(url) {
    var hit = mem.get(keyOf(url));
    if (cacheUsable(hit, url) && (Date.now() - hit.at) < DRAW_MS) {
      return hit.data.html;
    }
    if (isListUrl(url)) {
      return storedList(url) || '';
    }
    if (urlOrderId(url)) {
      var orderHtml = storedFor(url);
      return htmlIsOrder(orderHtml) ? orderHtml : '';
    }
    var stored = storedFor(url);
    if (!stored || htmlIsSkeleton(stored) || htmlIsOrder(stored)) {
      return '';
    }
    return stored;
  }

  /* Listan sparas både på exakt adress och utan sök/tidsstämpel,
     så Tillbaka kan rita den även när q eller ws hunnit ändras. */
  function rememberListHtml(url, html) {
    if (!isListUrl(url) || !htmlIsList(html) || htmlIsSkeleton(html)) {
      return;
    }
    heldListHtml = html;
    heldListKey = listSnapKey(url);
    writeStore(keyOf(url), html);
    if (heldListKey) {
      writeStore('list:' + heldListKey, html);
    }
  }

  function rememberVisibleList() {
    if (!isListUrl(location.href)) {
      return;
    }
    var main = document.querySelector('main.main');
    if (!main || main.hasAttribute('data-flow-wait') || main.querySelector('[data-flow-pending]')) {
      return;
    }
    rememberListHtml(location.href, main.innerHTML);
  }

  /* En öppen order, eller en förifylld platshållare för en. */
  function mainHasOrder(main) {
    return !!(main && main.querySelector('[data-v3-root], [data-flow-pending]'));
  }

  var waitTok = null;

  function endWait() {
    if (waitTok) {
      window.flowWait.done(waitTok);
      waitTok = null;
    }
  }

  function storedList(url) {
    var exact = storedFor(url);
    if (exact && htmlIsList(exact) && !htmlIsSkeleton(exact)) {
      return exact;
    }
    var snapKey = listSnapKey(url);
    var snap = snapKey ? storedHtml('list:' + snapKey) : '';
    if (snap && htmlIsList(snap) && !htmlIsSkeleton(snap)) {
      return snap;
    }
    if (heldListHtml && htmlIsList(heldListHtml) && heldListKey === snapKey) {
      return heldListHtml;
    }
    return '';
  }

  function queryOf(url) {
    try {
      return new URL(url, location.href).searchParams.get('q') || '';
    } catch (e) {
      return '';
    }
  }

  /* Det användaren skrev vinner över en listsvar som startade innan sökningen. */
  function listQueryNow() {
    if (listQueryTouched) {
      return listQuery;
    }
    var input = document.querySelector('main.main [data-js="ordrar-search"]');
    if (input && String(input.value || '') !== '') {
      return String(input.value || '');
    }
    if (isListUrl(location.href)) {
      var fromUrl = queryOf(location.href);
      if (fromUrl) {
        return fromUrl;
      }
    }
    var state = history.state;
    if (state && typeof state.flowQ === 'string' && state.flowQ) {
      return state.flowQ;
    }
    return '';
  }

  function noteListQuery(q) {
    listQuery = String(q || '');
    listQueryTouched = true;
    listQueryGen += 1;
    window.flowListQuery = listQuery;
    window.flowListQueryGen = listQueryGen;
  }

  /* Samma vikning som FlowSearch.fold (assets/js/flow-search.js): å/ä/ö viks i listsökningen. */
  function FS_FOLD(str) {
    if (window.FlowSearch) return window.FlowSearch.fold(str);
    return String(str || '').toLowerCase();
  }

  /* Söktext per rad: vikt en gång per rad (WeakMap, nyckel = radens länk, så en utbytt rad får ny text). */
  var rowTextCache = typeof WeakMap === 'function' ? new WeakMap() : null;
  function rowSearchText(a, li) {
    var hit = rowTextCache && rowTextCache.get(a || li);
    if (hit !== undefined) return hit;
    var t = FS_FOLD(((a && a.getAttribute('data-name')) || '') + ' ' + ((a && a.textContent) || ''));
    if (rowTextCache && window.FlowSearch) rowTextCache.set(a || li, t);
    return t;
  }

  /* Filtrering bara: en genomgång, ingen href-omskrivning (den sker lat när raden används). */
  function applyListQuery(root, q) {
    if (!root) {
      return;
    }
    q = String(q || '');
    var input = root.querySelector('[data-js="ordrar-search"]');
    if (input && input.value !== q) {
      input.value = q;
    }
    var needle = FS_FOLD(q);
    root.querySelectorAll('.ordrar-list > li').forEach(function (li) {
      if (!needle) {
        li.hidden = false;
        return;
      }
      var a = li.querySelector('a.ordrar-row');
      li.hidden = rowSearchText(a, li).indexOf(needle) === -1;
    });
  }

  /* Sätter q i en länk (rad eller chip). Sidan kan ersätta den med egen version (window.flowListLinkFix). */
  function fixListLink(link) {
    var href = link.getAttribute('href');
    if (!href) {
      return;
    }
    var q = listQueryNow();
    try {
      var u = new URL(href, location.href);
      if (q) {
        u.searchParams.set('q', q);
      } else {
        u.searchParams.delete('q');
      }
      link.setAttribute('href', u.pathname + u.search + u.hash);
    } catch (e) {}
  }
  /* Lat omskrivning: raden får rätt q först när man pekar på, tar fokus på eller klickar den. */
  function lazyFixListLink(event) {
    var t = event.target;
    if (t && t.nodeType === 3) t = t.parentNode;
    var link = t && t.closest ? t.closest('a.ordrar-row, .ordrar-staff-filter a.chip') : null;
    if (!link) return;
    var fix = window.flowListLinkFix;
    if (typeof fix === 'function') fix(link);
    else fixListLink(link);
  }
  /* mouseover/mousedown/contextmenu täcker öppna i ny flik (mellanklick, högerklick) som inte går via click. */
  ['pointerdown', 'mousedown', 'mouseover', 'contextmenu', 'focusin', 'click'].forEach(function (type) {
    document.addEventListener(type, lazyFixListLink, true);
  });

  function commitListHistory(q, push) {
    if (!isListUrl(location.href)) {
      return;
    }
    q = String(q || '');
    var u;
    try {
      u = new URL(location.href);
    } catch (e) {
      return;
    }
    if (q) {
      u.searchParams.set('q', q);
    } else if (listQueryTouched) {
      u.searchParams.delete('q');
    }
    var next = u.pathname + u.search + u.hash;
    var prev = history.state && typeof history.state === 'object' ? history.state : {};
    var state = {};
    Object.keys(prev).forEach(function (k) {
      state[k] = prev[k];
    });
    state.flowShell = 1;
    state.flowQ = q;
    var here = location.pathname + location.search + location.hash;
    if (next !== here || prev.flowQ !== q) {
      try {
        /* Forsta andringen av soket laggs pa historiken. Fler tecken
           ersatter samma post sa bakat stegar ett sok, inte varje bokstav. */
        if (push && !prev.flowSearchEdit && next !== here) {
          state.flowSearchEdit = 1;
          history.pushState(state, '', next);
        } else {
          if (prev.flowSearchEdit) {
            state.flowSearchEdit = 1;
          }
          history.replaceState(state, '', next);
        }
      } catch (e) {}
    }
    window.flowListQuery = q;
  }

  /* KOM-140: sökrutan får inte tappa fokus eller markör när skalet byter ut main (live-sök efter debounce).
     Före bytet sparas fältets text och markör om användaren skriver i det; efter bytet (och sidans skript)
     återställs de på det nya fältet med samma kännetecken. */
  var heldSearch = null;
  function isSearchField(el) {
    if (!el || el.tagName !== 'INPUT') {
      return false;
    }
    var type = String(el.getAttribute('type') || 'text').toLowerCase();
    return type === 'search' || (type === 'text' && (el.getAttribute('name') === 'q' || el.hasAttribute('data-flow-quick-for')));
  }
  function searchFieldKey(el) {
    var parts = [];
    ['id', 'name', 'data-js', 'data-flow-quick-for'].forEach(function (n) {
      parts.push(n + '=' + (el.getAttribute(n) || ''));
    });
    if (el.hasAttribute('data-kt-q')) {
      parts.push('kt-q');
    }
    return parts.join('|');
  }
  function rememberSearchField(el) {
    var start = null;
    var end = null;
    try {
      start = el.selectionStart;
      end = el.selectionEnd;
    } catch (e) { /* vissa typer saknar markör */ }
    var userLeft = !!(heldSearch && heldSearch.userLeft && heldSearch.el === el);
    heldSearch = {
      el: el,
      userLeft: userLeft || searchLeftByUser === el,
      key: searchFieldKey(el),
      value: String(el.value || ''),
      start: start,
      end: end,
      page: pageOf(location.href),
      at: Date.now()
    };
  }
  /* Fokus lämnade sökrutan för att skalet gjorde main inert eller bytte ut innehållet (inte för att
     användaren klickade någon annanstans): då ska fokus och markör tillbaka efter bytet. */
  document.addEventListener('focusout', function (event) {
    var t = event.target;
    if (!isSearchField(t)) {
      return;
    }
    var to = event.relatedTarget;
    var main = document.querySelector('main.main');
    var forced = !!(t.closest && t.closest('[inert]')) || !to || to === document.body;
    if (forced && main && main.contains(t)) {
      rememberSearchField(t);
    } else if (heldSearch && heldSearch.el === t) {
      heldSearch = null;
    }
  }, true);
  var searchLeftByUser = null;
  document.addEventListener('focusin', function (event) {
    if (isSearchField(event.target)) {
      searchLeftByUser = null;
    }
  }, true);
  document.addEventListener('pointerdown', function (event) {
    var t = event.target;
    var a = document.activeElement;
    if (isSearchField(a) && t !== a && !(a.contains && a.contains(t))) {
      searchLeftByUser = a;
    }
    if (heldSearch && t !== heldSearch.el && !(heldSearch.el.contains && heldSearch.el.contains(t))) {
      heldSearch.userLeft = true;
    }
  }, true);
  document.addEventListener('keydown', function (event) {
    if (heldSearch && event.key === 'Tab') {
      heldSearch.userLeft = true;
    }
  }, true);
  function captureSearchField(main) {
    var a = document.activeElement;
    if (isSearchField(a) && main && main.contains(a)) {
      rememberSearchField(a);
      return;
    }
    /* Fältet har redan tappat fokus (inert) men finns kvar: läs aktuell text, behåll sparad markör. */
    if (heldSearch && heldSearch.el && heldSearch.el.isConnected && main && main.contains(heldSearch.el)) {
      heldSearch.value = String(heldSearch.el.value || '');
      heldSearch.at = Date.now();
    }
  }
  function restoreSearchField(main) {
    var held = heldSearch;
    heldSearch = null;
    searchLeftByUser = null;
    if (!held || !main || held.userLeft || Date.now() - held.at > 15000) {
      return;
    }
    if (pageOf(location.href) !== held.page) {
      return;
    }
    var a = document.activeElement;
    if (a && a !== document.body && !main.contains(a) && a !== document.documentElement) {
      return;
    }
    if (isSearchField(a) && main.contains(a)) {
      return;
    }
    var fields = main.querySelectorAll('input');
    var target = null;
    for (var i = 0; i < fields.length; i += 1) {
      if (isSearchField(fields[i]) && searchFieldKey(fields[i]) === held.key) {
        target = fields[i];
        break;
      }
    }
    if (!target) {
      return;
    }
    if (target.closest && target.closest('[inert]')) {
      return;
    }
    if (String(target.value || '') !== held.value) {
      target.value = held.value;
    }
    try {
      target.focus({ preventScroll: true });
    } catch (e) {
      target.focus();
    }
    try {
      if (held.start != null) {
        target.setSelectionRange(held.start, held.end == null ? held.start : held.end);
      }
    } catch (e) { /* type=search stöder markör i moderna webbläsare */ }
  }

  function paintListHtml(main, html, q) {
    var box = document.createElement('div');
    box.innerHTML = html;
    applyListQuery(box, q);
    captureSearchField(main);
    main.innerHTML = '';
    while (box.firstChild) {
      main.appendChild(box.firstChild);
    }
    versionEmbeddedAssets(main);
  }

  function versionEmbeddedAssets(root) {
    if (!root || !root.querySelectorAll) {
      return;
    }
    [].slice.call(root.querySelectorAll('script[src]')).forEach(function (el) {
      var raw = el.getAttribute('src');
      if (!raw) {
        return;
      }
      var next = assetVersion(raw);
      if (next && next !== raw) {
        el.setAttribute('src', next);
      }
    });
  }

  function assetVersion(src) {
    try {
      var u = new URL(src, location.href);
      if (u.origin !== location.origin || !/\.(js|css)$/i.test(u.pathname)) {
        return src;
      }
      var el = document.getElementById('flow-asset-v');
      if (el) {
        try {
          window.__flowAssetV = JSON.parse(el.textContent || '{}');
        } catch (e) {
          if (!window.__flowAssetV) {
            window.__flowAssetV = {};
          }
        }
      } else if (!window.__flowAssetV) {
        window.__flowAssetV = {};
      }
      var path = u.pathname.replace(/^\/+/, '');
      var v = window.__flowAssetV[path] || '';
      if (!v) {
        Object.keys(window.__flowAssetV).forEach(function (k) {
          if (!v && path.slice(-k.length) === k) {
            v = window.__flowAssetV[k];
          }
        });
      }
      // Innehållshashen vinner över en hårdkodad ?v=3 när skalet sätter in länken.
      if (v) {
        u.searchParams.set('v', String(v));
        return u.pathname + u.search + u.hash;
      }
      if (u.searchParams.get('v')) {
        return u.pathname + u.search + u.hash;
      }
      return src;
    } catch (e) {
      return src;
    }
  }

  function restoreListQuery(main) {
    var q = listQueryNow();
    if (!q) {
      q = queryOf(location.href);
    }
    applyListQuery(main, q);
  }

  /* Avbryter bara sökhämtningar (nyckel med q=) när ett nytt tecken skrivs. Övriga navigeringar lämnas orörda. */
  function abortSearchFetches() {
    inflight.forEach(function (entry, key) {
      if (entry && entry.ctrl && /[?&]q=/.test(key)) {
        try { entry.ctrl.abort(); } catch (e) {}
        inflight.delete(key);
      }
    });
  }

  function abortShellFetches() {
    inflight.forEach(function (entry) {
      if (entry && entry.ctrl) {
        try { entry.ctrl.abort(); } catch (e) {}
      }
    });
    inflight.clear();
    var ctrls = listCtrls.splice(0, listCtrls.length);
    ctrls.forEach(function (ctrl) {
      try { ctrl.abort(); } catch (e) {}
    });
    if (window.flowBackground) {
      window.flowBackground.abort();
    }
    if (warm && warm.ctrl && warm.ctrl.signal && warm.ctrl.signal.aborted) {
      warm = null;
    }
  }

  function abortListFetches() {
    var ctrls = listCtrls.splice(0, listCtrls.length);
    var drop = [];
    inflight.forEach(function (entry, key) {
      if (key.indexOf('p=ordrar') !== -1 && !/(?:^|[?&])id=[1-9]\d*(?:&|$)/.test(key)) {
        drop.push(key);
        if (entry && entry.ctrl) {
          ctrls.push(entry.ctrl);
        }
      }
    });
    drop.forEach(function (key) {
      inflight.delete(key);
    });
    ctrls.forEach(function (ctrl) {
      try { ctrl.abort(); } catch (e) {}
    });
  }

  function onInbox() {
    /* page-inkorg med egen lista (#ix). Vyer och Regler har inte den listan
       och får skalets partial i stället för en hel sidladdning. */
    return document.body.classList.contains('page-inkorg') && !!document.getElementById('ix');
  }

  function calSameCompanyNav(a) {
    if (!a || !a.closest || !document.querySelector('[data-js="cal-page"]')) {
      return false;
    }
    if (a.closest('.chrome-company') || !a.closest('[data-js="cal-page"], [data-js="side-slot"]')) {
      return false;
    }
    if (!a.matches('[data-js="cal-nav"], .cal-filter-main a.chip, .cal-filter-products a.chip, a.week-chip, a.week-now')) {
      return false;
    }
    var u;
    try {
      u = new URL(a.href, location.href);
    } catch (e) {
      return false;
    }
    if ((u.searchParams.get('p') || '') !== 'bookings') {
      return false;
    }
    if (u.searchParams.get('open') || u.searchParams.get('id') || u.searchParams.get('from_reminder') || u.searchParams.get('intent')) {
      return false;
    }
    var co = u.searchParams.get('co') || '';
    var bootCo = '';
    var bootEl = document.getElementById('flow-cal-boot');
    if (bootEl) {
      try {
        bootCo = String((JSON.parse(bootEl.textContent || '{}') || {}).company || '');
      } catch (e2) {
        bootCo = '';
      }
    }
    if (co && bootCo && co !== bootCo) {
      return false;
    }
    return true;
  }

  function skipLink(a) {
    if (!a) {
      return true;
    }
    if (calSameCompanyNav(a)) {
      return true;
    }
    if (a.target && a.target !== '_self') {
      return true;
    }
    if (a.hasAttribute('download') || a.hasAttribute('data-flow-full')) {
      return true;
    }
    /* Utskickens filterchips byter urval i sidan. Skalet ska inte ladda om. */
    if (a.hasAttribute('data-set')) {
      return true;
    }
    /* Statusfilter och Visa fler har egna lyssnare. Skalet får inte
       hamta tavlan fore dem, aven nar lanken bar who/job eller chip. */
    if (a.matches('a.ordrar-filter, .ordrar-board a.crm-more')) {
      return true;
    }
    if (a.matches('a.item-main, [data-js="close-row"], [data-js="reminder-more"], [data-kt-chip], [data-kt-more]')) {
      var kt = a.closest ? a.closest('[data-kt-server="1"]') : null;
      if (!(kt && a.matches('a.item-main, [data-kt-chip], [data-kt-more]'))) {
        return true;
      }
    }
    var href = a.getAttribute('href') || '';
    if (!href || href.charAt(0) === '#') {
      return true;
    }
    if (/^(mailto:|tel:|sms:|javascript:)/i.test(href)) {
      return true;
    }
    var u;
    try {
      u = new URL(a.href, location.href);
    } catch (e) {
      return true;
    }
    if (u.origin !== location.origin) {
      return true;
    }
    if (!/\/index\.php$/.test(u.pathname) && u.pathname !== '/' && !/\/$/.test(u.pathname)) {
      return true;
    }
    var p = u.searchParams.get('p') || 'reminders';
    /* Bara Inkorgens egen lista. Vyer och Regler är vanliga sidor. */
    if (p === 'inkorg' || p === 'csrf' || p === 'sack') {
      return true;
    }
    if (u.searchParams.get('intent') || u.searchParams.get('format') === 'json') {
      return true;
    }
    if (u.searchParams.get('photo') || u.searchParams.get('fil') || u.searchParams.get('vis') || u.searchParams.get('file') || u.searchParams.get('fortnox_kontroll')) {
      return true;
    }
    return false;
  }

  function eventElement(event) {
    var t = event && event.target;
    if (t && t.nodeType === 3) {
      t = t.parentNode;
    }
    return (t && t.closest) ? t : null;
  }

  function formControlTarget(event) {
    var t = eventElement(event);
    if (!t) {
      return false;
    }
    /* Orderraden är en länk. Texten i den får inte räknas som etikett eller knapp. */
    if (t.closest('a.ordrar-row')) {
      return false;
    }
    return !!t.closest('button, input, select, textarea, label, option');
  }

  /* Tryck som börjar på en orderrad. Klicket kan landa på ett personchip
     när tangentbordet stängs eller listan flyttar sig. Då ska ordern öppnas. */
  var rowPress = null;

  function rememberRow(event) {
    if (!event || (event.button != null && event.button > 0)) {
      return;
    }
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
      return;
    }
    var el = eventElement(event);
    var row = el && el.closest('a.ordrar-row[href]');
    if (!row || !arm({ button: 0 }, row)) {
      if (event.type === 'pointerdown' || event.type === 'touchstart') {
        rowPress = null;
      }
      return;
    }
    rowPress = {
      href: row.href,
      at: Date.now()
    };
    if (urlOrderId(row.href)) {
      prefetch(row.href, { press: true });
    }
  }

  function takePressedRow(event) {
    var press = rowPress;
    rowPress = null;
    if (!press || !press.href) {
      return '';
    }
    if (Date.now() - press.at > 1000) {
      return '';
    }
    if (event && (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || (event.button != null && event.button > 0))) {
      return '';
    }
    /* Avståndet ignoreras. När tangentbordet stängs kan klicket landa
       hundratals pixlar bort, på personchippet eller Ordrar-fliken. */
    var el = eventElement(event);
    if (!el || el.closest('a.ordrar-row, a.chip, .ordrar-filter, nav.tabs a')) {
      return press.href;
    }
    return '';
  }

  function arm(event, a) {
    if (formControlTarget(event)) {
      return false;
    }
    if (!a || (event && event.defaultPrevented)) {
      return false;
    }
    if (event && event.button != null && event.button !== 0) {
      return false;
    }
    if (event && (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)) {
      return false;
    }
    if (onInbox() && !(a.closest && a.closest('header.chrome'))) {
      return false;
    }
    if (skipLink(a)) {
      return false;
    }
    if (keyOf(a.href) === keyOf(location.href)) {
      return false;
    }
    return true;
  }

  function readStore(key) {
    try {
      return sessionStorage.getItem(STORE + key);
    } catch (e) {
      return null;
    }
  }

  /* Sparad vy: {at, html}. Äldre än DRAW_MS ritas inte. Ren HTML från
     ett äldre skal ritas fortfarande, och byts när svaret kommer. */
  function storedHtml(key) {
    var raw = readStore(key);
    if (!raw) {
      return '';
    }
    if (raw.charAt(0) === '{') {
      try {
        var parsed = JSON.parse(raw);
        if (!parsed || typeof parsed.html !== 'string' || typeof parsed.at !== 'number') {
          return '';
        }
        if (Date.now() - parsed.at > DRAW_MS) {
          return '';
        }
        if (parsed.etag) {
          etags.set(key, String(parsed.etag));
        }
        return parsed.html;
      } catch (e) {
        return '';
      }
    }
    return raw;
  }

  /* keyOf tar bort ws. En sparad vy från innan det, med ws kvar i nyckeln, ritas ändå. */
  function rawStoreKey(url) {
    try {
      var u = new URL(url, location.href);
      u.searchParams.delete('_t');
      u.hash = '';
      return u.pathname + u.search;
    } catch (e) {
      return '';
    }
  }

  function storedFor(url) {
    var html = storedHtml(keyOf(url));
    if (html) {
      return html;
    }
    var raw = rawStoreKey(url);
    if (raw && raw !== keyOf(url)) {
      return storedHtml(raw);
    }
    return '';
  }

  function writeStore(key, html, etag) {
    if (!html || html.length > 480000) {
      return;
    }
    try {
      var row = { at: Date.now(), html: html };
      if (etag) {
        row.etag = String(etag);
      }
      sessionStorage.setItem(STORE + key, JSON.stringify(row));
    } catch (e) {
      /* kvoten är full */
    }
  }

  function clearStore() {
    try {
      var drop = [];
      var i;
      for (i = 0; i < sessionStorage.length; i += 1) {
        var k = sessionStorage.key(i) || '';
        if (k.indexOf(STORE) === 0) {
          drop.push(k);
        }
      }
      drop.forEach(function (k) {
        sessionStorage.removeItem(k);
      });
    } catch (e) {
      /* privat läge */
    }
  }

  /* En skrivning gör sparad HTML gammal. Minnet och sessionStorage
     får inte rita vyn från före sparningen. */
  function invalidateViews() {
    viewEpoch += 1;
    mem.clear();
    etags.clear();
    warm = null;
    clearStore();
    heldListHtml = '';
    heldListKey = '';
  }

  function markTab(url) {
    var page = pageOf(url);
    var tabs = document.querySelectorAll('nav.tabs a.tab');
    /* En flik vars href har p=<sidan> vinner (kärnmenyns Kontakter är en egen flik). Annars gäller mappningen (Flow: Kontakter -> Övrigt). */
    var exact = [];
    tabs.forEach(function (a) {
      if (pageOf(a.href) === page) {
        exact.push(a);
      }
    });
    /* Flera flikar med samma p (Att göra pekad på Inkorgen med query): den vars query stämmer med adressen vinner, en utan query vinner annars. */
    if (exact.length > 1) {
      var cur = new URL(url, location.href).searchParams;
      var best = exact.filter(function (a) {
        var q = new URL(a.href, location.href).searchParams;
        var extra = 0;
        var same = true;
        q.forEach(function (v, k) {
          if (k === 'p' || k === 'co') {
            return;
          }
          extra++;
          if (cur.get(k) !== v) {
            same = false;
          }
        });
        return extra > 0 && same;
      });
      exact = best.length ? best : exact.filter(function (a) {
        var n = 0;
        new URL(a.href, location.href).searchParams.forEach(function (v, k) {
          if (k !== 'p' && k !== 'co') {
            n++;
          }
        });
        return n === 0;
      });
    }
    var key = exact.length ? page : navKey(page);
    tabs.forEach(function (a) {
      /* Flikens egen sida jämförs direkt: kärnmenyns Kontakter-flik får inte räknas som Övrigt. */
      var on = exact.length ? exact.indexOf(a) !== -1 : pageOf(a.href) === key;
      a.classList.toggle('is-on', on);
      if (on) {
        a.setAttribute('aria-current', 'page');
      } else {
        a.removeAttribute('aria-current');
      }
    });
  }

  function togglePill(link) {
    var parent = link.parentElement;
    if (!parent) {
      return;
    }
    var peers = parent.querySelectorAll(':scope > a.chip, :scope > a.tag-chip, :scope > a.smart-tile');
    if (!peers.length) {
      return;
    }
    peers.forEach(function (el) {
      var on = el === link;
      el.classList.toggle('is-on', on);
      if (on) {
        el.setAttribute('aria-current', 'true');
      } else {
        el.removeAttribute('aria-current');
      }
    });
  }

  function logT() {
    if (!window.__flowT) {
      return;
    }
    var c = performance.getEntriesByName('flow:click').pop();
    var p = performance.getEntriesByName('flow:paint').pop();
    var d = performance.getEntriesByName('flow:done').pop();
    if (!c) {
      return;
    }
    console.log('[flow]', {
      click: 0,
      paint: p ? Math.round(p.startTime - c.startTime) : null,
      done: d ? Math.round(d.startTime - c.startTime) : null
    });
  }

  // Fliken dold medan klicket väntar: tiden är inte en upplevd väntan, rapporten flaggas (bg=1).
  var clickHidden = false;

  function markClick() {
    clickHidden = false;
    try {
      performance.clearMarks('flow:click');
      performance.clearMarks('flow:paint');
      performance.clearMarks('flow:done');
      performance.mark('flow:click');
    } catch (e) {
      /* äldre webbläsare */
    }
  }

  function markPaint() {
    try {
      performance.mark('flow:paint');
    } catch (e) {
      /* ignore */
    }
    logT();
  }

  function markDone() {
    if (doneFor === gen) {
      return;
    }
    doneFor = gen;
    try {
      performance.mark('flow:done');
      if (performance.getEntriesByName('flow:paint').length) {
        performance.measure('flow:click-to-paint', 'flow:click', 'flow:paint');
      }
      performance.measure('flow:click-to-done', 'flow:click', 'flow:done');
      logT();
      reportClickDone();
    } catch (e) {
      /* jsdom och äldre webbläsare saknar delar av performance */
    }
  }

  function reportClickDone() {
    var c = performance.getEntriesByName('flow:click').pop();
    var d = performance.getEntriesByName('flow:done').pop();
    if (!c || !d) {
      return;
    }
    var ms = Math.round(d.startTime - c.startTime);
    if (!(ms >= 1500) || ms > 120000) {
      return;
    }
    var meta = document.querySelector('meta[name="csrf"]');
    var token = meta ? (meta.getAttribute('content') || '') : '';
    if (!token) {
      return;
    }
    var body = new URLSearchParams();
    body.set('_csrf', token);
    body.set('action', 'timing.click');
    body.set('ms', String(ms));
    body.set('page', pageOf(location.href));
    if (clickHidden) {
      body.set('bg', '1');
    }
    fetch(location.pathname || 'index.php', {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: true,
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json'
      },
      body: body.toString()
    }).catch(function () {});
  }

  function rowText(row, sel) {
    var el = row.querySelector(sel);
    return el ? (el.textContent || '').replace(/\s+/g, ' ').trim() : '';
  }

  function paintNow(url, link) {
    var main = document.querySelector('main.main');
    if (!main) {
      return;
    }
    /* Spara listan innan ordern (eller en annan vy) ersätter den. */
    rememberVisibleList();
    if (urlOrderId(location.href) && !urlOrderId(url)) {
      /* Ordern står kvar nedtonad tills listan kommer. */
      endWait();
      waitTok = window.flowWait.start(main);
      markPaint();
      return;
    }
    var keepQ = '';
    if (isListUrl(url)) {
      keepQ = listQueryNow() || queryOf(url);
    }
    markClick();
    markTab(url);
    ensureStyles(pageStyleHrefs(url));
    if (link && link.closest && link.closest('.chrome-company')) {
      togglePill(link);
    }
    /* Minnet och sessionStorage ritas om de är yngre än DRAW_MS. Hämtningen kommer efter. */
    var cached = viewHtml(url);
    var showingList = !!(main.querySelector('.ordrar-board') && !mainHasOrder(main));
    endWait();
    if (cached) {
      if (isListUrl(url)) {
        paintListHtml(main, cached, keepQ);
        rememberListHtml(url, main.innerHTML);
        restoreSearchField(main);
      } else {
        captureSearchField(main);
        main.innerHTML = cached;
        versionEmbeddedAssets(main);
        restoreSearchField(main);
      }
    } else if (isListUrl(url) && showingList) {
      if (link && link.matches && link.matches('a.chip, a.tag-chip, a.smart-tile')) {
        togglePill(link);
      }
      applyListQuery(main, keepQ);
      rememberListHtml(url, main.innerHTML);
    } else if (urlOrderId(url) && link && link.matches && link.matches('a.ordrar-row')) {
      /* Radens uppgifter ritas direkt. Den förra postens innehåll ska inte stå kvar. */
      var pend = {
        title: rowText(link, '.ordrar-name'),
        kicker: rowText(link, '.ordrar-product'),
        sub: rowText(link, '.ordrar-step-label')
      };
      var shared = main.querySelector('.ordrar-shared');
      var slot = shared && shared.querySelector('.ordrar-shared-order');
      if (slot) {
        shared.classList.remove('is-auto');
        shared.classList.add('has-id');
        waitTok = window.flowWait.fill(slot, pend);
      } else {
        waitTok = window.flowWait.fill(main, pend);
      }
    } else {
      /* Allt annat: innehållet står kvar nedtonat tills svaret kommer. */
      if (link && link.matches && link.matches('a.chip, a.tag-chip, a.smart-tile')) {
        togglePill(link);
      }
      waitTok = window.flowWait.start(main);
    }
    main.setAttribute('aria-busy', 'true');
    markPaint();
    paintArmed = true;
  }

  function ensureStyles(list) {
    (list || []).forEach(function (href) {
      href = assetVersion(href);
      var abs;
      try {
        abs = new URL(href, location.href).href;
      } catch (e) {
        return;
      }
      var found = false;
      document.querySelectorAll('link[rel="stylesheet"]').forEach(function (el) {
        if (el.href === abs) {
          found = true;
        }
      });
      if (found) {
        return;
      }
      var link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = href;
      document.head.appendChild(link);
    });
  }

  function runScripts(root) {
    [].slice.call(root.querySelectorAll('script')).forEach(function (old) {
      var type = (old.getAttribute('type') || '').toLowerCase();
      if (type.indexOf('json') !== -1) {
        return;
      }
      var src = old.getAttribute('src');
      if (src) {
        var path = src;
        try {
          path = new URL(src, location.href).pathname;
        } catch (e) {
          path = src;
        }
        window.__flowSrc = window.__flowSrc || {};
        if (window.__flowSrc[path]) {
          if (path.indexOf('ordrar-v3') !== -1 && root.querySelector('[data-v3-root]') && typeof window.flowOrdrarV3Mount === 'function') {
            window.flowOrdrarV3Mount();
          } else if (path.indexOf('ordrar-v3') !== -1 && root.querySelector('[data-v3-root]')) {
            window.__flowShellFallback = true;
          }
          old.remove();
          return;
        }
        window.__flowSrc[path] = 1;
        var ext = document.createElement('script');
        ext.src = assetVersion(src);
        ext.async = false;
        old.replaceWith(ext);
        return;
      }
      var inline = document.createElement('script');
      inline.text = old.textContent || '';
      old.replaceWith(inline);
    });
  }

  function swapHtml(main, html, url) {
    if (urlOrderId(location.href) && htmlIsList(html)) {
      return false;
    }
    var sheet = document.getElementById('booking-sheet');
    var keep = pageOf(url) === 'bookings' && sheet && main.contains(sheet) ? sheet : null;
    // app.js är bunden till just de här dialogerna. Nya kopior får inga lyssnare (#1915).
    var dialogs = keep ? ['booking-read', 'booking-rep-ask'].map(function (id) {
      return document.getElementById(id);
    }).filter(function (el) {
      return el && main.contains(el);
    }) : [];
    dialogs.forEach(function (el) {
      if (el.open) {
        el.close();
      }
      el.remove();
    });
    if (keep) {
      keep.remove();
    }
    captureSearchField(main);
    main.innerHTML = html;
    if (!keep) {
      return true;
    }
    var fresh = main.querySelector('#booking-sheet');
    if (fresh) {
      var freshForm = fresh.querySelector('#booking-form');
      var oldForm = keep.querySelector('#booking-form');
      if (freshForm && oldForm) {
        var action = freshForm.getAttribute('action');
        if (action) {
          oldForm.setAttribute('action', action);
        }
      }
      var company = fresh.querySelector('#booking-company');
      var companyField = keep.querySelector('#booking-company');
      if (company && companyField) {
        companyField.value = company.value;
      }
      fresh.remove();
    }
    main.appendChild(keep);
    dialogs.forEach(function (el) {
      var copy = main.querySelector('#' + el.id);
      if (copy) {
        copy.replaceWith(el);
      } else {
        main.appendChild(el);
      }
    });
    return true;
  }

  function pageNeedsAppJs(p) {
    var el = document.getElementById('flow-app-js-pages');
    if (!el) {
      return true;
    }
    var list;
    try {
      list = JSON.parse(el.textContent || '[]');
    } catch (e) {
      return true;
    }
    if (!list || !list.length) {
      return true;
    }
    return list.indexOf(p) !== -1;
  }

  var appJsPromise = null;

  function loadScriptOnce(src) {
    var path = src;
    try {
      path = new URL(src, location.href).pathname;
    } catch (e) {
      path = src;
    }
    window.__flowSrc = window.__flowSrc || {};
    if (window.__flowSrc[path]) {
      return Promise.resolve();
    }
    return new Promise(function (resolve, reject) {
      var ext = document.createElement('script');
      ext.src = assetVersion(src);
      ext.async = false;
      ext.onload = function () {
        window.__flowSrc[path] = 1;
        resolve();
      };
      ext.onerror = function () {
        reject(new Error('script'));
      };
      document.body.appendChild(ext);
    });
  }

  /* app.js delades i kärnan och sju fristående delar (KOM-124). Delarna laddas direkt efter app.js i den här
     ordningen (samma lista som flow_js_parts() i src/bootstrap.php), som när de låg i samma fil. */
  var APP_JS_PARTS = [
      '/assets/js/app-datumvaljare.js',
      '/assets/js/app-sigen-kalkyl.js',
      '/assets/js/app-offert-ev.js',
      '/assets/js/app-offert-spara.js',
      '/assets/js/app-kalender-konton.js',
      '/assets/js/app-rot.js',
      '/assets/js/app-mall.js'
  ];

  /* optimistic.js före app.js: snooze-hjälparna läses när app.js startar. */
  function ensurePageScripts(page) {
    if (!pageNeedsAppJs(page) || typeof window.flowBindReminders === 'function') {
      return Promise.resolve();
    }
    if (appJsPromise) {
      return appJsPromise;
    }
    var pending = loadScriptOnce('/assets/js/optimistic.js').then(function () {
      /* Alla script läggs in samma tick (ext.async = false: hämtas parallellt, körs i insättningsordning), så att
         delarna inte fördröjer skalet mer än en enda fil gjorde. */
      return Promise.all(['/assets/js/app.js'].concat(APP_JS_PARTS).map(loadScriptOnce));
    }).then(function () {
      if (typeof window.flowBindReminders !== 'function') {
        throw new Error('app.js');
      }
    });
    appJsPromise = pending.catch(function (err) {
      appJsPromise = null;
      throw err;
    });
    return appJsPromise;
  }

  function arrive(main) {
    window.__flowShellFallback = false;
    runScripts(main);
    if (main.querySelector('[data-kontakt-skapa]')) {
      if (typeof window.flowKontaktSkapaBind === 'function') {
        window.flowKontaktSkapaBind();
      } else {
        loadScriptOnce('/assets/js/kontakt-skapa.js').catch(function () {});
      }
    }
    if (main.querySelector('[data-seg-form]') && !window.flowUtskickSegment) {
      loadScriptOnce('/assets/js/utskick-segment.js').catch(function () {});
    }
    if (typeof window.flowBindReminders === 'function') {
      window.flowBindReminders(main);
    }
    if (typeof window.flowBootCalendar === 'function') {
      window.flowBootCalendar();
    }
    if (typeof window.flowBootOffert === 'function') {
      window.flowBootOffert();
    }
    if (typeof window.flowBootOffertEv === 'function') {
      window.flowBootOffertEv();
    }
    if (typeof window.flowBootOffertSave === 'function') {
      window.flowBootOffertSave();
    }
    if (typeof window.flowBootCalAccounts === 'function') {
      window.flowBootCalAccounts();
    }
    if (typeof window.flowBootRot === 'function') {
      window.flowBootRot();
    }
    if (typeof window.flowBootMall === 'function') {
      window.flowBootMall();
    }
  }

  function apply(data, url, epoch) {
    var main = document.querySelector('main.main');
    if (!main || !data || data.ok !== true || typeof data.html !== 'string') {
      throw new Error('partial');
    }
    if (data.csrf) {
      var meta = document.querySelector('meta[name="csrf"]');
      if (meta) {
        meta.setAttribute('content', data.csrf);
      }
      document.querySelectorAll('input[name="_csrf"]').forEach(function (input) {
        input.value = data.csrf;
      });
    }
    ensureStyles(data.styles);
    if (data.title) {
      document.title = data.title;
    }
    if (typeof data.bodyClass === 'string') {
      document.body.className = data.bodyClass;
    }
    if (data.chrome) {
      var chrome = document.querySelector('header.chrome');
      if (chrome) {
        var wrap = document.createElement('div');
        wrap.innerHTML = data.chrome;
        var next = wrap.querySelector('header.chrome');
        if (next) {
          chrome.replaceWith(next);
        }
      }
      if (typeof window.flowApplyTheme === 'function') {
        window.flowApplyTheme();
      }
    }
    var key = keyOf(url);
    /* En listvy får aldrig ritas när adressen redan är en order.
       Gäller även om svaret startade före klicket och generationen
       av någon anledning fortfarande matchar. */
    if (urlOrderId(location.href) && (!urlOrderId(url) || htmlIsList(data.html))) {
      if (htmlIsList(data.html)) {
        mem.delete(key);
      }
      endWait();
      return;
    }
    if (urlOrderId(url) && htmlIsList(data.html)) {
      mem.delete(key);
      endWait();
      return;
    }
    var same = main.getAttribute('data-flow-url') === key && lastHtml === data.html;
    var listQ = '';
    var swapped = false;
    if (!same && isListUrl(url) && htmlIsList(data.html) && !urlOrderId(location.href)) {
      /* Filtrera i en lös DOM innan listan ritas, så raderna inte byter plats under pekaren. */
      listQ = listQueryNow() || queryOf(location.href) || queryOf(url);
      paintListHtml(main, data.html, listQ);
      window.flowListQuery = listQ;
      commitListHistory(listQ);
      lastHtml = main.innerHTML;
      main.setAttribute('data-flow-url', keyOf(location.href));
      swapped = true;
    } else if (!same) {
      if (swapHtml(main, data.html, url) === false) {
        return;
      }
      lastHtml = data.html;
      main.setAttribute('data-flow-url', key);
      swapped = true;
    }
    if (!swapped) {
      finishApply(main, data, url, key, epoch);
      return;
    }
    var started = window.flowNavGen || 0;
    ensurePageScripts(pageOf(url)).then(function () {
      if ((window.flowNavGen || 0) !== started) {
        return;
      }
      arrive(main);
      endWait();
      restoreSearchField(main);
      if (window.__flowShellFallback) {
        location.href = url;
        return;
      }
      finishApply(main, data, url, key, epoch);
    }).catch(function () {
      if ((window.flowNavGen || 0) !== started) {
        return;
      }
      location.href = url;
    });
  }

  function finishApply(main, data, url, key, epoch) {
    var nextNav = navKey(pageOf(url));
    markTab(url);
    if (prevNav && nextNav !== prevNav) {
      window.scrollTo(0, 0);
    }
    prevNav = nextNav;
    /* Före cache-blocket: rememberVisibleList nekar sparning medan main väntar. */
    endWait();
    /* En skrivning under hämtningen gör svaret gammalt. Det ritas, men
       lagras inte så nästa klick inom 2,5 s inte tar recent-vägen. */
    var cacheOk = epoch === undefined || epoch === viewEpoch;
    if (cacheOk && isListUrl(location.href) && htmlIsList(main.innerHTML)) {
      rememberVisibleList();
    } else if (cacheOk && !htmlIsSkeleton(data.html)) {
      writeStore(key, data.html);
    }
    main.removeAttribute('aria-busy');
    markUpdating(false);
    requestAnimationFrame(markDone);
    scheduleIdlePrefetch();
  }

  function fresh(url) {
    var key = keyOf(url);
    var epoch = viewEpoch;
    var existing = inflight.get(key);
    if (existing && existing.gen === gen) {
      return existing.promise;
    }
    var started = gen;
    while (inflight.size >= FETCH_MAX) {
      var oldest = inflight.keys().next().value;
      var old = inflight.get(oldest);
      inflight.delete(oldest);
      if (old && old.ctrl) {
        try { old.ctrl.abort(); } catch (e) {}
      }
    }
    var ctrl = new AbortController();
    if (isListUrl(url)) {
      listCtrls.push(ctrl);
    }
    var pending = fetch(url, {
      credentials: 'same-origin',
      signal: ctrl.signal,
      headers: partialHeaders(url, false)
    }).then(function (res) {
      return readPartial(res, key);
    }).then(function (data) {
      if (started !== gen || (urlOrderId(location.href) && data && htmlIsList(data.html))) {
        var stale = new Error('stale');
        stale.name = 'StaleNav';
        throw stale;
      }
      if (data && data.busy && !data.html) {
        throw new Error('busy');
      }
      if (!data || data.ok !== true) {
        throw new Error('partial');
      }
      if (epoch === viewEpoch && !(urlOrderId(url) && htmlIsList(data.html))) {
        mem.set(key, { at: Date.now(), data: data });
      }
      return data;
    });
    inflight.set(key, { gen: started, promise: pending, ctrl: ctrl });
    var drop = function () {
      var cur = inflight.get(key);
      if (cur && cur.promise === pending) {
        inflight.delete(key);
      }
      var at = listCtrls.indexOf(ctrl);
      if (at !== -1) {
        listCtrls.splice(at, 1);
      }
    };
    pending.then(drop, function (err) {
      drop();
      /* Avbruten hämtning får inte kasta bort en vy som redan ritats. */
      if (err && (err.name === 'AbortError' || err.name === 'StaleNav')) {
        return;
      }
      mem.delete(key);
      etags.delete(key);
    });
    return pending;
  }

  function preloadScript(src) {
    var href = assetVersion(src);
    var abs;
    try {
      abs = new URL(href, location.href).href;
    } catch (e) {
      return;
    }
    var found = false;
    document.querySelectorAll('link[rel="preload"][as="script"]').forEach(function (el) {
      if (el.href === abs) {
        found = true;
      }
    });
    if (found) {
      return;
    }
    var link = document.createElement('link');
    link.rel = 'preload';
    link.as = 'script';
    link.href = href;
    document.head.appendChild(link);
  }

  /* GET som skriver sessionen. Inkorg byter kontor via flow_inkorg_box_pin.
     Påminnelser utan arbetsläge i adressen glömmer personvalet, men
     förhämtning stänger sessionen först: HTML blir förvalet medan
     $_SESSION['flow_reminder_who'] ligger kvar. */
  function prefetchWritesSession(url) {
    var p = pageOf(url);
    if (p === 'inkorg' || p.indexOf('inkorg-') === 0) {
      return true;
    }
    return p === 'reminders' || p === 'reminder';
  }

  /* Hovring hoppar över tunga listor. En orderlänk är samma GET som klicket.
     Vila-förhämtning tar listorna, en i taget. */
  function prefetchSkips(url) {
    if (prefetchWritesSession(url)) {
      return true;
    }
    var p = pageOf(url);
    if (p === 'ordrar' && urlOrderId(url)) {
      return false;
    }
    return p === 'bookings' || p === 'ordrar' || p === 'notiser' || p === 'kontakter';
  }

  function prefetchCount() {
    try {
      var n = parseInt(sessionStorage.getItem(PREFETCH_KEY) || '0', 10);
      return n > 0 ? n : 0;
    } catch (e) {
      return PREFETCH_MAX;
    }
  }

  function prefetchBudget() {
    return prefetchCount() < PREFETCH_MAX;
  }

  function prefetchSpend() {
    try {
      sessionStorage.setItem(PREFETCH_KEY, String(prefetchCount() + 1));
    } catch (e) {
      /* privat läge: räkna inte fler */
    }
  }

  function saveDataOn() {
    var conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
    return !!(conn && conn.saveData);
  }

  function prefetchAllowed() {
    if (document.documentElement.getAttribute('data-flow-cold') === '1') {
      return false;
    }
    if (document.visibilityState === 'hidden' || document.readyState !== 'complete') {
      return false;
    }
    if (saveDataOn()) {
      return false;
    }
    return (Date.now() - lastActive) >= QUIET_MS;
  }

  function partialHeaders(url, prefetching) {
    var headers = {
      'X-Flow-Partial': '1',
      Accept: 'text/html, application/json'
    };
    if (prefetching) {
      headers['Sec-Purpose'] = 'prefetch';
    }
    var et = etags.get(keyOf(url));
    if (et) {
      headers['If-None-Match'] = et;
    }
    return headers;
  }

  function readPartial(res, key) {
    if (res.status === 304) {
      var hit = mem.get(key);
      if (hit && hit.data && hit.data.ok === true) {
        return Promise.resolve(hit.data);
      }
      var html = storedHtml(key);
      if (html) {
        var saved = { ok: true, html: html };
        mem.set(key, { at: Date.now(), data: saved });
        return Promise.resolve(saved);
      }
      throw new Error('partial');
    }
    var ct = res.headers.get('content-type') || '';
    if (!res.ok || ct.indexOf('application/json') === -1) {
      throw new Error('partial');
    }
    var et = res.headers.get('ETag');
    if (et) {
      etags.set(key, et);
    }
    return res.json();
  }

  function takeWarm(key) {
    if (!warm || warm.key !== key) {
      return null;
    }
    var found = warm;
    warm = null;
    if (window.flowBackground && window.flowBackground.ctrl === found.ctrl) {
      window.flowBackground.release(found.ctrl);
    }
    return found.promise;
  }

  function prefetch(url, opts) {
    opts = opts || {};
    if (document.visibilityState === 'hidden' && !opts.press) {
      return null;
    }
    if (inflight.size > 0 || (window.flowBackground && window.flowBackground.busy())) {
      return null;
    }
    if (prefetchWritesSession(url)) {
      return null;
    }
    if (!opts.press && !prefetchAllowed()) {
      return null;
    }
    if (!opts.idle && !opts.press && prefetchSkips(url)) {
      return null;
    }
    if (!prefetchBudget()) {
      return 'stop';
    }
    ensureStyles(pageStyleHrefs(url));
    /* Hämta filen men kör den inte förrän mål-DOM:en finns. En tidig körning
       missar sidans egna bindningar (mjuk påminnelsepoll, kalenderark). */
    if (pageNeedsAppJs(pageOf(url)) && typeof window.flowBindReminders !== 'function') {
      preloadScript('/assets/js/optimistic.js');
      preloadScript('/assets/js/app.js');
      APP_JS_PARTS.forEach(preloadScript);
    }
    var key = keyOf(url);
    var hit = mem.get(key);
    if ((hit && Date.now() - hit.at < IDLE_MS) || inflight.has(key) || window.flowBackground.busy()) {
      return null;
    }
    var ctrl = window.flowBackground.take();
    if (!ctrl) {
      return null;
    }
    prefetchSpend();
    var epoch = viewEpoch;
    var aborted = false;
    ctrl.signal.addEventListener('abort', function () { aborted = true; });
    var promise = fetch(url, {
      credentials: 'same-origin',
      signal: ctrl.signal,
      headers: partialHeaders(url, true)
    }).then(function (res) {
      return readPartial(res, key);
    }).then(function (data) {
      if (epoch !== viewEpoch) {
        return null;
      }
      if (data && data.styles) {
        ensureStyles(data.styles);
      }
      if (data && data.ok === true && !(urlOrderId(url) && htmlIsList(data.html))) {
        mem.set(key, { at: Date.now(), data: data });
        writeStore(key, data.html, etags.get(key));
      }
      return data || null;
    }).catch(function () {
      return null;
    }).then(function (data) {
      window.flowBackground.release(ctrl);
      if (warm && warm.ctrl === ctrl) {
        warm = null;
      }
      /* Ett avbrutet försök ska inte förbruka en av de fyra platserna. */
      if (aborted) {
        try {
          var n = prefetchCount();
          if (n > 0) {
            sessionStorage.setItem(PREFETCH_KEY, String(n - 1));
          }
        } catch (e) {}
      }
      return data;
    });
    warm = { key: key, ctrl: ctrl, promise: promise, press: !!opts.press };
    return promise;
  }

  function tabHref(page) {
    var href = '';
    document.querySelectorAll('nav.tabs a.tab').forEach(function (a) {
      if (href || !a.href || a.hasAttribute('data-flow-full')) {
        return;
      }
      if (pageOf(a.href) === page && !urlOrderId(a.href)) {
        href = a.href;
      }
    });
    if (!href && page === 'utskick') {
      try {
        var u = new URL(location.href);
        u.searchParams.set('p', 'utskick');
        u.searchParams.delete('id');
        u.searchParams.delete('flik');
        u.hash = '';
        href = u.pathname + u.search;
      } catch (e) {
        href = '';
      }
    }
    return href;
  }

  function cancelIdlePrefetch() {
    idleGen += 1;
    if (idleTimer) {
      window.clearTimeout(idleTimer);
      idleTimer = 0;
    }
    if (idleHandle && typeof cancelIdleCallback === 'function') {
      try { cancelIdleCallback(idleHandle); } catch (e) {}
    }
    idleHandle = 0;
  }

  /* Först när sidan varit stilla i QUIET_MS. En i taget. Klick och
     navigering avbryter. Dolt fönster, spara-data och kallstart hoppas över. */
  function scheduleIdlePrefetch() {
    if (document.documentElement.getAttribute('data-flow-cold') === '1') {
      return;
    }
    cancelIdlePrefetch();
    var gen = idleGen;
    var wait = Math.max(0, QUIET_MS - (Date.now() - lastActive));
    idleTimer = window.setTimeout(function () {
      idleTimer = 0;
      if (gen !== idleGen || !prefetchAllowed()) {
        return;
      }
      var run = function () {
        if (gen !== idleGen || !prefetchAllowed()) {
          return;
        }
        idlePrefetchNext(0, gen);
      };
      if (typeof requestIdleCallback === 'function') {
        idleHandle = requestIdleCallback(run);
      } else {
        run();
      }
    }, wait);
  }

  /* Scroll och pekning i sidan får en pågående förhämtning bli klar.
     Bara ett annat skalklick avbryter den, så de fyra platserna inte bränns. */
  function notePrefetchActivity(event) {
    if (!event || event.type === 'wheel') {
      return;
    }
    var el = eventElement(event);
    var link = el && el.closest ? el.closest('a[href]') : null;
    if (event.type === 'pointerdown' || event.type === 'touchstart') {
      if (!(link && arm({ button: 0 }, link))) {
        return;
      }
      lastActive = Date.now();
      if (warm && keyOf(link.href) !== warm.key && window.flowBackground) {
        window.flowBackground.abort();
        warm = null;
      }
      scheduleIdlePrefetch();
      return;
    }
    if (event.type === 'keydown') {
      lastActive = Date.now();
      if (!warm) {
        scheduleIdlePrefetch();
      }
    }
  }

  function idlePrefetchNext(index, gen) {
    if (gen !== idleGen || index >= IDLE_PAGES.length || document.visibilityState === 'hidden') {
      return;
    }
    var page = IDLE_PAGES[index];
    if (navKey(page) === navKey(pageOf(location.href))) {
      idlePrefetchNext(index + 1, gen);
      return;
    }
    var href = tabHref(page);
    if (!href) {
      idlePrefetchNext(index + 1, gen);
      return;
    }
    var hit = mem.get(keyOf(href));
    if (hit && Date.now() - hit.at < IDLE_MS) {
      idlePrefetchNext(index + 1, gen);
      return;
    }
    var pending = prefetch(href, { idle: true });
    if (pending === 'stop') {
      return;
    }
    if (!pending || !pending.then) {
      idlePrefetchNext(index + 1, gen);
      return;
    }
    pending.then(function () {
      if (gen !== idleGen || typeof requestIdleCallback !== 'function') {
        return;
      }
      requestIdleCallback(function () {
        idlePrefetchNext(index + 1, gen);
      });
    });
  }

  function ensureSwr() {
    if (!document.getElementById('flow-swr-style')) {
      var style = document.createElement('style');
      style.id = 'flow-swr-style';
      style.textContent = '#flow-swr{position:fixed;top:0;left:0;right:0;height:2px;z-index:80;pointer-events:none;overflow:hidden}'
        + '#flow-swr[hidden]{display:none}'
        + '#flow-swr .flow-swr-bar{display:block;height:2px;width:35%;background:currentColor;opacity:.55;animation:flow-swr 1.1s ease-in-out infinite}'
        + '@keyframes flow-swr{50%{opacity:.25;transform:translateX(120%)}}'
        + '#flow-swr .flow-swr-text{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}';
      document.head.appendChild(style);
    }
    var el = document.getElementById('flow-swr');
    if (el) {
      return el;
    }
    el = document.createElement('div');
    el.id = 'flow-swr';
    el.hidden = true;
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.innerHTML = '<span class="flow-swr-bar" aria-hidden="true"></span><span class="flow-swr-text">Uppdaterar</span>';
    document.body.appendChild(el);
    return el;
  }

  function markUpdating(on) {
    var el = ensureSwr();
    el.hidden = !on;
    var main = document.querySelector('main.main');
    if (!main) {
      return;
    }
    if (on) {
      main.setAttribute('data-flow-stale', '1');
    } else {
      main.removeAttribute('data-flow-stale');
    }
  }

  function go(url, push, opts) {
    opts = opts || {};
    rememberVisibleList();
    var leavingQ = '';
    if (isListUrl(location.href)) {
      leavingQ = listQueryNow();
      applyListQuery(document.querySelector('main.main'), leavingQ);
      commitListHistory(leavingQ);
    }
    if (leavingQ && urlOrderId(url) && !queryOf(url)) {
      try {
        var withQ = new URL(url, location.href);
        withQ.searchParams.set('q', leavingQ);
        url = withQ.pathname + withQ.search + withQ.hash;
      } catch (e) {}
    }
    if (push && isListUrl(url) && !queryOf(url)) {
      listQueryTouched = false;
      listQuery = '';
      window.flowListQuery = '';
    }
    var key = keyOf(url);
    if (warm && warm.press) {
      var pressCtrl = warm.ctrl;
      warm = null;
      if (pressCtrl) {
        try { pressCtrl.abort(); } catch (e) {}
      }
      if (window.flowBackground && window.flowBackground.ctrl === pressCtrl) {
        window.flowBackground.ctrl = null;
      }
    }
    var adopted = takeWarm(key);
    abortShellFetches();
    cancelIdlePrefetch();
    if (urlOrderId(url)) {
      abortListFetches();
    }
    var id = ++gen;
    window.flowNavGen = id;
    try {
      window.dispatchEvent(new CustomEvent('flow:nav', { detail: { gen: id, url: String(url) } }));
    } catch (e) {
      /* äldre webbläsare utan CustomEvent */
    }
    if (push) {
      var stateQ = queryOf(key);
      if (!stateQ && history.state && typeof history.state.flowQ === 'string') {
        stateQ = history.state.flowQ;
      }
      try {
        history.pushState({ flowShell: 1, flowGen: id, flowQ: stateQ }, '', shellUrl(url));
      } catch (e) {
        location.href = url;
        return;
      }
    }
    var hit = mem.get(key);
    if (hit && urlOrderId(url) && !htmlIsOrder(hit.data && hit.data.html)) {
      mem.delete(key);
    }
    /* Sparad HTML är redan ritad. Klicket räknas klart där. Servern får
       sista ordet i bakgrunden, även när cachen är färsk. */
    if (viewHtml(url)) {
      markUpdating(true);
      if (paintArmed) {
        markDone();
      }
    } else {
      markUpdating(false);
    }
    paintArmed = false;
    var epoch = viewEpoch;
    var task = adopted ? adopted.then(function (data) {
      if (data && data.ok === true) {
        return data;
      }
      return fresh(url);
    }) : fresh(url);
    task.then(function (data) {
      if (id !== gen) {
        return;
      }
      if (urlOrderId(location.href) && (!urlOrderId(url) || htmlIsList(data && data.html))) {
        endWait();
        return;
      }
      apply(data, url, epoch);
    }).catch(function (err) {
      if (id !== gen) {
        return;
      }
      if (err && (err.name === 'AbortError' || err.name === 'StaleNav')) {
        endWait();
        return;
      }
      if (urlOrderId(location.href) && !urlOrderId(url)) {
        endWait();
        return;
      }
      location.href = url;
    });
  }

  document.addEventListener('pointerdown', rememberRow, true);

  function ordrarScopeKey(url) {
    try {
      var u = new URL(url, location.href);
      if (pageOf(url) !== 'ordrar' || urlOrderId(url)) {
        return '';
      }
      var who = u.searchParams.get('who') || '';
      var job = u.searchParams.get('job') || '';
      if (who === 'all') {
        who = '';
      }
      if (job === 'all') {
        job = '';
      }
      return (u.searchParams.get('co') || '') + '\n' + who + '\n' + job;
    } catch (e) {
      return '';
    }
  }

  function sameOrdrarScope(url) {
    var main = document.querySelector('main.main');
    var board = main && main.querySelector('.ordrar-board');
    if (!board || mainHasOrder(main)) {
      return false;
    }
    var painted = main.getAttribute('data-flow-url') || location.href;
    if (ordrarScopeKey(painted) === '' || ordrarScopeKey(url) === '') {
      return false;
    }
    if (ordrarScopeKey(painted) !== ordrarScopeKey(url)) {
      return false;
    }
    var who = board.getAttribute('data-board-who') || '';
    var job = board.getAttribute('data-board-job') || '';
    try {
      var u = new URL(url, location.href);
      var urlWho = u.searchParams.get('who') || '';
      var urlJob = u.searchParams.get('job') || '';
      if (urlWho === 'all') {
        urlWho = '';
      }
      if (urlJob === 'all') {
        urlJob = '';
      }
      return urlWho === who && urlJob === job;
    } catch (e2) {
      return false;
    }
  }

  /* Tavlan kan filtrera chip och sök själv när den redan har hela urvalet.
     En serversökning eller ett serverchip har bara den skivan. Då måste
     bakåt hämta listan igen. */
  function ordrarBoardCanPaint(url) {
    var main = document.querySelector('main.main');
    var board = main && main.querySelector('.ordrar-board');
    if (!board) {
      return false;
    }
    var loadedQ = board.getAttribute('data-q') || '';
    var loadedChip = board.getAttribute('data-chip') || '';
    if (loadedChip !== 'wait' && loadedChip !== 'foran' && loadedChip !== 'besikt' && loadedChip !== 'boka') {
      loadedChip = '';
    }
    var q = '';
    var chip = '';
    try {
      var u = new URL(url, location.href);
      q = u.searchParams.get('q') || '';
      chip = u.searchParams.get('chip') || '';
    } catch (e) {
      return false;
    }
    if (chip !== 'wait' && chip !== 'foran' && chip !== 'besikt' && chip !== 'boka') {
      chip = '';
    }
    if (loadedQ !== '' && loadedQ !== q) {
      return false;
    }
    if (loadedChip !== '' && loadedChip !== chip) {
      return false;
    }
    return true;
  }

  document.addEventListener('click', function (event) {
    var el = eventElement(event);
    var a = el && el.closest('a[href]');
    /* Skapa kontakt är en knapp. Partial-byte får inte göra om klicket
       till en sidhämtning, inte ens om ett tidigare orderradstryck ligger kvar. */
    if (el && el.closest && el.closest('[data-js="kontakt-open"]')) {
      rowPress = null;
      return;
    }
    /* Innan go(). Fangstfasen kor fore sidans lyssnare. stopImmediate
       skulle staenga chip och Visa fler, sa de slapps igenom. */
    if (a && a.matches && a.matches('a.ordrar-filter, .ordrar-board a.crm-more')) {
      /* Klicket är filtret eller Visa fler, inte en missad orderrad.
         Trycket får inte ligga kvar och öppna ordern vid nästa klick. */
      rowPress = null;
      return;
    }
    var forced = takePressedRow(event);
    var rowEl = null;
    if (forced) {
      var rows = document.querySelectorAll('a.ordrar-row[href]');
      var i;
      for (i = 0; i < rows.length; i += 1) {
        if (rows[i].href === forced) {
          rowEl = rows[i];
          break;
        }
      }
      event.preventDefault();
      event.stopPropagation();
      event.stopImmediatePropagation();
      paintNow(forced, rowEl);
      go(forced, true);
      return;
    }
    if (formControlTarget(event)) {
      return;
    }
    if (!arm(event, a)) {
      return;
    }
    var dest = a.href;
    event.preventDefault();
    event.stopPropagation();
    event.stopImmediatePropagation();
    paintNow(dest, a);
    go(dest, true);
  }, true);

  /* Ordrar-sökrutan: inget tungt per tangent. Lokal filtrering, länkar och historik körs en gång när
     skrivandet pausat (180 ms). Serversökningen efter 350 ms; varje ny tangent avbryter en pågående. */
  var ordrarSearchTimer = 0;
  var ordrarLocalTimer = 0;
  var ordrarComposing = false;
  function ordrarSearchInput(t) {
    if (ordrarComposing) return;
    noteListQuery(String(t.value || ''));
    if (ordrarLocalTimer) window.clearTimeout(ordrarLocalTimer);
    if (ordrarSearchTimer) window.clearTimeout(ordrarSearchTimer);
    abortSearchFetches();
    ordrarLocalTimer = window.setTimeout(function () {
      ordrarLocalTimer = 0;
      var q = String(t.value || '');
      /* Ordrar med egen inline-filtrering (data-js-local) filtrerar själv. */
      if (t.getAttribute('data-js-local') !== '1') applyListQuery(document.querySelector('main.main'), q);
      commitListHistory(q, true);
    }, 180);
    ordrarSearchTimer = window.setTimeout(function () {
      ordrarSearchTimer = 0;
      var board = document.querySelector('.ordrar-board');
      if (!board || board.getAttribute('data-server-search') !== '1' || !isListUrl(location.href)) {
        return;
      }
      var want = String(t.value || '').trim();
      if (want === String(board.getAttribute('data-q') || '')) {
        return;
      }
      try {
        var u = new URL(location.href);
        if (want) {
          u.searchParams.set('q', want);
        } else {
          u.searchParams.delete('q');
        }
        u.searchParams.delete('n');
        u.searchParams.delete('ns');
        u.searchParams.delete('nk');
        /* Sökposten finns redan. En andra push lämnar den avkortade
           serversidan kvar när man tar ett steg tillbaka. */
        go(u.pathname + u.search + u.hash, false, { fresh: true });
      } catch (e) {}
    }, 350);
  }
  document.addEventListener('input', function (event) {
    var t = event.target;
    if (!t || !t.getAttribute || t.getAttribute('data-js') !== 'ordrar-search') {
      return;
    }
    ordrarSearchInput(t);
  }, true);
  document.addEventListener('compositionstart', function (event) {
    var t = event.target;
    if (t && t.getAttribute && t.getAttribute('data-js') === 'ordrar-search') ordrarComposing = true;
  }, true);
  document.addEventListener('compositionend', function (event) {
    var t = event.target;
    if (!t || !t.getAttribute || t.getAttribute('data-js') !== 'ordrar-search') return;
    ordrarComposing = false;
    ordrarSearchInput(t);
  }, true);

  window.addEventListener('popstate', function () {
    endWait();
    if (typeof window.flowReminderOpenPop === 'function' && window.flowReminderOpenPop()) {
      return;
    }
    /* Inkorgen ritar Tillbaka själv när dess skript lever.
       Annars hämtas partialen, utan att CSS och app.js laddas om. */
    if (isInbox(pageOf(location.href)) && window.flowIxNav) {
      return;
    }
    var backState = history.state;
    if (isListUrl(location.href) && backState && typeof backState.flowQ === 'string' && backState.flowQ && queryOf(location.href) !== backState.flowQ) {
      try {
        var backUrl = new URL(location.href);
        backUrl.searchParams.set('q', backState.flowQ);
        history.replaceState(backState, '', backUrl.pathname + backUrl.search + backUrl.hash);
      } catch (e) {}
      listQuery = backState.flowQ;
      listQueryTouched = true;
      window.flowListQuery = listQuery;
    }
    var main = document.querySelector('main.main');
    var keepList = !!(main && isListUrl(location.href) && main.querySelector('.ordrar-board') && !mainHasOrder(main));
    if (keepList && sameOrdrarScope(location.href) && ordrarBoardCanPaint(location.href)) {
      /* Chip och sok byter inte tavlans who/job. Sidan ritar om urvalet
         när raderna redan ligger i tavlan. Tomt q ska inte aterhamtas
         ur ett tidigare sok. */
      var poppedQ = queryOf(location.href);
      listQuery = poppedQ;
      listQueryTouched = true;
      window.flowListQuery = poppedQ;
      return;
    }
    if (isListUrl(location.href)) {
      var backQ = queryOf(location.href);
      listQuery = backQ;
      listQueryTouched = true;
      window.flowListQuery = backQ;
    }
    if (!keepList) {
      paintNow(location.href, null);
    }
    go(location.href, false, { fresh: true });
  });

  window.addEventListener('pageshow', function (event) {
    if (!event.persisted || isInbox(pageOf(location.href)) || urlOrderId(location.href)) {
      return;
    }
    go(location.href, false, { fresh: true });
  });

  document.addEventListener('mouseover', function (event) {
    if (formControlTarget(event)) {
      return;
    }
    var el = eventElement(event);
    var a = el && el.closest('a[href]');
    if (!a || a === hoverEl || !arm({ button: 0 }, a)) {
      return;
    }
    hoverEl = a;
    window.clearTimeout(hoverTimer);
    ensureStyles(pageStyleHrefs(a.href));
    hoverTimer = window.setTimeout(function () {
      prefetch(a.href);
    }, HOVER_MS);
  }, true);

  document.addEventListener('mouseout', function (event) {
    var el = eventElement(event);
    var a = el && el.closest('a[href]');
    if (!a || a !== hoverEl) {
      return;
    }
    var to = event.relatedTarget;
    if (to && a.contains(to)) {
      return;
    }
    window.clearTimeout(hoverTimer);
    hoverEl = null;
  }, true);

  document.addEventListener('touchstart', function (event) {
    rememberRow(event);
    notePrefetchActivity(event);
  }, { capture: true, passive: true });

  document.addEventListener('pointerdown', notePrefetchActivity, true);
  document.addEventListener('keydown', notePrefetchActivity, true);
  window.addEventListener('pagehide', function () {
    clickHidden = true;
  });
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') {
      clickHidden = true;
      cancelIdlePrefetch();
      if (window.flowBackground) {
        window.flowBackground.abort();
      }
      return;
    }
    lastActive = Date.now();
    scheduleIdlePrefetch();
  });
  window.addEventListener('load', function () {
    lastActive = Date.now();
    scheduleIdlePrefetch();
  });

  if (typeof window.fetch === 'function' && !window.fetch.__flowViewWrap) {
    var flowNativeFetch = window.fetch;
    var flowWrappedFetch = function (input, init) {
      var method = 'GET';
      if (init && init.method) {
        method = String(init.method);
      } else if (input && typeof input !== 'string' && input.method) {
        method = String(input.method);
      }
      method = method.toUpperCase();
      if (method === 'POST' || method === 'PUT' || method === 'PATCH' || method === 'DELETE') {
        invalidateViews();
      }
      return flowNativeFetch.apply(this, arguments);
    };
    flowWrappedFetch.__flowViewWrap = true;
    window.fetch = flowWrappedFetch;
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.querySelector) {
      return;
    }
    var action = form.querySelector('input[name="action"]');
    var method = String(form.method || 'get').toLowerCase();
    if ((action && action.value === 'logout') || method === 'post') {
      invalidateViews();
    }
    /* En gammal lista får inte behandlas som att skrivningen redan skett.
       Formuläret går till servern, som validerar. */
    var staleMain = document.querySelector('main.main');
    if (staleMain && staleMain.getAttribute('data-flow-stale') === '1' && staleMain.contains(form)) {
      form.setAttribute('data-flow-server', '1');
    }
  }, true);

  try {
    if (!history.state || !history.state.flowShell) {
      history.replaceState({ flowShell: 1 }, '', location.href);
    }
  } catch (e) {
    /* ignore */
  }
  prevNav = navKey(pageOf(location.href));
  if (main0 && !main0.getAttribute('data-flow-url')) {
    main0.setAttribute('data-flow-url', keyOf(location.href));
  }
  if (isListUrl(location.href)) {
    rememberVisibleList();
  } else if (!htmlIsSkeleton(main0.innerHTML)) {
    writeStore(keyOf(location.href), main0.innerHTML);
  }
  scheduleIdlePrefetch();
})();
