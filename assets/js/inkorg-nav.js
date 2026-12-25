/* Tillbaka från ett ärende. Listan finns kvar i DOM eller i cache.
   En avbruten hämtning får inte lämna flyglåset eller aria-busy kvar,
   och historik tillbaka får inte ladda om hela sidan (det avbryter listan). */
(function (root) {
  /* Tom scope är Allas, samma som flow_inkorg_list_scope. mina och egna är den inloggades. */
  function flowInkorgScopeKey(scope) {
    scope = String(scope || '').toLowerCase();
    return scope === 'egna' || scope === 'mina' ? 'egna' : 'allas';
  }

  function flowInkorgListKey(parts) {
    parts = parts || {};
    return [parts.box || '', parts.view || '', parts.typ || '', flowInkorgScopeKey(parts.scope), parts.q || '', parts.sida || '', parts.ko || '', parts.produkt || ''].join('\n');
  }

  function flowInkorgCountText(value) {
    if (typeof value === 'number' && isFinite(value)) { return String(Math.trunc(value)); }
    if (typeof value === 'string' && /^-?\d+$/.test(value.trim())) { return String(parseInt(value, 10)); }
    return null;
  }

  /* Klientens adresser har alltid scope men sällan ansvarig. Då tolkar servern det som Alla, inte sidans förval (#1205 #1206).
     Sidans Ansvarig sätts därför explicit på varje lista- och räknarhämtning. */
  function flowInkorgWithAnsvarig(url, pageAnsvarig) {
    if (!url || !url.searchParams || url.searchParams.has('ansvarig')) { return url; }
    var a = String(pageAnsvarig || '');
    if (a) { url.searchParams.set('ansvarig', a); }
    return url;
  }

  function flowInkorgListQuery(parts) {
    parts = parts || {};
    var q = new URLSearchParams();
    q.set('p', 'inkorg');
    if (parts.box) { q.set('box', parts.box); }
    if (parts.view) { q.set('view', parts.view); }
    q.set('scope', flowInkorgScopeKey(parts.scope));
    var text = String(parts.q || '').trim();
    if (text) { q.set('q', text); }
    if (parts.sida) { q.set('sida', String(parts.sida)); }
    return q.toString();
  }

  /* Scope-byte är en ny lista. Tillbaka-cachen får inte avslöja Egna
     och hoppa över hämtningen, även om nyckeln råkar träffa. */
  function flowInkorgScopeClickPlan(currentScope, nextScope) {
    var next = flowInkorgScopeKey(nextScope);
    var cur = flowInkorgScopeKey(currentScope);
    return {
      scope: next,
      changed: next !== cur,
      fetch: next !== cur,
      reveal: false,
      counts: next !== cur
    };
  }

  function flowInkorgLiveQuery(doc, locHref) {
    var cur;
    try { cur = new URL(String(locHref || ''), 'http://local/index.php'); } catch (e) { cur = new URL('http://local/index.php'); }
    var view = '';
    var box = cur.searchParams.get('box') || '';
    var q = cur.searchParams.get('q') || '';
    var scope = cur.searchParams.get('scope') || '';
    if (doc && doc.getElementById) {
      var ix = doc.getElementById('ix');
      if (ix && ix.getAttribute) {
        view = ix.getAttribute('data-ix-view') || '';
        if (!box) { box = ix.getAttribute('data-ix-box') || ''; }
      }
    }
    if (!view) { view = cur.searchParams.get('view') || ''; }
    if (doc && doc.querySelector) {
      var form = doc.querySelector('#ix-list form.ix-lhead');
      if (form && form.querySelector) {
        var vEl = form.querySelector('input[name=view]');
        var bEl = form.querySelector('input[name=box]');
        var qEl = form.querySelector('input[name=q]');
        if (!view && vEl && vEl.value) { view = String(vEl.value); }
        if (!box && bEl && bEl.value) { box = String(bEl.value); }
        if (qEl && String(qEl.value || '').trim() !== '') { q = String(qEl.value || '').trim(); }
        var sEl = form.querySelector('input[name=scope]');
        if (!scope && sEl && sEl.value) { scope = String(sEl.value); }
      }
    }
    return { view: view, box: box, q: q, scope: scope };
  }

  function flowInkorgScopeHref(base, scope) {
    var params = new URLSearchParams();
    var path = 'index.php';
    if (typeof base === 'string') {
      var raw = base;
      var qat = raw.indexOf('?');
      if (qat >= 0) {
        path = raw.slice(0, qat) || path;
        raw = raw.slice(qat + 1);
      } else if (raw.indexOf('=') < 0) {
        path = raw || path;
        raw = '';
      }
      params = new URLSearchParams(raw);
    } else if (base) {
      if (base.box) { params.set('box', String(base.box)); }
      if (base.view) { params.set('view', String(base.view)); }
      var text = String(base.q || '').trim();
      if (text) { params.set('q', text); }
    }
    params.set('p', 'inkorg');
    params.set('scope', flowInkorgScopeKey(scope));
    params.delete('id');
    params.delete('ix_open');
    params.delete('ix_part');
    params.delete('sida');
    return path + '?' + params.toString();
  }

  function flowInkorgMenuPlan(state, event) {
    state = state || {};
    event = event || {};
    var open = { more: !!state.more, gear: !!state.gear };
    var kind = String(event.kind || '');
    if (kind === 'escape' || kind === 'outside' || kind === 'view' || kind === 'selection' || kind === 'focusout') {
      return { more: false, gear: false };
    }
    if (kind === 'inside' || kind === 'focusin') {
      return open;
    }
    if (kind === 'toggle' && event.open) {
      var which = event.which === 'gear' ? 'gear' : 'more';
      open.more = which === 'more';
      open.gear = which === 'gear';
      return open;
    }
    if (kind === 'toggle') {
      var shut = event.which === 'gear' ? 'gear' : 'more';
      open[shut] = false;
      return open;
    }
    return open;
  }

  function flowInkorgSearchStill(asked, live) {
    return String(asked || '') === String(live || '');
  }

  /* Sök-URL. q följer med även vid Enter, och vyn nollställs inte till Inkorg. */
  function flowInkorgSearchHref(base, parts) {
    parts = parts || {};
    var href = flowInkorgScopeHref(base, parts.scope);
    var params = new URLSearchParams(href.slice(href.indexOf('?') + 1));
    var path = href.slice(0, href.indexOf('?'));
    if (parts.view) { params.set('view', String(parts.view)); }
    if (parts.box) { params.set('box', String(parts.box)); }
    var text = String(parts.q == null ? (params.get('q') || '') : parts.q).trim();
    if (text) { params.set('q', text); } else { params.delete('q'); }
    params.delete('id');
    params.delete('sida');
    params.delete('ix_part');
    return path + '?' + params.toString();
  }

  function flowInkorgScopeTarget(node) {
    var el = node;
    if (el && el.nodeType === 3) { el = el.parentNode; }
    if (!el || !el.closest) { return null; }
    return el.closest('a[data-ix-scope]');
  }

  function flowInkorgBindScopeClicks(handler) {
    if (typeof handler !== 'function') { return false; }
    if (root.__flowIxScopeClicks) { return true; }
    var doc = root.document;
    if (!doc || !doc.addEventListener) { return false; }
    root.__flowIxScopeClicks = true;
    doc.addEventListener('click', function (ev) {
      if (ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) { return; }
      var a = flowInkorgScopeTarget(ev.target);
      if (!a) { return; }
      var nextScope = flowInkorgScopeKey(a.getAttribute('data-ix-scope') || '');
      var locHref = root.location && root.location.href ? root.location.href : 'http://local/index.php';
      var live = flowInkorgLiveQuery(root.document, locHref);
      var anchorHref = a.href || a.getAttribute('href') || locHref;
      var anchor;
      try { anchor = new URL(anchorHref, locHref); } catch (e) { return; }
      if (!live.view) { live.view = anchor.searchParams.get('view') || ''; }
      if (!live.box) { live.box = anchor.searchParams.get('box') || ''; }
      if (!live.q) { live.q = anchor.searchParams.get('q') || ''; }
      var built = flowInkorgScopeHref(flowInkorgSearchHref(locHref, live), nextScope);
      var next;
      try { next = new URL(built, locHref); } catch (e2) { return; }
      var plan = flowInkorgScopeClickPlan(live.scope, nextScope);
      ev.preventDefault();
      if (ev.stopPropagation) { ev.stopPropagation(); }
      if (!plan.fetch) { return; }
      handler({
        scope: plan.scope,
        counts: plan.counts,
        href: next.pathname + '?' + next.searchParams.toString(),
        url: next
      });
    }, true);
    return true;
  }

  function flowInkorgSearchTarget(node) {
    var el = node;
    if (el && el.nodeType === 3) { el = el.parentNode; }
    if (!el || !el.closest) { return null; }
    return el.closest('#ix-list form.ix-lhead, form.ix-nd-search');
  }

  function flowInkorgBindSearch(handler) {
    if (typeof handler !== 'function') { return false; }
    if (root.__flowIxSearchBound) { return true; }
    var doc = root.document;
    if (!doc || !doc.addEventListener) { return false; }
    root.__flowIxSearchBound = true;
    var lastAt = 0;
    function run(form, ev) {
      var now = Date.now();
      if (now - lastAt < 50) {
        if (ev) {
          ev.preventDefault();
          if (ev.stopPropagation) { ev.stopPropagation(); }
        }
        return;
      }
      lastAt = now;
      if (!form) { return; }
      var locHref = root.location && root.location.href ? root.location.href : 'http://local/index.php';
      var live = flowInkorgLiveQuery(doc, locHref);
      var qEl = form.querySelector ? form.querySelector('input[name=q]') : null;
      live.q = qEl ? String(qEl.value || '').trim() : live.q;
      var vEl = form.querySelector ? form.querySelector('input[name=view]') : null;
      var bEl = form.querySelector ? form.querySelector('input[name=box]') : null;
      var sEl = form.querySelector ? form.querySelector('input[name=scope]') : null;
      var ix = doc.getElementById ? doc.getElementById('ix') : null;
      var attrView = ix && ix.getAttribute ? (ix.getAttribute('data-ix-view') || '') : '';
      if (attrView) { live.view = attrView; }
      else if (!live.view && vEl && vEl.value) { live.view = String(vEl.value); }
      if (!live.box && bEl && bEl.value) { live.box = String(bEl.value); }
      if (sEl && sEl.value) { live.scope = String(sEl.value); }
      var built = flowInkorgSearchHref(locHref, live);
      var next;
      try { next = new URL(built, locHref); } catch (e) { return; }
      if (ev) {
        ev.preventDefault();
        if (ev.stopPropagation) { ev.stopPropagation(); }
      }
      handler({
        href: next.pathname + '?' + next.searchParams.toString(),
        url: next,
        q: live.q,
        view: live.view
      });
    }
    doc.addEventListener('submit', function (ev) {
      var form = flowInkorgSearchTarget(ev.target);
      if (!form) { return; }
      run(form, ev);
    }, true);
    doc.addEventListener('search', function (ev) {
      var t = ev && ev.target;
      if (!t || !t.closest || String(t.value || '').trim() !== '') { return; }
      var form = t.closest('#ix-list form.ix-lhead, form.ix-nd-search');
      if (!form) { return; }
      run(form, ev);
    }, true);
    doc.addEventListener('keydown', function (ev) {
      if (!ev || ev.key !== 'Enter' || ev.metaKey || ev.ctrlKey || ev.altKey) { return; }
      var t = ev.target;
      if (t && t.nodeType === 3) { t = t.parentNode; }
      if (!t || !t.closest) { return; }
      var input = t.closest('#ix-list form.ix-lhead input[name=q], form.ix-nd-search input[name=q]');
      if (!input) { return; }
      var form = input.closest ? input.closest('form') : null;
      run(form || flowInkorgSearchTarget(input), ev);
    }, true);
    return true;
  }

  /* Adressen väljer bolag med ?box, annars ?co. Tom sträng om inget av dem är ett känt bolag. */
  function flowInkorgAddressBox(search) {
    var box = '';
    var co = '';
    try {
      box = String((search && search.get && search.get('box')) || '');
      co = String((search && search.get && search.get('co')) || '');
    } catch (e) {}
    var pick = box || co;
    return pick === 'branch' || pick === 'hq' ? pick : '';
  }

  function flowInkorgCompanyHref(href) {
    var url = new URL(String(href || ''), 'http://local/index.php');
    url.searchParams.set('p', 'inkorg');
    var box = url.searchParams.get('box') || url.searchParams.get('co') || '';
    if (box) {
      url.searchParams.set('box', box);
      url.searchParams.set('co', box);
    }
    url.searchParams.set('view', 'v-inkorg');
    ['id', 'ix_open', 'ix_part', 'sida', 'q', 'typ'].forEach(function (key) { url.searchParams.delete(key); });
    return url.pathname + '?' + url.searchParams.toString();
  }

  /* Bolagsbyte skriver URL:en direkt och börjar i Inkorg.
     Historik hämtas även när adressen redan säger v-historik men listan visar något annat.
     Tillbaka från ett ärende får fortfarande avslöja cachen. */
  function flowInkorgClickPlan(input) {
    input = input || {};
    if (input.company === true) {
      return { ignore: false, kind: 'page', fetch: false, reveal: false, pushFirst: false, navigate: true };
    }
    var nextView = String(input.nextView || '');
    var shownView = String(input.shownView || '');
    var viewChanged = nextView !== '' && nextView !== shownView;
    var company = input.company === true || input.boxChanged === true;
    if (input.sameUrl === true && !viewChanged && !company) {
      return { ignore: true, kind: '', fetch: false, reveal: false, pushFirst: false };
    }
    var kind = 'list';
    if (company) { kind = 'app'; }
    else if (input.nextId && input.nextId !== input.curId) { kind = 'thread'; }
    else if (!input.nextId && (input.curId || viewChanged || input.scopeChanged || input.qChanged || input.pageChanged || input.koChanged || input.produktChanged)) { kind = 'list'; }
    else if (!viewChanged) {
      return { ignore: true, kind: '', fetch: false, reveal: false, pushFirst: false };
    }
    var reveal = kind === 'list' && !input.nextId && !viewChanged && !company && !input.pageChanged && !input.qChanged;
    return {
      ignore: false,
      kind: kind,
      fetch: !reveal,
      reveal: reveal,
      pushFirst: kind === 'app' || (kind === 'list' && (viewChanged || !!input.qChanged))
    };
  }

  /* Bolagsbyte hämtar listan och räknarna för boxen i adressen, sida vid sida. */
  function flowInkorgSwitchFetch(plan) {
    var on = !!(plan && plan.ignore !== true && plan.kind === 'app');
    return { list: on, counts: on };
  }

  function flowInkorgCountCacheKey(box, scope) {
    return String(box || '') + '\n' + flowInkorgScopeKey(scope);
  }

  /* Cachade tal för just den här boxen. En annan box får inte lånas. */
  function flowInkorgCachedCounts(cache, box, scope) {
    cache = cache || {};
    var hit = cache[flowInkorgCountCacheKey(box, scope)];
    if (!hit || String(hit.box || '') !== String(box || '') || !flowInkorgCountsHaveNumbers(hit.counts)) {
      return null;
    }
    return { box: String(box || ''), counts: hit.counts, unread: typeof hit.unread === 'number' ? hit.unread : -1 };
  }

  function flowInkorgCountsHaveNumbers(counts) {
    if (!counts || typeof counts !== 'object') { return false; }
    var keys = Object.keys(counts);
    for (var i = 0; i < keys.length; i++) {
      if (flowInkorgCountText(counts[keys[i]]) !== null) { return true; }
    }
    return false;
  }

  /* Alla-noll-tal som servern inte bekräftat (counts_fresh 0) är en miss, inte sanning, när listan har rader. */
  function flowInkorgZeroUnverified(counts, fresh, total) {
    if (fresh !== 0 || !(total > 0) || !flowInkorgCountsHaveNumbers(counts)) { return false; }
    return Object.keys(counts).every(function (k) { return flowInkorgCountText(counts[k]) === null || Number(counts[k]) === 0; });
  }

  function flowInkorgShownRange(shown, total) {
    shown = typeof shown === 'number' && isFinite(shown) ? Math.max(0, Math.trunc(shown)) : 0;
    total = typeof total === 'number' && isFinite(total) ? Math.max(0, Math.trunc(total)) : shown;
    if (total < shown) { total = shown; }
    if (total > shown) { return 'visar ' + shown + ' av ' + total; }
    return String(shown);
  }

  function flowInkorgMorePlan(page, pages) {
    page = Math.max(1, parseInt(page, 10) || 1);
    pages = Math.max(1, parseInt(pages, 10) || 1);
    if (page >= pages) { return { more: false, sida: page }; }
    return { more: true, sida: page + 1 };
  }

  function flowInkorgResponseLive(askedBox, responseBox, locationBox) {
    var asked = String(askedBox || '');
    var response = String(responseBox || '');
    var location = String(locationBox || '');
    var want = asked || location;
    if (want && response && want !== response) { return false; }
    if (asked && location && asked !== location) { return false; }
    return true;
  }

  /* Rubrik och Help Scout-raden följer bolaget i adressen, inte den förra listan. */
  function flowInkorgCompanyShell(box) {
    box = String(box || '');
    if (box === 'branch') {
      return { box: 'branch', eyebrow: 'Filial', banner: true };
    }
    if (box === 'hq') {
      return { box: 'hq', eyebrow: 'Huvudkontor', banner: false };
    }
    return { box: box, eyebrow: '', banner: false };
  }

  function flowInkorgCountsUrl(href) {
    var url = new URL(String(href || ''), 'http://local/index.php');
    url.searchParams.set('p', 'inkorg');
    url.searchParams.set('ix_part', 'counts');
    url.searchParams.delete('id');
    url.searchParams.delete('ix_open');
    return url.pathname + '?' + url.searchParams.toString();
  }

  /* Bolagsbyte hämtar ix_part=counts direkt. Ett sent svar för förra bolaget målas inte.
     En ny tick för samma bolag, eller en DOM-ruta som ännu visar förra bolaget, får inte slänga svaret. */
  function flowInkorgCountsDecision(pending, now, payload) {
    pending = pending || {};
    now = now || {};
    payload = payload || {};
    var asked = String(pending.box || '');
    var loc = String(now.locationBox || '');
    var dom = String(now.domBox || '');
    var answered = String(payload.box || '');
    var samePlace = asked !== '' && asked === loc && (answered === '' || answered === asked);
    if ((pending.gen || 0) !== (now.gen || 0) && !samePlace) {
      return { paint: false, hold: false, retry: false, reason: 'old' };
    }
    if (asked && loc && asked !== loc) {
      return { paint: false, hold: false, retry: false, reason: 'location' };
    }
    if (asked && answered && asked !== answered) {
      return { paint: false, hold: false, retry: false, reason: 'answer' };
    }
    if (payload.busy) {
      return { paint: false, hold: false, retry: (pending.left || 0) > 0, reason: 'busy' };
    }
    if (!flowInkorgCountsHaveNumbers(payload.counts)) {
      return { paint: false, hold: false, retry: !payload.fresh && (pending.left || 0) > 0, reason: 'fresh' };
    }
    if (!payload.fresh) {
      return { paint: true, hold: false, retry: (pending.left || 0) > 0, reason: 'stale' };
    }
    if (asked && dom && asked !== dom && !samePlace) {
      return { paint: false, hold: true, retry: false, reason: 'dom' };
    }
    return { paint: true, hold: false, retry: false, reason: 'ok' };
  }

  function flowInkorgCompanyCounts(plan) {
    return !!(plan && plan.ignore !== true && plan.kind === 'app');
  }

  function flowInkorgBackPlan(input) {
    input = input || {};
    var hasId = input.hasId === true;
    var reveal = !hasId && (input.sameFilters === true || input.hasCache === true);
    return {
      reveal: reveal,
      fetch: !hasId && !reveal,
      release: true,
      stopReload: input.inbox !== false,
      clearBusy: true
    };
  }

  function flowInkorgPaintId(urlId, payloadId) {
    var id = urlId || payloadId || '';
    return id === 'undefined' ? '' : String(id);
  }

  /* Tråden i adressen. id och scope följer med som de står, även scope=alla. */
  function flowInkorgThreadDiagCode(raw) {
    var code = String(raw || '').toLowerCase().replace(/[^a-z0-9_]/g, '').slice(0, 32);
    if (code === 'timeout' || code === 'busy' || code === 'empty' || code === 'status' || code === 'payload' || code === 'ix_render' || code === 'ix_open') {
      return code;
    }
    return '';
  }

  /* Felrutan när ix_part=thread svarar busy/tomt. Texten och koden ligger i den här filen, som sidan laddar. */
  function flowInkorgThreadFailHtml(code) {
    code = flowInkorgThreadDiagCode(code);
    var diag = code ? '<p class="ix-diag" style="color:#6b7280;font-size:12px;margin:4px 0 0">' + code + '</p>' : '';
    return '<div class="ix-cmain"><p class="empty">Ärendet kunde inte öppnas.</p>' + diag + '<p class="ix-empty-hint"><button type="button" class="ix-btn" data-ix-retry>Försök igen</button></p></div>';
  }

  function flowInkorgThreadFailCode(err) {
    err = err || {};
    var raw = err.diag || (err.timeout ? 'timeout' : (err.busy ? 'busy' : 'payload'));
    return flowInkorgThreadDiagCode(raw) || 'payload';
  }

  /* Högst två omförsök, eller 10 s från första försöket. Sedan visas felrutan. */
  function flowInkorgThreadBusyPlan(seen, elapsedMs) {
    seen = seen | 0;
    elapsedMs = elapsedMs | 0;
    var retry = seen < 3 && elapsedMs < 10000;
    return { retry: retry, fail: !retry };
  }

  /* Kortets ix_rev är bara en ledtråd. HTML i svaret ritas även om revisionen skiljer. */
  function flowInkorgThreadRevDecision(cardRev, payload) {
    payload = payload || {};
    var html = typeof payload.html === 'string' ? payload.html : '';
    var diag = flowInkorgThreadDiagCode(payload.diag);
    if (payload.busy && !String(html).trim()) {
      return { paint: false, busy: true, reason: 'busy', diag: 'busy' };
    }
    if (payload.ok === false || !String(html).trim()) {
      return { paint: false, busy: false, reason: 'empty', diag: diag || 'empty' };
    }
    return { paint: true, busy: false, reason: String(cardRev || '') !== String(payload.rev || '') ? 'rev' : 'ok', diag: '' };
  }

  /* Förhämtningens read_on_open är alltid falskt. Cachen får inte behålla den,
     annars målar ett klick den olästa raden utan att posta inkorg.read. */
  function flowInkorgCachePrefetch(payload) {
    var src = payload && typeof payload === 'object' ? payload : {};
    var out = {};
    Object.keys(src).forEach(function (key) {
      if (key !== 'read_on_open') { out[key] = src[key]; }
    });
    out.prefetched = true;
    return out;
  }

  /* Riktig öppning. read_on_open från ett vanligt svar vinner.
     En cachad förhämtning av ett oläst ärende postar inkorg.read utan ny trådhämtning.
     Help Scout-import har mark_read false och förblir oläst. */
  function flowInkorgOpenReadPlan(payload, cardUnread) {
    var row = payload && typeof payload === 'object' ? payload : {};
    if (row.read_on_open === true) {
      return { send: true, refetch: false };
    }
    if (row.read_on_open === false) {
      return { send: false, refetch: false };
    }
    var unread = cardUnread === true || cardUnread === 1 || cardUnread === '1';
    if (row.prefetched === true && unread && row.mark_read !== false) {
      return { send: true, refetch: false };
    }
    return { send: false, refetch: false };
  }

  function flowInkorgThreadRequest(href) {
    var url;
    try {
      url = new URL(String(href || ''), 'http://local/index.php');
    } catch (e) {
      return null;
    }
    if ((url.searchParams.get('p') || '') !== 'inkorg') {
      return null;
    }
    var id = url.searchParams.get('id') || '';
    if (!id) {
      return null;
    }
    url.searchParams.set('ix_part', 'thread');
    url.searchParams.set('ix_open', id);
    return {
      id: id,
      scope: url.searchParams.get('scope') || '',
      box: url.searchParams.get('box') || '',
      search: url.searchParams.toString()
    };
  }

  /* Svarsrutan: texten ligger i sessionStorage per tråd-id, utan kunddata i nyckeln. */
  var REPLY_DRAFT_PREFIX = 'flow-ix-reply:';
  var REPLY_DRAFT_SENT = 'flow-ix-reply-sent';

  function flowInkorgReplyDraftId(raw) {
    raw = String(raw == null ? '' : raw);
    if (raw.indexOf('@') !== -1 || raw.indexOf(' ') !== -1) {
      return '';
    }
    return /^[A-Za-z0-9._-]{1,80}$/.test(raw) ? raw : '';
  }

  function flowInkorgReplyDraftKey(threadId) {
    var id = flowInkorgReplyDraftId(threadId);
    return id ? REPLY_DRAFT_PREFIX + id : '';
  }

  function flowInkorgReplyDraftRead(storage, threadId) {
    var key = flowInkorgReplyDraftKey(threadId);
    if (!key || !storage || !storage.getItem) {
      return '';
    }
    try {
      var value = storage.getItem(key);
      return typeof value === 'string' ? value : '';
    } catch (e) {
      return '';
    }
  }

  function flowInkorgReplyDraftWrite(storage, threadId, text) {
    var key = flowInkorgReplyDraftKey(threadId);
    if (!key || !storage) {
      return false;
    }
    try {
      text = String(text == null ? '' : text);
      if (text === '') {
        if (storage.removeItem) {
          storage.removeItem(key);
        }
      } else if (storage.setItem) {
        storage.setItem(key, text);
      } else {
        return false;
      }
      return true;
    } catch (e) {
      return false;
    }
  }

  function flowInkorgReplyDraftClear(storage, threadId) {
    return flowInkorgReplyDraftWrite(storage, threadId, '');
  }

  var REPLY_TOAST_KEY = 'flow-ix-reply-toast';

  function flowInkorgReplySentNotice(row, fallbackTo) {
    row = row && typeof row === 'object' ? row : {};
    if (row.already_sent === true || row.already_sent === 1 || row.via === 'duplicate') {
      return 'Redan skickat';
    }
    var notice = typeof row.notice === 'string' ? row.notice : '';
    if (notice.indexOf('Skickat till ') === 0 || notice === 'Redan skickat') {
      return notice;
    }
    var to = String(row.to || fallbackTo || '').trim();
    if (to === '—' || to === '-') {
      to = '';
    }
    var msg = 'Skickat till ' + (to !== '' ? to : 'mottagaren');
    if (row.was_closed === true || row.was_closed === 1) {
      msg += '. Ärendet var stängt';
    }
    return msg;
  }

  function flowInkorgReplyComposerClear(form, storage) {
    if (!form || !form.querySelector) {
      return { cleared: false, id: '' };
    }
    var threadEl = form.querySelector('input[name=thread]');
    var id = threadEl ? flowInkorgReplyDraftId(threadEl.value) : '';
    var ta = form.querySelector('textarea[name=body]') || form.querySelector('textarea');
    if (ta) {
      ta.value = '';
    }
    var cc = form.querySelector('input[name=cc]');
    if (cc) {
      cc.value = '';
      cc.hidden = true;
    }
    var files = form.querySelector('input[type=file]');
    if (files) {
      files.value = '';
    }
    var replace = form.querySelector('[data-replace]');
    if (replace) {
      replace.value = '';
    }
    if (id) {
      flowInkorgReplyDraftClear(storage, id);
    }
    return { cleared: true, id: id };
  }

  function flowInkorgReplyToastSave(storage, message) {
    message = String(message == null ? '' : message);
    if (message === '' || !storage || !storage.setItem) {
      return false;
    }
    try {
      storage.setItem(REPLY_TOAST_KEY, message);
      return true;
    } catch (e) {
      return false;
    }
  }

  function flowInkorgReplyToastTake(storage) {
    if (!storage || !storage.getItem) {
      return '';
    }
    try {
      var value = storage.getItem(REPLY_TOAST_KEY);
      if (storage.removeItem) {
        storage.removeItem(REPLY_TOAST_KEY);
      }
      return typeof value === 'string' ? value : '';
    } catch (e) {
      return '';
    }
  }

  function flowInkorgReplyDraftRestore(current, saved) {
    current = String(current == null ? '' : current);
    saved = String(saved == null ? '' : saved);
    return current === '' ? saved : current;
  }

  function flowInkorgReplyDraftFlashClears(flash) {
    flash = String(flash == null ? '' : flash);
    return flash.indexOf('Skickat') === 0
      || flash.indexOf('Utkast sparat') === 0
      || flash.indexOf('Anteckning sparad') === 0;
  }

  function flowInkorgReplyDraftMarkSent(storage, threadId) {
    var id = flowInkorgReplyDraftId(threadId);
    if (!id || !storage || !storage.setItem) {
      return false;
    }
    try {
      storage.setItem(REPLY_DRAFT_SENT, id);
      return true;
    } catch (e) {
      return false;
    }
  }

  function flowInkorgReplyDraftApplyFlash(storage, flash) {
    if (!flowInkorgReplyDraftFlashClears(flash) || !storage) {
      return '';
    }
    var id = '';
    try {
      id = flowInkorgReplyDraftId(storage.getItem ? storage.getItem(REPLY_DRAFT_SENT) : '');
    } catch (e) {
      return '';
    }
    if (!id) {
      return '';
    }
    flowInkorgReplyDraftClear(storage, id);
    try {
      if (storage.removeItem) {
        storage.removeItem(REPLY_DRAFT_SENT);
      }
    } catch (e) {}
    return id;
  }

  function flowInkorgBindReplyDraft(form, storage) {
    if (!form || !form.querySelector) {
      return { bound: false, id: '', restored: '' };
    }
    var threadEl = form.querySelector('input[name=thread]');
    var ta = form.querySelector('textarea[name=body]') || form.querySelector('textarea');
    var id = threadEl ? flowInkorgReplyDraftId(threadEl.value) : '';
    if (!id || !ta) {
      return { bound: false, id: id, restored: '' };
    }
    var saved = flowInkorgReplyDraftRead(storage, id);
    var next = flowInkorgReplyDraftRestore(ta.value, saved);
    if (next !== String(ta.value || '')) {
      ta.value = next;
    }
    if (!ta._flowReplyDraft) {
      ta._flowReplyDraft = true;
      ta.addEventListener('input', function () {
        flowInkorgReplyDraftWrite(storage, id, ta.value);
      });
    }
    if (!form._flowReplyDraftSent) {
      form._flowReplyDraftSent = true;
      form.addEventListener('submit', function (ev) {
        if (ev && ev.defaultPrevented) {
          return;
        }
        flowInkorgReplyDraftMarkSent(storage, id);
      });
    }
    return { bound: true, id: id, restored: next };
  }

  /* Skrivbord ≥1024: behåll listans scroll och sidans scroll. Trådrutan börjar överst. */
  function flowInkorgDeskWide(width) {
    return typeof width === 'number' && isFinite(width) && width >= 1024;
  }

  function flowInkorgDeskScrollPlan(width, listTop, pageY) {
    if (!flowInkorgDeskWide(width)) {
      return { desktop: false, listTop: 0, pageY: 0, convTop: null };
    }
    listTop = typeof listTop === 'number' && isFinite(listTop) ? listTop : 0;
    pageY = typeof pageY === 'number' && isFinite(pageY) ? pageY : 0;
    return {
      desktop: true,
      listTop: listTop < 0 ? 0 : listTop,
      pageY: pageY < 0 ? 0 : pageY,
      convTop: 0
    };
  }

  function flowInkorgNavCreate() {
    return { epoch: 0, flight: 0, busy: false, open: false };
  }

  function flowInkorgNavBump(state) {
    state.epoch += 1;
    state.flight = 0;
    state.busy = false;
    return state.epoch;
  }

  function flowInkorgNavStart(state) {
    if (state.flight >= 1) {
      return false;
    }
    state.flight = 1;
    state.busy = true;
    return state.epoch;
  }

  function flowInkorgNavFinish(state, epoch) {
    if (epoch !== state.epoch) {
      return false;
    }
    state.flight = 0;
    state.busy = false;
    return true;
  }

  function flowInkorgNavBack(state, plan) {
    var epoch = state.epoch;
    if (plan && plan.release) {
      epoch = flowInkorgNavBump(state);
    }
    if (plan && plan.clearBusy) {
      state.busy = false;
    }
    if (plan && plan.reveal) {
      state.open = false;
      state.busy = false;
    }
    return {
      epoch: epoch,
      revealed: !!(plan && plan.reveal),
      fetch: !!(plan && plan.fetch),
      stopReload: !!(plan && plan.stopReload)
    };
  }

  var api = {
    flowInkorgScopeKey: flowInkorgScopeKey,
    flowInkorgListKey: flowInkorgListKey,
    flowInkorgCountText: flowInkorgCountText,
    flowInkorgListQuery: flowInkorgListQuery,
    flowInkorgWithAnsvarig: flowInkorgWithAnsvarig,
    flowInkorgScopeClickPlan: flowInkorgScopeClickPlan,
    flowInkorgScopeHref: flowInkorgScopeHref,
    flowInkorgLiveQuery: flowInkorgLiveQuery,
    flowInkorgMenuPlan: flowInkorgMenuPlan,
    flowInkorgSearchStill: flowInkorgSearchStill,
    flowInkorgSearchHref: flowInkorgSearchHref,
    flowInkorgScopeTarget: flowInkorgScopeTarget,
    flowInkorgBindScopeClicks: flowInkorgBindScopeClicks,
    flowInkorgBindSearch: flowInkorgBindSearch,
    flowInkorgAddressBox: flowInkorgAddressBox,
    flowInkorgCompanyHref: flowInkorgCompanyHref,
    flowInkorgCompanyShell: flowInkorgCompanyShell,
    flowInkorgClickPlan: flowInkorgClickPlan,
    flowInkorgResponseLive: flowInkorgResponseLive,
    flowInkorgCountsUrl: flowInkorgCountsUrl,
    flowInkorgCountsDecision: flowInkorgCountsDecision,
    flowInkorgZeroUnverified: flowInkorgZeroUnverified,
    flowInkorgCompanyCounts: flowInkorgCompanyCounts,
    flowInkorgSwitchFetch: flowInkorgSwitchFetch,
    flowInkorgCountCacheKey: flowInkorgCountCacheKey,
    flowInkorgCachedCounts: flowInkorgCachedCounts,
    flowInkorgCountsHaveNumbers: flowInkorgCountsHaveNumbers,
    flowInkorgShownRange: flowInkorgShownRange,
    flowInkorgMorePlan: flowInkorgMorePlan,
    flowInkorgBackPlan: flowInkorgBackPlan,
    flowInkorgPaintId: flowInkorgPaintId,
    flowInkorgThreadDiagCode: flowInkorgThreadDiagCode,
    flowInkorgThreadFailHtml: flowInkorgThreadFailHtml,
    flowInkorgThreadFailCode: flowInkorgThreadFailCode,
    flowInkorgThreadBusyPlan: flowInkorgThreadBusyPlan,
    flowInkorgThreadRevDecision: flowInkorgThreadRevDecision,
    flowInkorgCachePrefetch: flowInkorgCachePrefetch,
    flowInkorgOpenReadPlan: flowInkorgOpenReadPlan,
    flowInkorgThreadRequest: flowInkorgThreadRequest,
    flowInkorgDeskWide: flowInkorgDeskWide,
    flowInkorgDeskScrollPlan: flowInkorgDeskScrollPlan,
    flowInkorgNavCreate: flowInkorgNavCreate,
    flowInkorgNavBump: flowInkorgNavBump,
    flowInkorgNavStart: flowInkorgNavStart,
    flowInkorgNavFinish: flowInkorgNavFinish,
    flowInkorgNavBack: flowInkorgNavBack,
    flowInkorgReplyDraftId: flowInkorgReplyDraftId,
    flowInkorgReplyDraftKey: flowInkorgReplyDraftKey,
    flowInkorgReplyDraftRead: flowInkorgReplyDraftRead,
    flowInkorgReplyDraftWrite: flowInkorgReplyDraftWrite,
    flowInkorgReplyDraftClear: flowInkorgReplyDraftClear,
    flowInkorgReplySentNotice: flowInkorgReplySentNotice,
    flowInkorgReplyComposerClear: flowInkorgReplyComposerClear,
    flowInkorgReplyToastSave: flowInkorgReplyToastSave,
    flowInkorgReplyToastTake: flowInkorgReplyToastTake,
    flowInkorgReplyDraftRestore: flowInkorgReplyDraftRestore,
    flowInkorgReplyDraftFlashClears: flowInkorgReplyDraftFlashClears,
    flowInkorgReplyDraftMarkSent: flowInkorgReplyDraftMarkSent,
    flowInkorgReplyDraftApplyFlash: flowInkorgReplyDraftApplyFlash,
    flowInkorgBindReplyDraft: flowInkorgBindReplyDraft
  };
  Object.keys(api).forEach(function (name) {
    root[name] = api[name];
  });
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = api;
  }
})(typeof window !== 'undefined' ? window : globalThis);
