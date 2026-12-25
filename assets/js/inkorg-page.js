(function () {
  // Kundtexter: bara när ix-list är märkt data-copy-core (tenant ≥ 2). Flow får gamla texten.
  function ixCopy(old, core) { var l = document.getElementById('ix-list'); return l && l.dataset.copyCore ? core : old; }
  try {
    if (window.flowInkorgReplyDraftApplyFlash) {
      window.flowInkorgReplyDraftApplyFlash(sessionStorage, new URLSearchParams(location.search).get('flash') || '');
    }
  } catch (e) {}
  function showNote(msg) {
    var toast = document.getElementById('ix-toast');
    if (!toast) { return; }
    var text = toast.querySelector('[data-toast-text]');
    if (text) { text.textContent = msg; }
    toast.hidden = false;
    clearTimeout(toast._t);
    toast._t = setTimeout(function () { toast.hidden = true; }, 4000);
  }
  function showSent(msg) {
    var toast = document.getElementById('ix-sent-toast');
    if (!toast) { showNote(msg); return; }
    var text = toast.querySelector('[data-sent-text]');
    if (text) { text.textContent = msg; }
    toast.hidden = false;
    clearTimeout(toast._t);
    toast._t = setTimeout(function () { toast.hidden = true; }, 7000);
  }
  try {
    if (window.flowInkorgReplyToastTake) {
      var pendingSent = window.flowInkorgReplyToastTake(sessionStorage);
      if (pendingSent) { showSent(pendingSent); }
    }
  } catch (e) {}
  function learnToast(out, row) {
    showNote(ixCopy('Sparat – Grok lär sig av detta', 'Sparat. Automatiken lär sig av detta.'));
    if (out) { out.textContent = ''; }
  }
  function closeMenus(except) {
    document.querySelectorAll('#ix-conv .ix-menu').forEach(function (m) { if (m !== except) { m.hidden = true; } });
    if (!except) { ixMenuUnlift(); }
  }
  /*
   * Dator (från 1024 px): menyerna i mittenpanelen (status, Tilldelad, ⋯ och pilen vid
   * Skicka) ligger i föräldrar med overflow: hidden (.ix-cmain, .ix-vcol, .ix-split) och
   * i staplingslager med z-index 1 (.ix-casehead lägre i ordningen än .ix-vcol). Därför
   * ritades menyerna bakom tråden eller klipptes bort helt. Vid öppning läggs menyn med
   * position: fixed vid sin knapp och lagren den ligger i lyfts tills menyn stängs.
   * Samma placering under 1024 px: .ix-cfoot .ix-split har overflow: hidden och
   * klipper en absolute-meny, så valen i #ix-sd inte går att trycka på.
   * Safari på Mac: en förälder med overflow annat än visible kan bli containing block för
   * position: fixed på skrivbord (.ix-casehead, .ix-cmain, #ix-conv, html, body). Då räknas
   * top/left från föräldern och menyn klipps bort. Därför får de föräldrarna
   * .ix-menu-escape (overflow: visible) bara medan menyn är öppen.
   */
  function ixMenuDesk() {
    return !!(window.matchMedia && window.matchMedia('(min-width: 1024px)').matches);
  }
  function ixMenuUnlift() {
    document.querySelectorAll('.ix-menu-lift').forEach(function (el) { el.classList.remove('ix-menu-lift'); });
    document.querySelectorAll('.ix-menu-escape').forEach(function (el) { el.classList.remove('ix-menu-escape'); });
  }
  function ixMenuUnfloat(menu) {
    if (!menu) { return; }
    menu.classList.remove('ix-float');
    ['top', 'bottom', 'left', 'right', 'maxHeight'].forEach(function (k) { menu.style[k] = ''; });
  }
  function ixMenuButton(menu) {
    if (!menu || !menu.id) { return null; }
    var host = menu.parentElement;
    return (host && host.querySelector('[data-menu-btn="' + menu.id + '"]')) || document.querySelector('[data-menu-btn="' + menu.id + '"]');
  }
  function ixMenuPlace(menu) {
    if (!menu || menu.hidden) { return; }
    var btn = ixMenuButton(menu);
    var up = menu.classList.contains('ix-up');
    var anchor = up ? (menu.closest('.ix-split') || btn) : ((btn && btn.closest('.ix-dd')) || btn);
    if (!anchor) { return; }
    ixMenuUnlift();
    for (var el = menu.parentElement; el; el = el.parentElement) {
      var cs = getComputedStyle(el);
      if (el !== document.body && el !== document.documentElement && cs.zIndex !== 'auto') { el.classList.add('ix-menu-lift'); }
      if (cs.overflow !== 'visible' || cs.overflowX !== 'visible' || cs.overflowY !== 'visible') { el.classList.add('ix-menu-escape'); }
    }
    menu.classList.add('ix-float');
    menu.style.maxHeight = '';
    menu.style.overflowY = '';
    menu.style.top = '0px';
    menu.style.left = '0px';
    menu.style.bottom = 'auto';
    menu.style.right = 'auto';
    var r = anchor.getBoundingClientRect();
    var vw = document.documentElement.clientWidth || window.innerWidth;
    var vh = window.innerHeight;
    var edge = 8;
    var gap = up ? 6 : 4;
    var h = menu.scrollHeight;
    var w = menu.offsetWidth;
    var below = vh - r.bottom - gap - edge;
    var above = r.top - gap - edge;
    var goUp = up ? !(h > above && below > above) : (h > below && below < 240 && above > below);
    if (goUp) {
      menu.style.top = 'auto';
      menu.style.bottom = Math.round(vh - r.top + gap) + 'px';
      if (h > above) {
        menu.style.maxHeight = Math.max(0, Math.floor(above)) + 'px';
        menu.style.overflowY = 'auto';
      }
    } else {
      menu.style.top = Math.round(r.bottom + gap) + 'px';
      if (h > below) {
        menu.style.maxHeight = Math.max(0, Math.floor(below)) + 'px';
        menu.style.overflowY = 'auto';
      }
    }
    var left = up ? r.right - w : r.left;
    left = Math.min(left, vw - w - edge);
    left = Math.max(edge, left);
    menu.style.left = Math.round(left) + 'px';
  }
  function ixMenuShow(menu) {
    if (!menu) { return; }
    menu.hidden = false;
    ixMenuPlace(menu);
  }
  function ixEventEl(ev) {
    var t = ev && ev.target;
    if (t && t.nodeType === 3) { t = t.parentNode; }
    return t && t.closest ? t : null;
  }
  function ixMenuToggleFromButton(b) {
    if (!b) { return; }
    var menu = document.getElementById(b.getAttribute('data-menu-btn'));
    if (!menu) { return; }
    var open = menu.hidden;
    closeMenus(open ? menu : null);
    if (open) { ixMenuShow(menu); } else { menu.hidden = true; }
  }
  function ixMenuReplace() {
    document.querySelectorAll('#ix-conv .ix-menu').forEach(function (m) {
      if (m.hidden) { return; }
      ixMenuPlace(m);
    });
  }
  function paintStatus() {
    var r = document.querySelector('#ix-st input[name=status]:checked');
    var btn = document.querySelector('[data-status-btn]');
    if (!r || !btn) { return; }
    btn.classList.remove('ix-s-open', 'ix-s-park', 'ix-s-closed');
    var cls = { open: 'ix-s-open', parked: 'ix-s-park', closed: 'ix-s-closed' };
    var labels = { open: 'Öppen', parked: ixCopy('Parkerad', 'Pausad'), closed: 'Stängd' };
    btn.classList.add(cls[r.value] || 'ix-s-open');
    var extra = '';
    if (r.value === 'parked') {
      var d = document.querySelector('[data-park-until]');
      if (d && d.value) {
        var p = d.value.split('-');
        var mon = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
        extra = ' till ' + String(parseInt(p[2], 10)) + ' ' + (mon[parseInt(p[1], 10) - 1] || '');
      }
    }
    btn.textContent = (labels[r.value] || 'Öppen') + extra + ' ▾';
  }
  /* Statusmenyn visar det senast sparade läget när ett val inte gick igenom (#765). */
  function ixStatusShow(form) {
    var want = form && form.dataset.savedStatus ? form.dataset.savedStatus : 'open';
    var r = form ? form.querySelector('input[name=status][value="' + want + '"]') : null;
    if (r) { r.checked = true; }
    paintStatus();
  }
  /* Efter sparat läge: trådens cache (ixMem) har gammal status och får inte ritas om igen (#802). */
  function ixStatusSaved(form, value) {
    form.dataset.savedStatus = value;
    form.setAttribute('data-stored', ixStatusAttr(value));
    form.setAttribute('data-face', value);
    ixMemDropThread(ixOpenThreadId(form));
  }
  function ixMemDropThread(id) {
    if (!id) { return; }
    Object.keys(ixMem).forEach(function (k) { if (k.split('\n')[1] === id) { delete ixMem[k]; } });
  }
  function ixTagState(form) {
    var vals = [];
    form.querySelectorAll('input[name="tags[]"]').forEach(function (i) {
      if (i.type === 'checkbox' && !i.checked) { return; }
      if (i.value) { vals.push(i.value); }
    });
    var sel = form.querySelector('select[name="tags[]"]');
    if (sel && sel.value) { vals.push(sel.value); }
    return vals.join('\n');
  }
  function ixListTypeLabel(type) {
    if (type === 'Ny lead') { return 'Lead'; }
    return type || 'Oklassad';
  }
  function ixListTypeClass(label) {
    var map = { Lead: ' is-lead', 'Ny förfrågan': ' is-lead', 'Skräp': ' is-skrap', Information: ' is-info', Support: ' is-support', Service: ' is-support', 'Kräver åtgärd från oss': ' is-atgard' };
    return 'ix-cat' + (map[label] || '');
  }
  function ixClsSnap(form, nextType) {
    var card = document.querySelector('#ix-items-wrap .ix-it.is-on [data-ix-type]');
    var reason = document.querySelector('#ix-conv .ix-reason');
    return {
      form: form,
      prevType: form.dataset.prevType || '',
      prevTags: form.dataset.prevTags || '',
      reason: reason ? reason.textContent : '',
      typeText: card ? card.textContent : '',
      typeClass: card ? card.className : 'ix-cat',
      hadType: !!card,
      nextType: nextType || ''
    };
  }
  function ixPaintListType(type) {
    var cats = document.querySelector('#ix-items-wrap .ix-it.is-on .ix-cats');
    if (!cats) { return; }
    var label = ixListTypeLabel(type);
    var el = cats.querySelector('[data-ix-type]');
    if (!el) {
      el = document.createElement('span');
      el.setAttribute('data-ix-type', '');
      var status = cats.querySelector('.ix-status');
      if (status && status.nextSibling) { cats.insertBefore(el, status.nextSibling); }
      else { cats.appendChild(el); }
    }
    el.textContent = label;
    el.className = ixListTypeClass(label);
  }
  function ixClearReason() {
    var reason = document.querySelector('#ix-conv .ix-reason');
    if (!reason) { return; }
    reason.textContent = '';
    reason.hidden = true;
  }
  function ixClsRestore(snap) {
    if (!snap || !snap.form) { return; }
    if (snap.form.querySelector('select[name=type]')) {
      snap.form.querySelector('select[name=type]').value = snap.prevType;
    } else if (snap.form.querySelector('input[name=type]')) {
      snap.form.querySelectorAll('input[name=type]').forEach(function (i) { i.checked = i.value === snap.prevType; });
    }
    if (snap.form.querySelector('select[name="tags[]"]') || snap.form.querySelector('input[name="tags[]"]')) {
      var keep = snap.prevTags === '' ? [] : snap.prevTags.split('\n');
      var sel = snap.form.querySelector('select[name="tags[]"]');
      if (sel) {
        var product = '';
        ['sol', 'batteri', 'elbilsladdare'].forEach(function (id) {
          if (keep.indexOf(id) !== -1) { product = id; }
        });
        sel.value = product;
      }
      snap.form.querySelectorAll('input[type=checkbox][name="tags[]"]').forEach(function (i) {
        i.checked = keep.indexOf(i.value) !== -1;
      });
    }
    paintCls();
    var card = document.querySelector('#ix-items-wrap .ix-it.is-on [data-ix-type]');
    if (snap.hadType && card) {
      card.textContent = snap.typeText;
      card.className = snap.typeClass;
    } else if (!snap.hadType && card && card.parentNode) {
      card.parentNode.removeChild(card);
    }
    var reason = document.querySelector('#ix-conv .ix-reason');
    if (reason) {
      reason.textContent = snap.reason;
      reason.hidden = snap.reason === '';
    }
  }
  function paintCls() {
    var t = document.querySelector('#ix-cls-panel input[name=type]:checked');
    var el = document.querySelector('[data-cls-type]');
    if (t && el) { el.textContent = t.value; }
    var tags = [];
    document.querySelectorAll('#ix-cls-panel input[type=checkbox][name="tags[]"]:checked').forEach(function (i) {
      var s = i.parentNode.querySelector('span');
      tags.push(s ? s.textContent.trim() : i.value);
    });
    var es = document.querySelector('[data-cls-tags]');
    if (es) { es.textContent = tags.length ? tags.join(', ') : 'Inga etiketter'; }
  }
  var ixMsgViewKey = 'flow-ix-msgview';
  function ixMsgView() {
    try { return localStorage.getItem(ixMsgViewKey) === 'original' ? 'original' : 'clean'; } catch (e) { return 'clean'; }
  }
  function ixMsgViewApply(box, mode) {
    if (!box || !box.querySelector('[data-orig-toggle]')) { return; }
    var original = mode === 'original';
    box.classList.toggle('is-original', original);
    box.querySelectorAll('[data-orig-toggle]').forEach(function (b) {
      var on = (b.getAttribute('data-view') || '') === (original ? 'original' : 'clean');
      b.classList.toggle('is-on', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }
  function ixMsgViewApplyAll(scope, mode) {
    (scope || document).querySelectorAll('.ix-msg').forEach(function (box) { ixMsgViewApply(box, mode); });
    document.querySelectorAll('[data-orig-all]').forEach(function (b) {
      b.textContent = mode === 'original' ? 'Visa rensat' : ixCopy('Visa original', 'Visa ursprungligt mejl');
    });
  }
  function ixMsgViewSave(mode) {
    try { localStorage.setItem(ixMsgViewKey, mode === 'original' ? 'original' : 'clean'); } catch (e) {}
  }
  function ixOpenThreadId(form) {
    var el = form && form.querySelector ? form.querySelector('input[name=thread]') : null;
    if (el && el.value) { return el.value; }
    var ix = document.getElementById('ix');
    return ix ? (ix.getAttribute('data-ix-open') || '') : '';
  }
  function ixBumpMarked(selector, delta) {
    document.querySelectorAll(selector).forEach(function (el) {
      var raw = String(el.textContent || '').replace(/\s/g, '');
      if (!/^\d+$/.test(raw)) { return; }
      el.textContent = String(Math.max(0, parseInt(raw, 10) + delta));
    });
  }
  /* Vyräknare för en vy och för en status. Samma id som data-ix-count i vyraden och sidopanelen. */
  function ixCountIdForView(view) {
    if (view === 'att-gora') { return 'v-inkorg'; }
    if (view === 'information') { return 'v-information'; }
    if (view === 'klart' || view === 'v-historik') { return 'v-historik'; }
    if (view === 'vantar') { return 'vantar'; }
    return '';
  }
  function ixCountIdForStatus(status) {
    return status === 'closed' ? 'v-historik' : (status === 'parked' ? 'vantar' : 'v-inkorg');
  }
  /* Ett kort som flyttas: minusId går ner med ett, plusId går upp med ett. Tomt id hoppas över. */
  function ixCountShift(minusId, plusId) {
    if (minusId) { ixBumpMarked('[data-ix-count="' + minusId + '"]', -1); }
    if (plusId) { ixBumpMarked('[data-ix-count="' + plusId + '"]', 1); }
  }
  /* Ligger ärendet kvar i vyn efter ett statusbyte eller byte av ansvarig? Speglar vypredikaten i inkorg_store.php.
     Ojämna fall (Mig + min produkt med tom ansvarig) ligger kvar: det är det säkra valet. */
  function ixNorm(s) { return String(s || '').replace(/ /g, '').toLowerCase(); }
  function ixPersonHit(assignee, pid) {
    var a = ixNorm(assignee);
    if (!pid || a === '') { return false; }
    var box = document.getElementById('ix');
    var people = {};
    try { people = JSON.parse(box ? box.getAttribute('data-ix-people') || '{}' : '{}') || {}; } catch (e) { people = {}; }
    var list = people[pid];
    if (!Array.isArray(list) || list.length === 0) { return a === ixNorm(pid); }
    return list.indexOf(a) !== -1;
  }
  function ixLeaveKeep(tab, status, parkDay, assignee) {
    var box = document.getElementById('ix');
    var today = box ? box.getAttribute('data-ix-today') || '' : '';
    var ansvarig = box ? box.getAttribute('data-ix-ansvarig') || 'alla' : 'alla';
    var me = box ? box.getAttribute('data-ix-me') || '' : '';
    var parked = status === 'parked';
    var passed = parked && parkDay !== '' && today !== '' && parkDay < today;
    var ok = true;
    if (tab === 'att-gora') { ok = status === 'open' || passed; }
    else if (tab === 'vantar') { ok = parked && !passed; }
    else if (tab === 'klart') { ok = status === 'closed'; }
    else if (tab === 'information') { ok = status === 'open'; }
    if (!ok) { return false; }
    if (ansvarig === '' || ansvarig === 'alla') { return true; }
    if (ansvarig === 'otilldelad') { return ixNorm(assignee) === ''; }
    if (ansvarig === 'mig-produkt' || ansvarig === 'mig-ingens') { return ixNorm(assignee) === '' || ixPersonHit(assignee, me); }
    return ixPersonHit(assignee, ansvarig === 'mig' ? me : ansvarig);
  }
  function ixStatusAttr(status) { return status === 'closed' ? 'closed' : (status === 'parked' ? 'waiting_supplier' : 'open'); }
  function ixSibCard(card, dir) {
    var el = dir > 0 ? card.nextElementSibling : card.previousElementSibling;
    while (el && !el.classList.contains('ix-it')) { el = dir > 0 ? el.nextElementSibling : el.previousElementSibling; }
    return el;
  }
  function ixShowEmpty() {
    var box = document.getElementById('ix');
    if (box) { box.classList.remove('is-open'); box.removeAttribute('data-ix-open'); }
    var conv = document.getElementById('ix-conv');
    if (conv) { conv.outerHTML = emptyConv; }
    try {
      var here = new URL(location.href);
      here.searchParams.delete('id');
      history.replaceState(history.state, '', here.pathname + '?' + here.searchParams.toString());
    } catch (e) {}
  }
  function ixHeadStatus() { var r = document.querySelector('#ix-st input[name=status]:checked'); return r ? r.value : 'open'; }
  function ixHeadPark() { var d = document.querySelector('#ix-st [data-park-until]'); return d ? d.value : ''; }
  function ixHeadAssignee() { var r = document.querySelector('#ix-as input[name=assignee]:checked'); return r ? r.value : ''; }
  /* Kortet tas bort direkt när det inte längre hör till vyn; nästa kort öppnas utan omladdning. Ångra-funktionen sätter tillbaka kortet vid fel. */
  function ixLeaveNow(id, status, parkDay, assignee) {
    var card = id ? ixCard(id) : null;
    if (!card) { return null; }
    var box = document.getElementById('ix');
    var tab = box ? box.getAttribute('data-ix-tab') || '' : '';
    var prevStatus = card.getAttribute('data-ix-status') || 'open';
    var prevClose = card.getAttribute('data-ix-close') || '0';
    if (ixLeaveKeep(tab, status, parkDay, assignee)) {
      card.setAttribute('data-ix-status', ixStatusAttr(status));
      if (status === 'closed') { card.setAttribute('data-ix-close', '0'); }
      return { removed: false, restore: function () { card.setAttribute('data-ix-status', prevStatus); card.setAttribute('data-ix-close', prevClose); } };
    }
    var holder = card.parentNode;
    var after = card.nextSibling;
    var wasOn = card.classList.contains('is-on');
    var nextCard = wasOn ? (ixSibCard(card, 1) || ixSibCard(card, -1)) : null;
    var sub = document.querySelector('[data-ix-sub]');
    var m = sub ? /(\d+)\s*st/.exec(sub.textContent || '') : null;
    var shown = m ? parseInt(m[1], 10) : null;
    /* Valet hör till nästa kort. Utan detta skulle ett återställt kort se ut som det valda. */
    card.classList.remove('is-on');
    card.remove();
    if (shown !== null && window.flowIxNdSub) { window.flowIxNdSub(Math.max(0, shown - 1)); }
    /* Talen följer kortet i samma steg (#1166). Byter bara ansvarig står statusen kvar, då flyttas ingen status-räknare. */
    var fromCount = ixCountIdForView(tab);
    var toCount = ixStatusAttr(status) !== prevStatus ? ixCountIdForStatus(status) : '';
    ixCountShift(fromCount, toCount);
    if (wasOn) {
      var link = nextCard ? nextCard.querySelector('a.item-main') : null;
      if (link) { link.click(); } else { ixShowEmpty(); }
    }
    return {
      removed: true,
      restore: function () {
        if (card.isConnected) { return; }
        card.setAttribute('data-ix-status', prevStatus);
        card.setAttribute('data-ix-close', prevClose);
        if (holder) { holder.insertBefore(card, after && after.parentNode === holder ? after : null); }
        if (shown !== null && window.flowIxNdSub) { window.flowIxNdSub(shown); }
        ixCountShift(toCount, fromCount);
        /* Nästa ärende har öppnats. Öppnar det här igen, om användaren inte valt ett annat under tiden. */
        var cur = document.querySelector('#ix-items-wrap .ix-it.is-on');
        var back = wasOn && (!cur || cur === nextCard) ? card.querySelector('a.item-main') : null;
        if (back) { back.click(); }
      }
    };
  }
  function ixSpamLeave(id) {
    if (!id) { return; }
    var card = typeof ixCard === 'function' ? ixCard(id) : null;
    var ix = document.getElementById('ix');
    var view = ix ? (ix.getAttribute('data-ix-view') || '') : '';
    var prev = card ? (card.getAttribute('data-ix-status') || 'open') : 'open';
    var counted = !!(card && view !== 'v-historik' && prev !== 'closed' && prev !== 'deleted');
    if (counted) {
      var q = document.querySelector('a.ix-qtab.is-on');
      var qid = q ? (q.getAttribute('data-ix-queue') || '') : '';
      if (qid === 'mina' || qid === 'otilldelade' || qid === 'oppna') {
        ixBumpMarked('[data-ix-qcount="' + qid + '"]', -1);
      }
      if (qid !== 'oppna') { ixBumpMarked('[data-ix-qcount="oppna"]', -1); }
      if (prev === 'waiting_supplier') { ixBumpMarked('[data-ix-qcount="parkerade"]', -1); }
      ixBumpMarked('[data-ix-qcount="stangda"]', 1);
      var countId = view;
      if (view === 'att-gora') { countId = 'v-inkorg'; }
      else if (view === 'information') { countId = 'v-information'; }
      else if (view === 'klart' || view === 'v-historik') { countId = 'v-historik'; }
      else if (view === 'vantar') { countId = 'vantar'; }
      if (countId && countId !== 'v-historik' && countId !== 'alla' && countId !== 'skrap') {
        ixBumpMarked('[data-ix-count="' + countId + '"]', -1);
      }
      ixBumpMarked('[data-ix-count="v-historik"]', 1);
    }
    if (card && view !== 'v-historik') { card.remove(); }
    else if (card) {
      card.setAttribute('data-ix-status', 'closed');
      card.setAttribute('data-ix-close', '0');
    }
    var btn = document.querySelector('[data-status-btn]');
    if (btn) {
      btn.classList.remove('ix-s-open', 'ix-s-park');
      btn.classList.add('ix-s-closed');
      btn.textContent = 'Stängd';
    }
    var head = document.querySelector('#ix-conv form.ix-headform');
    if (head) {
      head.setAttribute('data-stored', 'closed');
      head.setAttribute('data-face', 'closed');
    }
    var radio = document.querySelector('#ix-st input[name=status][value=closed]');
    if (radio) { radio.checked = true; }
    var typeSel = document.querySelector('#ix-conv select[name=type]');
    if (typeSel) { typeSel.value = 'Skräp'; }
  }
  var ixOnce = {
    spam: new WeakSet(),
    bound: new WeakSet(),
    force: new WeakSet(),
    parkDate: new WeakSet(),
    sendPark: new WeakSet(),
    parkFocus: new WeakSet(),
    side: new WeakSet(),
    draftBusy: new WeakSet()
  };
  function ixFresh(kind, el) {
    var seen = ixOnce[kind];
    if (!el || seen.has(el)) { return false; }
    seen.add(el);
    return true;
  }
  /* Nytt ärende (dialogen #ix-newcase): kontaktsökning, förifyllning och «Skapa ärende». Skickar inget här. */
  function ixNewCaseBind() {
    var dlg = document.getElementById('ix-newcase');
    if (!dlg || !ixFresh('bound', dlg)) { return; }
    var form = dlg.querySelector('form');
    if (!form) { return; }
    var toIn = form.elements.to;
    var cidIn = form.elements.contact_id;
    var subjIn = form.elements.subject;
    var coSel = form.elements.company;
    var list = form.querySelector('#ix-nc-hits');
    var pick = form.querySelector('[data-nc-picked]');
    var status = form.querySelector('[data-newmail-saved]');
    var errEl = form.querySelector('[data-nc-error]');
    var sendBtn = form.querySelector('button[type=submit]');
    var bodyIn = form.elements.body;
    var kindIn = form.querySelectorAll('input[name=kind]');
    var storeKey = 'flow-ix-newcase';
    var base = form.getAttribute('action') || '';
    var url = base + (base.indexOf('?') < 0 ? '?' : '&');
    var timer = 0, ctl = null, hits = [], active = -1;
    var chosen = cidIn.value ? toIn.value : '';

    var unknownReply = 'Svaret uteblev. Kontrollera i ärendelistan innan du försöker igen.';
    function setErr(msg) { errEl.textContent = msg || ''; errEl.hidden = !msg; }
    function isSend() { return form.elements.kind.value === 'reply'; }
    // Förvalet är alltid intern anteckning: valet sparas aldrig, så det återställs till note vid varje sidladdning.
    function applyKind() {
      var send = isSend();
      bodyIn.required = send; // utan text skapas inget ärende som aldrig skickar
      form.classList.toggle('is-note', !send);
      bodyIn.placeholder = send ? 'Skriv ett meddelande till kunden…' : 'Intern anteckning – syns bara för kollegor…';
      if (sendBtn && !form.hasAttribute('data-busy')) { sendBtn.textContent = send ? 'Skapa och skicka' : 'Skapa ärende'; }
    }
    function open(on) {
      list.hidden = !on;
      toIn.setAttribute('aria-expanded', on ? 'true' : 'false');
      if (!on) { active = -1; toIn.removeAttribute('aria-activedescendant'); }
    }
    function mark(i) {
      active = i;
      var opts = list.querySelectorAll('[role=option]');
      Array.prototype.forEach.call(opts, function (o, j) { o.setAttribute('aria-selected', j === i ? 'true' : 'false'); });
      if (i >= 0 && opts[i]) { toIn.setAttribute('aria-activedescendant', opts[i].id); } else { toIn.removeAttribute('aria-activedescendant'); }
    }
    function save() {
      try { sessionStorage.setItem(storeKey, JSON.stringify({ to: toIn.value, subject: subjIn.value, body: bodyIn.value, company: coSel.value })); } catch (e) {}
    }
    function choose(h) {
      toIn.value = h.email; cidIn.value = h.contact_id; chosen = h.email;
      pick.textContent = 'Kontakt: ' + h.name;
      open(false); toIn.focus(); save();
    }
    function render(items, emptyText) {
      hits = items; active = -1; list.textContent = '';
      items.forEach(function (h, i) {
        var li = document.createElement('li');
        li.id = 'ix-nc-opt-' + i; li.className = 'ix-nc-hit';
        li.setAttribute('role', 'option'); li.setAttribute('aria-selected', 'false');
        var top = document.createElement('span'); top.className = 'ix-nc-top';
        var nm = document.createElement('strong'); nm.textContent = h.name; top.appendChild(nm);
        if (h.company_label) { var badge = document.createElement('span'); badge.className = 'ix-nc-badge'; badge.textContent = h.company_label; top.appendChild(badge); }
        var sub = document.createElement('span'); sub.className = 'ix-nc-sub';
        sub.textContent = [h.email, h.phone].filter(Boolean).join(' · ');
        li.appendChild(top); li.appendChild(sub);
        li.addEventListener('mousedown', function (ev) { ev.preventDefault(); choose(h); });
        list.appendChild(li);
      });
      status.textContent = items.length === 0 ? (emptyText || '') : '';
      open(items.length > 0);
    }
    function search(q) {
      clearTimeout(timer);
      if (ctl) { ctl.abort(); ctl = null; }
      if (q.length < 2) { render([], ''); return; }
      timer = setTimeout(function () {
        ctl = new AbortController();
        fetch(url + 'intent=kontakt-sok&q=' + encodeURIComponent(q), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' }, signal: ctl.signal })
          .then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
          .then(function (x) {
            if (!x[0] || !x[1] || x[1].ok !== true) { render([], 'Sökningen misslyckades.'); return; }
            render(x[1].hits || [], 'Inga träffar. Skriv adressen i fältet.');
          })
          .catch(function (e) { if (!e || e.name !== 'AbortError') { render([], 'Sökningen misslyckades.'); } });
      }, 200);
    }

    if (!toIn.value && !cidIn.value) {
      try {
        var bag = JSON.parse(sessionStorage.getItem(storeKey) || 'null');
        if (bag && typeof bag === 'object') {
          if (typeof bag.to === 'string') { toIn.value = bag.to; }
          if (typeof bag.subject === 'string' && subjIn.value === '') { subjIn.value = bag.subject; }
          if (typeof bag.body === 'string' && bodyIn.value === '') { bodyIn.value = bag.body; }
          if (typeof bag.company === 'string' && Array.prototype.some.call(coSel.options, function (o) { return o.value === bag.company; })) { coSel.value = bag.company; }
        }
      } catch (e) {}
    }
    if (pick && cidIn.value === '') { pick.textContent = ''; }
    toIn.addEventListener('input', function () {
      if (cidIn.value && toIn.value !== chosen) { cidIn.value = ''; pick.textContent = ''; chosen = ''; }
      search(toIn.value.trim());
      save();
    });
    toIn.addEventListener('keydown', function (ev) {
      var n = hits.length, expanded = !list.hidden && n > 0;
      if (ev.key === 'ArrowDown' && n) { ev.preventDefault(); open(true); mark((active + 1) % n); }
      else if (ev.key === 'ArrowUp' && n) { ev.preventDefault(); open(true); mark(active <= 0 ? n - 1 : active - 1); }
      else if (ev.key === 'Enter' && expanded && active >= 0) { ev.preventDefault(); choose(hits[active]); }
      else if (ev.key === 'Escape' && expanded) { ev.preventDefault(); ev.stopPropagation(); open(false); }
    });
    subjIn.addEventListener('input', function () { save(); status.textContent = 'Utkast sparat i webbläsaren.'; });
    bodyIn.addEventListener('input', save);
    coSel.addEventListener('change', save);
    Array.prototype.forEach.call(kindIn, function (r) { r.addEventListener('change', applyKind); });
    form.querySelector('input[name=kind][value=note]').checked = true;
    applyKind();
    form.querySelector('[data-nc-cancel]').addEventListener('click', function () { dlg.close(); });

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (form.getAttribute('data-busy') === '1') { return; }
      if (isSend() && !bodyIn.value.trim()) { setErr('Skriv ett meddelande till kunden.'); bodyIn.focus(); return; }
      form.setAttribute('data-busy', '1');
      setErr('');
      if (sendBtn) { sendBtn.disabled = true; sendBtn.setAttribute('aria-busy', 'true'); sendBtn.textContent = isSend() ? 'Skickar…' : 'Skapar…'; }
      function fail(msg) {
        form.removeAttribute('data-busy');
        if (sendBtn) { sendBtn.disabled = false; sendBtn.removeAttribute('aria-busy'); sendBtn.textContent = isSend() ? 'Skapa och skicka' : 'Skapa ärende'; }
        setErr(msg);
      }
      fetch(url + 'format=json', { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
        .then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
        .then(function (x) {
          if (!x[0] || !x[1] || x[1].ok === false) {
            var serverMsg = x[1] && (x[1].error || x[1].message);
            // Sändläge utan tolkbart felsvar från servern (5xx, proxy): ärendet och mejlet kan ha gått iväg.
            fail(serverMsg || (isSend() ? unknownReply : 'Kunde inte skapa ärendet.'));
            return;
          }
          var row = x[1].row || {};
          // Kunde texten inte sparas finns den bara här: behåll utkastet i webbläsaren.
          // unsaved/exists: texten kan saknas i ärendet, så behåll utkastet i webbläsaren.
          if (row.text !== 'unsaved') { try { sessionStorage.removeItem(storeKey); } catch (e) {} }
          var dest = new URL(location.href);
          dest.searchParams.set('p', 'inkorg');
          dest.searchParams.delete('nytt');
          if (row.thread_id) { dest.searchParams.set('id', String(row.thread_id)); } else { dest.searchParams.delete('id'); }
          var href = dest.pathname + '?' + dest.searchParams.toString();
          if (row.notice && row.flash) {
            // ?flash= släpper bara igenom fasta texter (flow_flash_text), så beskedet visas här i stället. Ärendet finns: ingen ny POST (data-busy ligger kvar).
            // readOnly (inte disabled) så att texten går att markera och kopiera.
            form.querySelectorAll('input,textarea').forEach(function (el) { if (el.type !== 'hidden' && el.type !== 'radio') { el.readOnly = true; } });
            form.querySelectorAll('select,input[type=radio]').forEach(function (el) { el.disabled = true; });
            if (sendBtn) {
              var a = document.createElement('a');
              a.className = sendBtn.className; a.href = href; a.textContent = 'Öppna ärendet';
              sendBtn.replaceWith(a); a.focus();
            }
            setErr(row.flash);
            // Stängs dialogen (Esc/Avbryt) laddas sidan om, så listan visar det nya ärendet och formuläret inte står låst.
            dlg.addEventListener('close', function () { location.href = href; }, { once: true });
            return;
          }
          location.href = href;
        })
        .catch(function () { fail(isSend() ? unknownReply : 'Kunde inte skapa ärendet.'); });
    });

    // Kontaktkortets länk (nytt=<id>): dialogen öppnas med förifyllningen, bara en gång.
    if (dlg.hasAttribute('data-ix-autoopen')) {
      dlg.removeAttribute('data-ix-autoopen');
      if (!dlg.open && typeof dlg.showModal === 'function') { dlg.showModal(); }
      (toIn.value ? subjIn : toIn).focus();
    }
  }

  function flowIxBind(root) {
    if (!root) { return; }
    root.querySelectorAll('form').forEach(function (f) {
      var actionEl = f.querySelector('input[name=action]');
      var labelEl = f.querySelector('input[name=label]');
      if (!actionEl || actionEl.value !== 'inkorg.flag' || !labelEl || labelEl.value !== 'skrap') { return; }
      if (!ixFresh('spam', f)) { return; }
      f.addEventListener('submit', function (ev) {
        if (ev.defaultPrevented) { return; }
        ev.preventDefault();
        var url = f.getAttribute('action') || '';
        fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'format=json', { method: 'POST', body: new FormData(f), headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
          .then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
          .then(function (x) {
            var row = x[1] && x[1].row;
            if (!(x[0] && x[1] && x[1].ok !== false)) {
              showNote((x[1] && (x[1].error || x[1].message)) || 'Kunde inte spara');
              return;
            }
            var reason = row && row.labels && row.labels.reason ? row.labels.reason : '';
            var line = document.querySelector('#ix-conv [data-grok]');
            if (line && reason) {
              line.textContent = reason;
              var grok = line.closest('[data-ix-grok]');
              if (grok) {
                grok.hidden = false;
                var box = grok.closest('.ix-grokstrip');
                if (box) { box.hidden = false; }
              }
            }
            ixSpamLeave((row && (row.thread || row.id)) || ixOpenThreadId(f));
          })
          .catch(function () { showNote('Kunde inte spara.'); });
      });
    });
    root.querySelectorAll('[data-ix-sent-toggle]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function () {
        var box = b.closest('.ix-grokstrip');
        var mail = box ? box.querySelector('[data-ix-sentmail]') : null;
        if (mail) { mail.open = !mail.open; }
      });
    });
    ixMsgViewApplyAll(root, ixMsgView());
    var conv = root.querySelector('#ix-conv') || document.getElementById('ix-conv');
    var btn = root.querySelector('[data-custbtn]');
    function setCust(hide) { if (!conv || !btn) { return; } conv.classList.toggle('is-nocust', hide); btn.textContent = hide ? ixCopy('◂ Kund', '◂ Kontakt') : ixCopy('Kund ▸', 'Kontakt ▸'); btn.setAttribute('aria-expanded', String(!hide)); }
    try { setCust(localStorage.getItem('ix-nocust') === '1'); } catch (e) {}
    if (btn && ixFresh('bound', btn)) {
      btn.addEventListener('click', function () { var h = !conv.classList.contains('is-nocust'); setCust(h); try { localStorage.setItem('ix-nocust', h ? '1' : '0'); } catch (e) {} });
    }
    root.querySelectorAll('[data-orig-toggle]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function () {
        var mode = b.getAttribute('data-view') === 'original' ? 'original' : 'clean';
        ixMsgViewSave(mode);
        ixMsgViewApplyAll(document, mode);
      });
    });
    root.querySelectorAll('#ix-st input[name=status]').forEach(function (r) {
      if (!ixFresh('bound', r)) { return; }
      r.addEventListener('change', function () {
        /* Parkerad utan datum är inte sparat: knappen visar inte Parkerad förrän datumet finns (#765). */
        var pDate = r.closest('form') && r.closest('form').querySelector('[data-park-until]');
        var parkNoDate = r.value === 'parked' && r.checked && pDate && !pDate.value;
        if (!parkNoDate) { paintStatus(); }
        if (r.value !== 'parked') { var m = document.getElementById('ix-st'); if (m) { m.hidden = true; } }
        if (r.value === 'parked' && r.checked) {
          var date = r.closest('form') && r.closest('form').querySelector('[data-park-until]');
          if (date) { date.focus(); }
        }
      });
    });
    var closedRadio = root.querySelector('#ix-st input[name=status][value=closed]');
    if (closedRadio && ixFresh('force', closedRadio)) {
      closedRadio.closest('label').addEventListener('click', function (ev) {
        var form = closedRadio.closest('form');
        if (!(form && form.getAttribute('data-face') === 'closed' && form.getAttribute('data-stored') !== 'closed')) {
          return;
        }
        ev.preventDefault();
        ev.stopPropagation();
        var ff = document.getElementById('ix-force-close');
        if (ff && window.confirm('Stäng ärendet? Det visas redan som stängt.')) {
          ff.submit();
        }
      });
    }
    root.querySelectorAll('[data-ix-compose]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function () {
        var draft = b.getAttribute('data-ix-compose') === 'draft' ? document.querySelector('.ix-msg.is-draft') : null;
        var box = draft || document.querySelector('#ix-composer');
        if (box) { box.scrollIntoView({ block: 'center' }); }
        var ta = document.querySelector('#ix-composer [data-ix-reply]');
        if (ta && !draft) { ta.focus(); }
      });
    });
    root.querySelectorAll('[data-park-ok]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function () {
        var form = b.closest('form');
        var radio = form && form.querySelector('input[name=status][value=parked]');
        var date = form && form.querySelector('[data-park-until]');
        if (!radio || !date || !date.value) { showNote('Parkerad kräver ett datum.'); return; }
        radio.checked = true;
        form.dataset.ixUser = '1';
        radio.dispatchEvent(new Event('change', { bubbles: true }));
        var m = document.getElementById('ix-st');
        if (m) { m.hidden = true; }
      });
    });
    root.querySelectorAll('[data-park-until]').forEach(function (date) {
      if (!ixFresh('parkDate', date)) { return; }
      date.addEventListener('change', function () {
        if (!date.value) { return; }
        var ok = date.parentElement && date.parentElement.querySelector('[data-park-ok]');
        if (ok) { ok.click(); }
      });
    });
    root.querySelectorAll('[data-send-park-ok]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function (ev) {
        ev.preventDefault();
        var form = b.closest('form');
        var radio = form && form.querySelector('input[name=status_after][value=parked]');
        var date = form && form.querySelector('[data-send-park]');
        if (!radio || !date || !date.value) { showNote('Parkerad kräver ett datum.'); return; }
        radio.checked = true;
        radio.dispatchEvent(new Event('change', { bubbles: true }));
        var m = document.getElementById('ix-sd');
        if (m) { m.hidden = true; }
      });
    });
    root.querySelectorAll('[data-send-park]').forEach(function (date) {
      if (!ixFresh('sendPark', date)) { return; }
      date.addEventListener('change', function () {
        if (!date.value) { return; }
        var ok = date.parentElement && date.parentElement.querySelector('[data-send-park-ok]');
        if (ok) { ok.click(); }
      });
    });
    root.querySelectorAll('#ix-composer input[name=status_after][value=parked]').forEach(function (r) {
      if (!ixFresh('parkFocus', r)) { return; }
      r.addEventListener('change', function () {
        if (!r.checked) { return; }
        var date = r.closest('form') && r.closest('form').querySelector('[data-send-park]');
        if (date) { date.focus(); }
      });
    });
    root.querySelectorAll('#ix-as input[name=assignee]').forEach(function (r) {
      if (!ixFresh('bound', r)) { return; }
      r.addEventListener('change', function () {
        var lab = r.closest('label');
        var n = document.querySelector('[data-assign-name]');
        var i = document.querySelector('[data-assign-ini]');
        var name = lab && lab.querySelector('span:last-child');
        var ini = lab && lab.querySelector('.ix-av');
        if (n && name) { n.textContent = name.getAttribute('data-label') || name.textContent; }
        if (i && ini) { i.textContent = ini.textContent; }
        var m = document.getElementById('ix-as');
        if (m) { m.hidden = true; }
      });
    });
    var clsBtn = root.querySelector('[data-cls]');
    var clsP = root.querySelector('#ix-cls-panel');
    if (clsBtn && clsP && ixFresh('bound', clsBtn)) {
      clsBtn.addEventListener('click', function () { clsP.hidden = !clsP.hidden; });
    }
    /* Kundkortet på dator: en flik i högerkanten; kortet glider in som ett lager över läsvyn (ix-side-on). Pilen, Esc eller klick utanför stänger. */
    var ixApp = document.getElementById('ix');
    function ixSideCollapsed() { return !ixApp || !ixApp.classList.contains('ix-side-on'); }
    function ixSideSync() {
      var shut = ixSideCollapsed();
      document.querySelectorAll('[data-ix-sidefold], [data-ix-kcard-open]').forEach(function (f) {
        f.setAttribute('aria-expanded', shut ? 'false' : 'true');
      });
    }
    function ixSideSet(open) {
      if (!ixApp) { return; }
      ixApp.classList.toggle('ix-side-on', open);
      ixApp.classList.remove('ix-side-off');
      ixSideSync();
    }
    if (ixApp && ixFresh('side', ixApp)) {
      try { localStorage.removeItem('flow-ix-side'); } catch (e) {}
      document.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape' || ixSideCollapsed()) { return; }
        if (document.querySelector('#ix .ix-readreply.is-reply-full, #ix .ix-menu:not([hidden])')) { return; }
        ixSideSet(false);
      });
      document.addEventListener('click', function (ev) {
        if (ixSideCollapsed() || !ev.target || !ev.target.closest) { return; }
        if (ev.target.closest('#ix-cust, [data-ix-kcard-open], dialog')) { return; }
        ixSideSet(false);
      });
    }
    root.querySelectorAll('[data-ix-sidefold], [data-ix-kcard-open]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function (ev) {
        ev.stopPropagation();
        ixSideSet(ixSideCollapsed());
      });
    });
    ixSideSync();
    root.querySelectorAll('[data-kund-toggle]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function () {
        var body = document.getElementById(b.getAttribute('aria-controls') || 'ix-kund-body');
        if (!body) { return; }
        body.hidden = !body.hidden;
        b.setAttribute('aria-expanded', body.hidden ? 'false' : 'true');
      });
    });
    root.querySelectorAll('[data-mcust]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function () {
        var body = b.nextElementSibling;
        if (!body) { return; }
        body.hidden = !body.hidden;
        b.setAttribute('aria-expanded', body.hidden ? 'false' : 'true');
      });
    });
    root.querySelectorAll('[data-clip]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function () {
        var msg = b.closest('.ix-msg');
        if (!msg) { return; }
        var on = msg.classList.toggle('is-expanded');
        b.textContent = on ? 'Visa mindre' : 'Visa mer';
      });
    });
    root.querySelectorAll('[data-orig-all]').forEach(function (b) {
      if (!ixFresh('bound', b)) { return; }
      b.addEventListener('click', function () {
        var mode = document.querySelector('.ix-msg.is-original') ? 'clean' : 'original';
        ixMsgViewSave(mode);
        ixMsgViewApplyAll(document, mode);
        closeMenus(null);
      });
    });
    root.querySelectorAll('[data-ix-title-edit]').forEach(function (btn) {
      if (!ixFresh('bound', btn)) { return; }
      var h1 = btn.closest('.ix-h1');
      var form = h1 && h1.parentNode ? h1.parentNode.querySelector('[data-ix-title-form]') : null;
      var span = h1 ? h1.querySelector('[data-ix-title-text]') : null;
      if (!h1 || !form || !span) { return; }
      var busy = false;
      function listTitle(id, text) {
        var li = document.querySelector('[data-ix-id="' + String(id).replace(/"/g, '') + '"] .ix-sub');
        if (li) { li.textContent = text; }
      }
      btn.addEventListener('click', function () {
        if (h1.querySelector('input.ix-title-input')) { return; }
        var orig = form.querySelector('[data-ix-title-orig]').value;
        var before = span.textContent;
        var inp = document.createElement('input');
        inp.type = 'text'; inp.className = 'ix-title-input'; inp.maxLength = 200; inp.value = before;
        inp.setAttribute('aria-label', 'Rubrik');
        span.hidden = true; btn.hidden = true;
        h1.insertBefore(inp, span);
        inp.focus(); inp.select();
        var done = false;
        function finish(save) {
          if (done) { return; }
          done = true;
          var val = inp.value.replace(/[\u0000-\u001F\u007F]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200);
          inp.remove(); span.hidden = false; btn.hidden = false;
          if (!save || busy || val === before.trim() || (val === '' && before === orig)) { return; }
          var shown = val === '' ? orig : val;
          span.textContent = shown;
          var tid = form.querySelector('input[name=thread]').value;
          listTitle(tid, shown);
          form.querySelector('[data-ix-title-value]').value = val;
          busy = true;
          var url = form.getAttribute('action') || '';
          fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'format=json', { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
            .then(function (x) {
              busy = false;
              if (!(x[0] && x[1] && x[1].ok !== false)) {
                span.textContent = before; listTitle(tid, before);
                btn.title = (x[1] && (x[1].error || x[1].message)) || 'Kunde inte spara rubriken';
                return;
              }
              var row = x[1].row || {};
              if (typeof row.subject === 'string' && row.subject !== '') { span.textContent = row.subject; listTitle(tid, row.subject); }
              else { span.textContent = orig; listTitle(tid, orig); }
              btn.title = 'Redigera rubrik';
            })
            .catch(function () { busy = false; span.textContent = before; listTitle(tid, before); btn.title = 'Kunde inte spara rubriken'; });
        }
        inp.addEventListener('keydown', function (ev) {
          if (ev.key === 'Enter') { ev.preventDefault(); finish(true); }
          else if (ev.key === 'Escape') { ev.preventDefault(); finish(false); }
        });
        inp.addEventListener('blur', function () { finish(true); });
      });
      span.addEventListener('click', function () { btn.click(); });
    });
    root.querySelectorAll('form[data-autosave]').forEach(function (f) {
      if (!ixFresh('bound', f)) { return; }
      var typeSel = f.querySelector('select[name=type]');
      if (typeSel && f.dataset.prevType === undefined) {
        f.dataset.prevType = typeSel.value;
      } else if (f.querySelector('input[name=type]') && f.dataset.prevType === undefined) {
        var curType = f.querySelector('input[name=type]:checked');
        f.dataset.prevType = curType ? curType.value : '';
      }
      if (f.classList.contains('ix-headform') && f.dataset.savedStatus === undefined) {
        var stNow = f.querySelector('input[name=status]:checked');
        f.dataset.savedStatus = stNow ? stNow.value : 'open';
      }
      if ((f.querySelector('select[name="tags[]"]') || f.querySelector('input[name="tags[]"]')) && f.dataset.prevTags === undefined) {
        f.dataset.prevTags = ixTagState(f);
      }
      /* KOM-185: klassen (Support m.fl.) stänger bara av Förhandsgranska (data-class-block). Skicka offert är aldrig avstängd av den,
         utan varnar (data-warn) och frågar «Skicka ändå». */
      var classBlock = function (el) { return el.hasAttribute('data-panel-preview') && !!el.closest('[data-class-block]'); };
      f.addEventListener('change', function (ev) {
        if (f.hasAttribute('data-case-product') && ev.target && ev.target.name === 'tags[]') {
          var key = ev.target.value || '';
          var products = { sol: 1, batteri: 1, elbilsladdare: 1 };
          document.querySelectorAll('[data-panel-quote], [data-panel-preview], [data-send-quote]').forEach(function (quote) {
            var prod = quote.querySelector('input[name=product]');
            var btn = quote.querySelector('button');
            var noMail = quote.getAttribute('data-no-mail') === '1';
            var sent = quote.getAttribute('data-sent') === '1';
            var send = quote.hasAttribute('data-panel-quote') || quote.hasAttribute('data-send-quote');
            if (prod) { prod.value = products[key] ? key : ''; }
            if (btn && quote.getAttribute('data-busy') !== '1' && (send || !sent)) { btn.disabled = !products[key] || noMail || classBlock(quote); }
          });
        }
        if (f.hasAttribute('data-panel-class') && ev.target && ev.target.name === 'panel_class') {
          var root = f.closest('[data-panel-root]');
          var quote = root ? root.querySelector('[data-panel-quote]') : null;
          var products = { sol: 1, batteri: 1, elbilsladdare: 1 };
          var key = ev.target.value || '';
          if (quote) {
            var prod = quote.querySelector('input[name=product]');
            var btn = quote.querySelector('button');
            var noMail = quote.getAttribute('data-no-mail') === '1';
            var sent = quote.getAttribute('data-sent') === '1';
            if (prod) { prod.value = products[key] ? key : ''; }
            if (btn && quote.getAttribute('data-busy') !== '1' && (!sent || quote.hasAttribute('data-panel-quote'))) { btn.disabled = !products[key] || noMail || classBlock(quote); }
          }
        }
        /* #801: typ i Kundkortet sparas även när change inte är användarutlöst (t.ex. selectOption).
         * Bara när värdet faktiskt ändrats mot senast sparade typ. Status/ansvarig är oförändrade (isTrusted/ixUser). */
        var typeRelabel = !!(ev.target && ev.target.name === 'type' && f.querySelector('input[name=action][value="inkorg.relabel"]'));
        var typeChanged = typeRelabel && ev.target.value !== (f.dataset.prevType || '');
        var userSave = ev.isTrusted || f.dataset.ixUser === '1' || typeChanged;
        if (f.dataset.ixUser === '1') { delete f.dataset.ixUser; }
        if (!userSave) { return; }
        var st = ev.target.matches && ev.target.matches('[data-status]') ? ev.target.value : null;
        if (st) { document.querySelectorAll('[data-status-mirror]').forEach(function (x) { x.value = st; }); }
        var park = f.querySelector('[data-park-until]');
        if (park) { document.querySelectorAll('[data-park-mirror]').forEach(function (x) { x.value = park.value; }); }
        var parked = f.querySelector('input[type="radio"][name="status"][value="parked"]');
        var out = f.querySelector('[data-saved]') || (f.parentNode && f.parentNode.querySelector('[data-saved]'));
        var clsChange = ev.target && (ev.target.name === 'type' || ev.target.name === 'tags[]');
        var clsSnap = null;
        if (clsChange) {
          clsSnap = ixClsSnap(f, ev.target.name === 'type' ? ev.target.value : '');
          paintCls();
          if (ev.target.name === 'type') { ixPaintListType(ev.target.value); ixClearReason(); }
        }
        /* Parkerad utan datum: menyn står kvar med datumfältet öppet, sparas när datumet väljs (#1109). */
        if (parked && parked.checked && park && !park.value && ev.target && ev.target.name === 'status') { return; }
        if (parked && parked.checked && park && !park.value) {
          ixStatusShow(f);
          showNote('Parkerad kräver ett datum.');
          if (out) { out.textContent = 'Parkerad kräver ett datum.'; }
          return;
        }
        if (out) { out.textContent = 'Sparar…'; }
        if (f.dataset.autosave === 'reload') { f.submit(); return; }
        var leave = null;
        var isStatus = !!(f.classList.contains('ix-headform') && ev.target && ev.target.name === 'status');
        var statusVal = isStatus ? ev.target.value : null;
        if (f.classList.contains('ix-headform') && ev.target && (ev.target.name === 'status' || ev.target.name === 'assignee')) {
          leave = ixLeaveNow(ixOpenThreadId(f), ixHeadStatus(), ixHeadPark(), ixHeadAssignee());
        }
        var url = f.getAttribute('action') || '';
        fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'format=json', { method: 'POST', body: new FormData(f), headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
          .then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
          .then(function (x) {
            var row = x[1] && x[1].row;
            var savedOk = x[0] && x[1].ok !== false;
            if (!savedOk) {
              if (clsSnap) { ixClsRestore(clsSnap); }
              if (leave) { leave.restore(); }
              if (isStatus) { ixStatusShow(f); }
              var err = (x[1] && (x[1].error || x[1].message)) || 'Kunde inte spara';
              showNote(err);
              if (out) { out.textContent = err; }
              return;
            }
            if (isStatus) { ixStatusSaved(f, statusVal); }
            if (clsSnap && ev.target && ev.target.name === 'type') { f.dataset.prevType = ev.target.value; }
            if (clsSnap && ev.target && ev.target.name === 'tags[]') { f.dataset.prevTags = ixTagState(f); }
            if (leave && leave.removed) { ixCountsFor(new URL(location.href)); }
            if (row && row.spam) { ixSpamLeave(row.thread || ixOpenThreadId(f)); }
            if (row && row.learn && row.undo) { learnToast(out, row); return; }
            if (!out) { return; }
            out.textContent = '✓ Sparat';
            setTimeout(function () { if (out.textContent === '✓ Sparat') { out.textContent = ''; } }, 2500);
          })
          .catch(function () {
            if (clsSnap) { ixClsRestore(clsSnap); }
            if (leave) { leave.restore(); }
            if (isStatus) { ixStatusShow(f); }
            showNote('Kunde inte spara.');
            if (out) { out.textContent = 'Kunde inte spara.'; }
          });
      });
    });
    var c = root.querySelector('#ix-composer');
    if (c && ixFresh('bound', c)) {
      var ta = c.querySelector('textarea'), sb = c.querySelector('[data-savebtn]');
      function sendLabel() {
        var n = c.querySelector('input[name=kind]:checked') && c.querySelector('input[name=kind]:checked').value === 'note';
        if (n) { return 'Spara anteckning'; }
        var face = c.querySelector('input[name=status_after]:checked');
        var map = { closed: 'Skicka och stäng', open: ixCopy('Skicka som öppet', 'Skicka och låt ärendet vara öppet'), parked: ixCopy('Skicka som parkerat', 'Skicka och pausa') };
        return map[face ? face.value : 'closed'] || 'Skicka och stäng';
      }
      var ccBtn = c.querySelector('[data-cc]'), cc = c.querySelector('input[name=cc]');
      if (ccBtn && cc) {
        ccBtn.addEventListener('click', function () { cc.hidden = !cc.hidden; if (!cc.hidden) { cc.focus(); } });
      }
      function noteMode() {
        return c.querySelector('input[name=kind]:checked') && c.querySelector('input[name=kind]:checked').value === 'note';
      }
      function sendSplit() {
        return c.querySelector('.ix-cfoot .ix-split');
      }
      function markSendBusy(busy, note) {
        var split = sendSplit();
        if (busy) {
          c.setAttribute('data-busy', '1');
          if (sb) {
            sb.setAttribute('aria-busy', 'true');
            sb.textContent = note ? 'Sparar…' : 'Skickar…';
            setTimeout(function () { sb.disabled = true; }, 0);
          }
          c.querySelectorAll('.ix-car').forEach(function (b) { b.disabled = true; });
          if (split) { split.classList.add('is-busy'); }
        } else {
          c.removeAttribute('data-busy');
          if (sb) {
            sb.removeAttribute('aria-busy');
            sb.disabled = c.getAttribute('data-no-mail') === '1' && !noteMode();
            sb.textContent = sendLabel();
          }
          if (split) { split.classList.remove('is-busy'); }
          syncSend();
        }
      }
      function syncSend() {
        var blocked = c.getAttribute('data-no-mail') === '1' && !noteMode();
        if (sb) { sb.disabled = blocked; }
        c.querySelectorAll('.ix-car').forEach(function (b) { b.disabled = blocked; });
      }
      syncSend();
      c.addEventListener('submit', function (ev) {
        if (c.getAttribute('data-busy') === '1' || (c.getAttribute('data-no-mail') === '1' && !noteMode())) {
          ev.preventDefault();
          return;
        }
        var note = noteMode();
        var face = c.querySelector('input[name=status_after]:checked');
        var date = c.querySelector('[data-send-park]');
        var out = c.querySelector('[data-saved]');
        if (!note && face && face.value === 'parked' && date && !date.value) {
          ev.preventDefault();
          showNote('Parkerad kräver ett datum.');
          if (out) { out.textContent = 'Parkerad kräver ett datum.'; }
          var m = document.getElementById('ix-sd');
          if (m) { closeMenus(m); ixMenuShow(m); }
          return;
        }
        ev.preventDefault();
        var fd = new FormData(c);
        var filesInput = c.querySelector('[data-ix-files]');
        if (window.flowInkorgReplyFiles && filesInput) {
          var packed = window.flowInkorgReplyFiles.install(fd, filesInput);
          if (!packed || !packed.ok) {
            var fileErr = (packed && packed.error) ? packed.error : 'Bilagorna kunde inte följa med. Inget skickades.';
            showNote(fileErr);
            if (out) { out.textContent = fileErr; }
            return;
          }
        }
        markSendBusy(true, note);
        var sub = ev.submitter;
        if (sub && sub.name) { fd.set(sub.name, sub.value); }
        var doSend = !!(sub && sub.name === 'do' && sub.value === 'send' && !note);
        var sendFace = face ? face.value : 'closed';
        var actionUrl = c.getAttribute('action') || '';
        fetch(actionUrl + (actionUrl.indexOf('?') < 0 ? '?' : '&') + 'format=json', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
          .then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
          .then(function (x) {
            var savedOk = x[0] && x[1] && x[1].ok !== false;
            if (!savedOk) {
              markSendBusy(false);
              var err = (x[1] && (x[1].error || x[1].message)) || (doSend ? 'Kunde inte skicka.' : 'Kunde inte spara');
              showNote(err);
              if (out) { out.textContent = err; }
              return;
            }
            var sentMsg = '';
            if (doSend) {
              var row = (x[1] && x[1].row) || {};
              var toEl = c.querySelector('[data-reply-to]');
              var fallbackTo = '';
              if (toEl) {
                fallbackTo = String(toEl.textContent || '').replace(/^Till:\s*/, '').replace(/\s*\(saknar mejl\)\s*$/, '').trim();
                if (fallbackTo === '—') { fallbackTo = ''; }
              }
              sentMsg = window.flowInkorgReplySentNotice ? window.flowInkorgReplySentNotice(row, fallbackTo) : ('Skickat till ' + (row.to || fallbackTo || 'mottagaren'));
              if (window.flowInkorgReplyComposerClear) {
                window.flowInkorgReplyComposerClear(c, sessionStorage);
              } else if (window.flowInkorgReplyDraftClear) {
                var threadEl = c.querySelector('input[name=thread]');
                window.flowInkorgReplyDraftClear(sessionStorage, threadEl ? threadEl.value : '');
              }
              if (out) { out.textContent = sentMsg; }
              showSent(sentMsg);
            }
            var sendPark = c.querySelector('[data-send-park]');
            var sendLeave = doSend ? ixLeaveNow(ixOpenThreadId(c), sendFace, sendFace === 'parked' && sendPark ? sendPark.value : '', ixHeadAssignee()) : null;
            if (sendLeave && sendLeave.removed) { ixCountsFor(new URL(location.href)); return; }
            if (doSend && sendFace === 'closed' && !sendLeave) {
              if (sentMsg && window.flowInkorgReplyToastSave) { window.flowInkorgReplyToastSave(sessionStorage, sentMsg); }
              var leave = new URL(location.href);
              leave.searchParams.delete('id');
              location.href = leave.pathname + '?' + leave.searchParams.toString();
              return;
            }
            var here = new URL(location.href);
            Object.keys(ixMem).forEach(function (k) { delete ixMem[k]; });
            // Ett nytt försök innan full omladdning (fynd 8, #766). ixPending är borta efter ett misslyckat anrop.
            ixLoadThread(here, true).then(function (j) { ixPaintThread(j, here, true); }).catch(function () {
              return ixLoadThread(here, true).then(function (j) { ixPaintThread(j, here, true); });
            }).catch(function () {
              if (sentMsg && window.flowInkorgReplyToastSave) { window.flowInkorgReplyToastSave(sessionStorage, sentMsg); }
              location.reload();
            });
          })
          .catch(function () {
            markSendBusy(false);
            var fail = doSend ? 'Kunde inte skicka.' : 'Kunde inte spara.';
            showNote(fail);
            if (out) { out.textContent = fail; }
          });
      });
      if (window.flowInkorgBindReplyDraft) {
        window.flowInkorgBindReplyDraft(c, sessionStorage);
        if (ta && ta.value) {
          try { ta.dispatchEvent(new Event('input', { bubbles: true })); } catch (e) {}
        }
      }
      c.querySelectorAll('input[name=kind]').forEach(function (r) {
        r.addEventListener('change', function () {
          var n = c.querySelector('input[name=kind]:checked').value === 'note';
          c.classList.toggle('is-note', n);
          ta.placeholder = n ? 'Intern anteckning – syns bara för kollegor…' : (ta.getAttribute('data-reply-ph') || 'Skriv ett svar till kunden…');
          sb.textContent = sendLabel();
          syncSend();
        });
      });
      c.querySelectorAll('input[name=status_after]').forEach(function (r) {
        r.addEventListener('change', function () {
          sb.textContent = sendLabel();
          if (r.value !== 'parked') { var m = document.getElementById('ix-sd'); if (m) { m.hidden = true; } }
        });
      });
      root.querySelectorAll('.ix-dl form, .ix-dl button').forEach(function (el) {
        if (!ixFresh('draftBusy', el)) { return; }
      });
      root.querySelectorAll('.ix-dl form').forEach(function (f) {
        f.addEventListener('submit', function (ev) {
          if (f.getAttribute('data-busy') === '1') { ev.preventDefault(); return; }
          f.setAttribute('data-busy', '1');
          var box = f.closest('.ix-dl');
          if (!box) { return; }
          box.querySelectorAll('button').forEach(function (btn) {
            btn.setAttribute('aria-busy', 'true');
            setTimeout(function () { btn.disabled = true; }, 0);
          });
        });
      });
      root.querySelectorAll('[data-edit-draft]').forEach(function (b) {
        b.addEventListener('click', function () {
          var msg = b.closest('.ix-msg');
          ta.value = msg.querySelector('[data-draft-body]').textContent;
          if (window.flowInkorgReplyDraftWrite) {
            var threadEl = c.querySelector('input[name=thread]');
            window.flowInkorgReplyDraftWrite(sessionStorage, threadEl ? threadEl.value : '', ta.value);
          }
          c.querySelector('[data-replace]').value = b.dataset.editDraft;
          cc.value = b.dataset.cc || '';
          if (cc.value) { cc.hidden = false; }
          var reply = c.querySelector('input[name=kind][value=reply]');
          if (reply) { reply.checked = true; reply.dispatchEvent(new Event('change', { bubbles: true })); }
          ta.focus();
        });
      });
    }
    ixNewCaseBind();
    if (window.flowInkorgSwipeBind) { window.flowInkorgSwipeBind(); }
    /* Efter varje partiell rendering: skrivläget räknas om (utkast från föregående ärende får inte ligga kvar). */
    if (window.flowIxSyncWriting) { window.flowIxSyncWriting(); }
  }
  window.flowIxBind = flowIxBind;
  var emptyConv = '<section class="ix-conv" id="ix-conv" aria-label="Ärende"><div class="ix-cmain"><div class="empty ix-empty"><p>Inget ärende valt.</p><p class="ix-empty-hint">Välj ett mejl i listan så visas det här.</p></div></div><aside class="ix-cust ix-side ix-cust-empty" aria-label="' + ixCopy('Kund', 'Kontakt') + '"><h3>' + ixCopy('Kund', 'Kontakt') + '</h3><p class="ix-muted">' + ixCopy('Ingen kund vald.', 'Ingen kontakt vald.') + '</p></aside></section>';
  var ixMem = Object.create(null);
  var ixLists = Object.create(null);
  var ixPending = Object.create(null);
  var ixQueue = [];
  var ixFlight = 0;
  var ixNav = window.flowInkorgNavCreate();
  var ixCountsTimer = 0;
  var ixPumpTimer = 0;
  var ixCtrl = null;
  function ixIsAbort(err) {
    return !!(err && (err.name === 'AbortError' || err.code === 20));
  }
  function ixAbort() {
    if (ixCtrl) {
      try { ixCtrl.abort(); } catch (e) {}
    }
    ixCtrl = null;
    ixQueue = [];
    ixPending = Object.create(null);
  }
  function ixAbortMore() {
    if (ixMoreCtrl) {
      try { ixMoreCtrl.abort(); } catch (e) {}
    }
    ixMoreCtrl = null;
  }
  function ixCancelFlight() {
    window.flowInkorgNavBump(ixNav);
    ixFlight = ixNav.flight;
    ixAbort();
    ixAbortMore();
    var box = document.getElementById('ix');
    if (box) { box.removeAttribute('aria-busy'); }
    ixBgRelease();
  }
  function ixSignal() {
    if (!ixCtrl) { ixCtrl = new AbortController(); }
    return ixCtrl.signal;
  }
  function ixRev(url) {
    var id = url.searchParams.get('id') || '';
    var card = ixCard(id);
    return card ? (card.getAttribute('data-ix-rev') || '') : '';
  }
  function ixMemKey(url) {
    return (url.searchParams.get('box') || '') + '\n' + (url.searchParams.get('id') || '') + '\n' + ixRev(url);
  }
  function ixCard(id) {
    var cards = document.querySelectorAll('#ix-items-wrap .ix-it');
    for (var i = 0; i < cards.length; i++) {
      if (cards[i].getAttribute('data-ix-id') === id) { return cards[i]; }
    }
    return null;
  }
  function ixOptimisticRead(id) {
    if (!id) { return; }
    var card = ixCard(id);
    if (card && card.getAttribute('data-ix-unread') !== '1') { return; }
    if (card) {
      if (window.flowIxSetUnread) { window.flowIxSetUnread(card, false); }
      else { card.classList.remove('is-unread'); card.setAttribute('data-ix-unread', '0'); }
    }
    var undo = function () {
      if (!card) { return; }
      if (window.flowIxSetUnread) { window.flowIxSetUnread(card, true); }
      else { card.classList.add('is-unread'); card.setAttribute('data-ix-unread', '1'); }
    };
    var req = window.flowIxPost
      ? window.flowIxPost({ action: 'inkorg.read', thread: id, read: '1' })
      : Promise.resolve({ ok: false });
    req.then(function (res) { if (!res || !res.ok) { undo(); } }).catch(undo);
  }
  function ixCounts(counts, unread) {
    if (counts && typeof counts === 'object') {
      Object.keys(counts).forEach(function (id) {
        var text = window.flowInkorgCountText ? window.flowInkorgCountText(counts[id]) : (typeof counts[id] === 'number' ? String(counts[id]) : null);
        if (text === null) { return; }
        document.querySelectorAll('[data-ix-count]').forEach(function (el) {
          if (el.getAttribute('data-ix-count') === id) { el.textContent = text; }
        });
      });
    }
    if (typeof unread !== 'number' || unread < 0) { return; }
    var tab = document.querySelector('nav.tabs a.tab.is-on');
    if (!tab) { return; }
    var badge = tab.querySelector('.tab-count');
    if (!unread) {
      if (badge) { badge.remove(); }
      return;
    }
    if (!badge) {
      tab.appendChild(document.createTextNode(' '));
      badge = document.createElement('span');
      badge.className = 'tab-count';
      tab.appendChild(badge);
    }
    badge.textContent = String(unread);
    badge.setAttribute('aria-label', unread + ' olästa');
  }
  var ixCountHold = null;
  var ixCountByBox = Object.create(null);
  var ixMoreCtrl = null;
  function ixAddressBox(url) {
    var box = window.flowInkorgAddressBox ? window.flowInkorgAddressBox(url.searchParams) : (url.searchParams.get('box') || '');
    if (box) { return box; }
    var ix = document.getElementById('ix');
    return ix ? (ix.getAttribute('data-ix-box') || '') : '';
  }
  function ixCountBoxNow() {
    var loc = '';
    var dom = '';
    try { loc = ixAddressBox(new URL(location.href)); } catch (e) {}
    var ix = document.getElementById('ix');
    if (ix) { dom = ix.getAttribute('data-ix-box') || ''; }
    return { gen: window.__ixCountGen || 0, locationBox: loc, domBox: dom };
  }
  function ixScopeKey(scope) {
    if (window.flowInkorgScopeKey) { return window.flowInkorgScopeKey(scope); }
    scope = String(scope || '').toLowerCase();
    return scope === 'egna' || scope === 'mina' ? 'egna' : 'allas';
  }
  function ixCountScope(url) {
    var scope = '';
    try { scope = (url && url.searchParams && url.searchParams.get('scope')) || ''; } catch (e) {}
    if (!scope) {
      try { scope = new URL(location.href).searchParams.get('scope') || ''; } catch (e2) {}
    }
    return ixScopeKey(scope);
  }
  function ixSaveBoxCounts(box, scope, counts, unread) {
    if (!box || !window.flowInkorgCountsHaveNumbers || !window.flowInkorgCountsHaveNumbers(counts)) { return; }
    var key = window.flowInkorgCountCacheKey ? window.flowInkorgCountCacheKey(box, scope) : (box + '\n' + scope);
    ixCountByBox[key] = { box: box, counts: counts, unread: unread };
  }
  function ixBlankCounts() {
    document.querySelectorAll('[data-ix-count]').forEach(function (el) {
      el.textContent = '…';
      el.setAttribute('aria-busy', 'true');
    });
  }
  function ixCountsRemember(box, counts, unread, decision, scope) {
    if (decision.paint || decision.hold) {
      ixCountHold = { gen: window.__ixCountGen || 0, box: box, counts: counts, unread: unread };
    }
    if (decision.paint) {
      ixSaveBoxCounts(box, scope || ixCountScope(null), counts, unread);
      ixCounts(counts, unread);
    }
  }
  function ixCountsRepaint() {
    if (!ixCountHold || ixCountHold.gen !== (window.__ixCountGen || 0)) { return; }
    var decision = window.flowInkorgCountsDecision
      ? window.flowInkorgCountsDecision({ gen: ixCountHold.gen, box: ixCountHold.box, left: 0 }, ixCountBoxNow(), { fresh: 1, counts: ixCountHold.counts, box: ixCountHold.box })
      : { paint: true };
    if (decision.paint) { ixCounts(ixCountHold.counts, ixCountHold.unread); }
  }
  function ixCountsSoon() {
    if (document.visibilityState === 'hidden') { return; }
    if (ixCountsTimer) { return; }
    ixCountsTimer = setTimeout(function () {
      ixCountsTimer = 0;
      var url;
      try { url = new URL(location.href); } catch (e) { return; }
      if (url.searchParams.get('p') !== 'inkorg') { return; }
      ixCountsFor(url);
    }, 0);
  }
  function ixBgHold() {
    if (!window.flowBackground) { return true; }
    if (window.__ixBg) { return true; }
    var ctrl = window.flowBackground.take();
    if (!ctrl) { return false; }
    window.__ixBg = ctrl;
    return true;
  }
  function ixBgRelease() {
    if (ixFlight > 0 || ixQueue.length) { return; }
    if (window.__ixBg && window.flowBackground) { window.flowBackground.release(window.__ixBg); }
    window.__ixBg = null;
  }
  function ixPump() {
    if (ixFlight >= 1 || !ixQueue.length) { return; }
    var job = ixQueue.shift();
    var epoch = window.flowInkorgNavStart(ixNav);
    if (epoch === false) {
      ixQueue.unshift(job);
      ixFlight = ixNav.flight;
      if (!ixPumpTimer) {
        ixPumpTimer = setTimeout(function () { ixPumpTimer = 0; ixPump(); }, 30);
      }
      return;
    }
    ixFlight = ixNav.flight;
    Promise.resolve().then(function () {
      if (epoch !== ixNav.epoch) { return; }
      return job();
    }).then(function () {}, function () {}).then(function () {
      if (!window.flowInkorgNavFinish(ixNav, epoch)) { return; }
      ixFlight = ixNav.flight;
      ixBgRelease();
      ixPump();
    });
  }
  function ixLoadThread(url, interactive) {
    var key = ixMemKey(url);
    var rev = ixRev(url);
    if (ixMem[key] && typeof ixMem[key].html === 'string' && (!rev || !ixMem[key].rev || ixMem[key].rev === rev)) { return Promise.resolve(ixMem[key]); }
    if (ixPending[key]) { return ixPending[key]; }
    var req = new URL(url.href);
    req.searchParams.set('ix_part', 'thread');
    req.searchParams.set('ix_open', req.searchParams.get('id') || '');
    if (rev) { req.searchParams.set('ix_rev', rev); }
    var headers = { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' };
    if (interactive) { headers['X-Flow-Interactive'] = '1'; }
    else { headers.Purpose = 'prefetch'; }
    var ctrl = ixSignal();
    var mine = ixCtrl;
    var timer = setTimeout(function () {
      if (ixCtrl === mine && mine) {
        try { mine.abort(); } catch (e) {}
      }
    }, 10000);
    var p = fetch(req.pathname + '?' + req.searchParams.toString(), { signal: ctrl, headers: headers, credentials: 'same-origin' })
      .then(function (r) {
        return r.text().then(function (text) {
          var parsed = null;
          if (text && String(text).trim()) {
            try { parsed = JSON.parse(text); } catch (e) { parsed = null; }
          }
          if (!r.ok) {
            var status = new Error('status');
            status.diag = (parsed && parsed.diag) || 'status';
            throw status;
          }
          if (!parsed) {
            var payload = new Error('payload');
            payload.diag = 'payload';
            throw payload;
          }
          return parsed;
        });
      })
      .then(function (j) {
        var revPlan = window.flowInkorgThreadRevDecision
          ? window.flowInkorgThreadRevDecision(ixRev(url), j)
          : null;
        function ixStoreLoaded(payload) {
          if (!interactive && window.flowInkorgCachePrefetch) {
            payload = window.flowInkorgCachePrefetch(payload);
          }
          ixMem[key] = payload;
          return payload;
        }
        if (revPlan) {
          if (revPlan.busy) { var busy = new Error('busy'); busy.busy = true; busy.diag = 'busy'; throw busy; }
          if (!revPlan.paint) { var bad = new Error('payload'); bad.diag = revPlan.diag || 'empty'; throw bad; }
          return ixStoreLoaded(j);
        }
        if (j && j.busy && !(j.html && String(j.html).trim())) { var busy2 = new Error('busy'); busy2.busy = true; busy2.diag = 'busy'; throw busy2; }
        if (!j || j.ok === false || typeof j.html !== 'string' || !String(j.html).trim()) {
          var empty = new Error('payload');
          empty.diag = (j && j.diag) || 'empty';
          throw empty;
        }
        return ixStoreLoaded(j);
      })
      .catch(function (err) {
        if (ixIsAbort(err) && ixCtrl === mine) {
          var timeout = new Error('timeout');
          timeout.timeout = true;
          timeout.diag = 'timeout';
          throw timeout;
        }
        throw err;
      })
      .finally(function () { clearTimeout(timer); delete ixPending[key]; });
    ixPending[key] = p;
    return p;
  }
  function ixPrefetch(url) {
    var id = url.searchParams.get('id') || '';
    var key = ixMemKey(url);
    if (id === '' || (ixMem[key] && typeof ixMem[key].html === 'string') || ixPending[key] || ixFlight >= 1 || ixQueue.length >= 1 || !ixBgHold()) { return; }
    ixQueue.push(function () {
      if (ixMem[key]) { return Promise.resolve(); }
      return ixLoadThread(url);
    });
    ixPump();
  }
  function ixPrefetchTop() {
    var addressed = window.flowInkorgThreadRequest ? window.flowInkorgThreadRequest(location.href) : null;
    if (addressed && addressed.id) {
      try { ixPrefetch(new URL(location.href)); } catch (e) {}
      return;
    }
    var links = document.querySelectorAll('#ix-items-wrap .ix-it a.item-main');
    var n = 0;
    for (var i = 0; i < links.length && n < 1; i++) {
      var u;
      try { u = new URL(links[i].href, location.href); } catch (e) { continue; }
      if (!u.searchParams.get('id')) { continue; }
      ixPrefetch(u);
      n++;
    }
  }
  function ixStoreThread(payload, url) {
    if (!payload || !payload.id || typeof payload.html !== 'string') { return; }
    var threadUrl;
    try { threadUrl = new URL(url.href); } catch (e) { return; }
    threadUrl.searchParams.set('id', payload.id);
    threadUrl.searchParams.delete('ix_part');
    threadUrl.searchParams.delete('ix_warm');
    ixMem[ixMemKey(threadUrl)] = payload;
  }
  function ixWarm() {
    if (document.visibilityState === 'hidden') { return; }
    var url;
    try { url = new URL(location.href); } catch (e) { return; }
    if (url.searchParams.get('p') !== 'inkorg') { return; }
    if (!(url.searchParams.get('id') || '')) { return; }
    ixLoadThread(url, false);
  }
  /*
   * Dator: visa översta ärendet direkt så att tråden och KUND-panelen är fyllda.
   * Samma läsning som förhämtningen (ix_part=thread, Purpose: prefetch). Adressen
   * ändras inte och ärendet markeras aldrig som läst; det gör bara ett eget klick.
   * Bara från 1024 px där lista och tråd står bredvid varandra; under det döljer
   * ett öppet ärende listan, så platta och mobil visar listan som förut.
   */
  var ixAutoSeq = 0;
  var ixAutoTimer = 0;
  var ixAutoDelays = [700, 1800, 4000];
  function ixAutoOpenTop(attempt) {
    attempt = attempt || 0;
    if (!window.matchMedia || !window.matchMedia('(min-width: 1024px)').matches) { return; }
    var box = document.getElementById('ix');
    if (!box || box.classList.contains('is-open')) { return; }
    try { if (new URL(location.href).searchParams.get('id')) { return; } } catch (e) { return; }
    var link = document.querySelector('#ix-items-wrap .ix-it a.item-main');
    if (!link) { box.setAttribute('data-ix-auto', 'tom'); return; }
    var url;
    try { url = new URL(link.href, location.href); } catch (e) { return; }
    var id = url.searchParams.get('id') || '';
    if (!id) { return; }
    var epoch = ixNav.epoch;
    var seq = ++ixAutoSeq;
    if (ixAutoTimer) { clearTimeout(ixAutoTimer); ixAutoTimer = 0; }
    box.setAttribute('data-ix-auto', attempt ? 'igen' : 'hamtar');
    function still() {
      var now = document.getElementById('ix');
      var asked = '';
      try { asked = new URL(location.href).searchParams.get('id') || ''; } catch (e) {}
      if (seq !== ixAutoSeq || !now || now.classList.contains('is-open') || asked !== '') { return null; }
      if (epoch !== ixNav.epoch) { return null; }
      var top = document.querySelector('#ix-items-wrap .ix-it a.item-main');
      if (!top || top.href !== link.href) { return null; }
      return now;
    }
    ixLoadThread(url, false).then(function (j) {
      var now = still();
      if (!now) { return; }
      if (!j || !j.id || typeof j.html !== 'string') { now.setAttribute('data-ix-auto', 'tomt'); return; }
      var copy = {};
      for (var k in j) { if (Object.prototype.hasOwnProperty.call(j, k)) { copy[k] = j[k]; } }
      copy.read_on_open = false;
      copy.mark_read = false;
      ixPaintThread(copy, url, true);
      now = document.getElementById('ix');
      if (now) { now.setAttribute('data-ix-auto', 'ok'); }
    }).catch(function (err) {
      // Avbruten, upptagen eller långsam hämtning vid första inladdningen: försök igen.
      // Ett listbyte, ett eget klick eller en ny adress stoppar försöken (still()).
      var now = document.getElementById('ix');
      var diag = (err && (err.diag || err.name)) || 'fel';
      if (now) { now.setAttribute('data-ix-auto', 'fel:' + diag); }
      if (attempt >= ixAutoDelays.length) { return; }
      ixAutoTimer = setTimeout(function () {
        ixAutoTimer = 0;
        if (seq !== ixAutoSeq) { return; }
        var box2 = document.getElementById('ix');
        if (!box2 || box2.classList.contains('is-open')) { return; }
        var top = document.querySelector('#ix-items-wrap .ix-it a.item-main');
        if (!top || top.href !== link.href) { return; }
        ixAutoOpenTop(attempt + 1);
      }, ixAutoDelays[attempt]);
    });
  }
  function ixApplyList(j, url) {
    ixAbort();
    ixMem = Object.create(null);
    var wrap = document.getElementById('ix-items-wrap');
    if (wrap && typeof j.html === 'string') { wrap.innerHTML = j.html; }
    var view = (j.view || url.searchParams.get('view') || '');
    var scope = url.searchParams.get('scope') || 'allas';
    var range = document.getElementById('ix-range');
    if (range && typeof j.range === 'string') {
      range.textContent = j.range;
      if (j.box) { range.setAttribute('data-ix-box', j.box); }
      if (view) { range.setAttribute('data-ix-view', view); }
    }
    if (j.counts && window.flowInkorgCountsHaveNumbers && window.flowInkorgCountsHaveNumbers(j.counts)
      && !(window.flowInkorgZeroUnverified && window.flowInkorgZeroUnverified(j.counts, j.counts_fresh, j.total))) {
      ixSaveBoxCounts(j.box || url.searchParams.get('box') || '', scope, j.counts, typeof j.unread === 'number' ? j.unread : -1);
      ixCounts(j.counts, typeof j.unread === 'number' ? j.unread : -1);
    }
    if (j.thread) { ixStoreThread(j.thread, url); }
    var ixCountsAsked = false;
    if (!Object.prototype.hasOwnProperty.call(j, 'thread')) {
      if (j.counts_fresh && j.counts) { ixPrefetchTop(); }
      else { ixCountsFor(url); ixCountsAsked = true; }
      ixWarm();
    }
    /* Byte Egna/Alla: svaret räknar bara den här vyn, så hämta alla flikars tal för nya scopet (GET, inga skrivningar). */
    var ixPrevScopeEl = document.querySelector('.ix-types a.chip.is-on[data-ix-scope]');
    var ixPrevScope = ixPrevScopeEl ? (ixPrevScopeEl.getAttribute('data-ix-scope') || '') : '';
    if (ixPrevScope && ixPrevScope !== scope && !ixCountsAsked) { ixCountsFor(url); }
    var title = document.querySelector('#ix-list .crm-section-title');
    if (title && j.title) { title.textContent = j.title; }
    if (window.flowIxNdSub) { window.flowIxNdSub(typeof j.total === 'number' ? j.total : null, j.title || ''); }
    document.querySelectorAll('[data-ix-view]').forEach(function (el) {
      var on = el.getAttribute('data-ix-view') === view;
      el.classList.toggle('is-on', on);
      if (on) { el.setAttribute('aria-current', 'page'); } else { el.removeAttribute('aria-current'); }
    });
    document.querySelectorAll('.ix-views a.ix-v, .ixs a.ix-v').forEach(function (el) {
      var u;
      try { u = new URL(el.href, location.href); } catch (e) { return; }
      var on = (u.searchParams.get('view') || '') === view;
      el.classList.toggle('is-on', on);
      if (on) { el.setAttribute('aria-current', 'page'); } else { el.removeAttribute('aria-current'); }
    });
    ixMarkScope(scope);
    ixMarkQueue(url.searchParams.get('ko') || '');
    ixSyncScopeHrefs(url);
    var ix = document.getElementById('ix');
    if (ix) {
      ix.classList.remove('is-open');
      ix.removeAttribute('data-ix-open');
      if (j.box) { ix.setAttribute('data-ix-box', j.box); }
      if (view) { ix.setAttribute('data-ix-view', view); }
    }
    var conv = document.getElementById('ix-conv');
    if (conv) { conv.outerHTML = emptyConv; }
    var form = document.querySelector('#ix-list form.ix-lhead');
    if (form) {
      var v = form.querySelector('input[name=view]');
      if (v) { v.value = view; }
      var s = form.querySelector('input[name=scope]');
      if (s) { s.value = scope; }
      var q = form.querySelector('input[name=q]');
      if (q) { q.value = url.searchParams.get('q') || ''; }
      var b = form.querySelector('input[name=box]');
      var formBox = j.box || url.searchParams.get('box') || '';
      if (b && formBox) { b.value = formBox; }
    }
    document.querySelectorAll('#ix-items-wrap .ix-it').forEach(function (el) { el.classList.remove('is-on'); });
    var list = document.getElementById('ix-list');
    if (list) { list.setAttribute('data-ix-q', url.searchParams.get('q') || ''); }
    if (window.flowInkorgSwipeBind) { window.flowInkorgSwipeBind(); }
    ixRememberList(url);
    ixAutoOpenTop();
  }
  function ixMarkScope(scope) {
    scope = ixScopeKey(scope);
    ixMarkEgnaFallback(scope);
    document.querySelectorAll('.ix-types a.chip[data-ix-scope]').forEach(function (el) {
      var on = (el.getAttribute('data-ix-scope') || 'allas') === scope;
      el.classList.toggle('is-on', on);
    });
  }
  /* Egna utan känd person visar Alla. Raden följer med vid varje listbyte, inte bara vid omladdning. */
  function ixMarkEgnaFallback(scope) {
    document.querySelectorAll('[data-ix-egna-fallback]').forEach(function (el) {
      var unknown = el.getAttribute('data-ix-egna-unknown') === '1';
      if (scope === 'egna' && unknown) { el.removeAttribute('hidden'); } else { el.setAttribute('hidden', ''); }
    });
  }
  function ixMarkQueue(ko) {
    document.querySelectorAll('a[data-ix-queue]').forEach(function (el) {
      var on = (el.getAttribute('data-ix-queue') || '') === ko && ko !== '';
      el.classList.toggle('is-on', on);
      if (on) { el.setAttribute('aria-current', 'page'); }
      else { el.removeAttribute('aria-current'); }
    });
  }
  function ixSyncScopeHrefs(url) {
    if (!window.flowInkorgScopeHref || !url) { return; }
    var base = url.pathname + url.search;
    document.querySelectorAll('a[data-ix-scope]').forEach(function (el) {
      el.setAttribute('href', window.flowInkorgScopeHref(base, el.getAttribute('data-ix-scope') || 'allas'));
    });
    /* Flikarna (Inkorg … Historik) behåller vald Egna/Alla efter ett listbyte i JS. */
    var cur = url.searchParams ? url.searchParams.get('scope') : '';
    if (cur !== 'egna' && cur !== 'allas') { return; }
    document.querySelectorAll('#ix a.smart-tile[data-ix-view]').forEach(function (el) {
      try {
        var t = new URL(el.getAttribute('href') || '', location.href);
        if (t.searchParams.get('scope') === cur) { return; }
        t.searchParams.set('scope', cur);
        el.setAttribute('href', t.pathname + t.search);
      } catch (e) {}
    });
  }
  function ixAppendPage(url) {
    if (!url) { return; }
    ixAbortMore();
    ixMoreCtrl = new AbortController();
    var signal = ixMoreCtrl.signal;
    var req = new URL(url.href);
    req.searchParams.set('p', 'inkorg');
    req.searchParams.set('ix_part', 'all');
    ixAsk(req);
    req.searchParams.delete('id');
    req.searchParams.delete('ix_open');
    var asked = ixAddressBox(req);
    if (asked) { req.searchParams.set('box', asked); }
    var askedView = req.searchParams.get('view') || '';
    fetch(req.pathname + '?' + req.searchParams.toString(), { signal: signal, headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-Flow-Interactive': '1' }, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) { throw new Error('status'); } return r.json(); })
      .then(function (j) {
        if (signal.aborted || !j || j.ok === false || typeof j.html !== 'string') { return; }
        var locBox = '';
        try { locBox = ixAddressBox(new URL(location.href)); } catch (e) {}
        if (window.flowInkorgResponseLive && !window.flowInkorgResponseLive(asked, j.box || '', locBox)) { return; }
        if (askedView && j.view && askedView !== j.view) { return; }
        var host = document.createElement('div');
        host.innerHTML = j.html;
        var list = document.querySelector('#ix-items-wrap ul.ix-items');
        if (!list) { ixApplyList(j, url); return; }
        host.querySelectorAll('li.ix-it').forEach(function (li) {
          var id = li.getAttribute('data-ix-id') || '';
          if (id && list.querySelector('[data-ix-id="' + id.replace(/"/g, '') + '"]')) { return; }
          list.appendChild(li);
        });
        var wrap = document.getElementById('ix-items-wrap');
        var oldNav = wrap ? wrap.querySelector('nav[aria-label="Sidor"]') : null;
        if (oldNav) { oldNav.remove(); }
        var newNav = host.querySelector('nav[aria-label="Sidor"]');
        if (newNav && wrap) { wrap.appendChild(newNav); }
        var shown = list.querySelectorAll('li.ix-it').length;
        var total = typeof j.total === 'number' ? j.total : shown;
        if (window.flowIxNdSub) { window.flowIxNdSub(total, ''); }
        var range = document.getElementById('ix-range');
        if (range && (!asked || range.getAttribute('data-ix-box') === asked)) {
          range.textContent = window.flowInkorgShownRange ? window.flowInkorgShownRange(shown, total) : String(shown);
          if (j.box) { range.setAttribute('data-ix-box', j.box); }
          if (j.view || askedView) { range.setAttribute('data-ix-view', j.view || askedView); }
        }
        ixRememberList(url);
        if (window.history && history.pushState) {
          history.pushState({ ix: 'list' }, '', url.pathname + url.search);
        }
        if (window.flowInkorgSwipeBind) { window.flowInkorgSwipeBind(); }
      })
      .catch(function (err) {
        if (ixIsAbort(err) || signal.aborted) { return; }
      });
  }
  function ixPageAnsvarig() {
    var ix = document.getElementById('ix');
    return ix ? (ix.getAttribute('data-ix-ansvarig') || '') : '';
  }
  function ixAsk(req) {
    return window.flowInkorgWithAnsvarig ? window.flowInkorgWithAnsvarig(req, ixPageAnsvarig()) : req;
  }
  function ixCountsFor(url) {
    if (!url) { return; }
    var req = new URL(url.href);
    req.searchParams.set('p', 'inkorg');
    req.searchParams.set('ix_part', 'counts');
    ixAsk(req);
    req.searchParams.delete('id');
    req.searchParams.delete('ix_open');
    var asked = ixAddressBox(req);
    if (asked) {
      req.searchParams.set('box', asked);
      req.searchParams.set('co', asked);
    }
    fetch(req.pathname + '?' + req.searchParams.toString(), { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || j.ok === false || !j.counts) { return; }
        var here = '';
        try { here = ixAddressBox(new URL(location.href)); } catch (e) {}
        if (asked && here && asked !== here) { return; }
        if (asked && j.box && asked !== j.box) { return; }
        if (window.flowInkorgCountsHaveNumbers && !window.flowInkorgCountsHaveNumbers(j.counts)) { return; }
        ixCounts(j.counts, typeof j.unread === 'number' ? j.unread : -1);
      })
      .catch(function () {});
  }
  function ixListUrlFromForm() {
    var form = document.querySelector('#ix-list form.ix-lhead');
    var url = new URL(location.href);
    url.searchParams.set('p', 'inkorg');
    url.searchParams.delete('id');
    url.searchParams.delete('ix_open');
    url.searchParams.delete('ix_part');
    url.searchParams.delete('sida');
    var ix = document.getElementById('ix');
    var box = ix ? (ix.getAttribute('data-ix-box') || '') : '';
    var view = ix ? (ix.getAttribute('data-ix-view') || '') : '';
    var scope = form ? (form.querySelector('input[name=scope]') || {}).value : '';
    var q = form ? (form.querySelector('input[name=q]') || {}).value : '';
    if (!box && form) { box = (form.querySelector('input[name=box]') || {}).value || ''; }
    if (!view && form) { view = (form.querySelector('input[name=view]') || {}).value || ''; }
    if (window.flowInkorgListQuery) {
      return new URL(url.pathname + '?' + window.flowInkorgListQuery({
        box: box || '',
        view: view || '',
        scope: scope || '',
        q: q || ''
      }), location.href);
    }
    if (box) { url.searchParams.set('box', box); }
    if (view) { url.searchParams.set('view', view); }
    url.searchParams.set('scope', ixScopeKey(scope));
    q = String(q || '').trim();
    if (q) { url.searchParams.set('q', q); } else { url.searchParams.delete('q'); }
    return url;
  }
  function ixListPartsFromUrl(url) {
    var ix = document.getElementById('ix');
    return {
      box: url.searchParams.get('box') || (ix ? (ix.getAttribute('data-ix-box') || '') : ''),
      view: url.searchParams.get('view') || (ix ? (ix.getAttribute('data-ix-view') || '') : ''),
      typ: url.searchParams.get('typ') || '',
      scope: url.searchParams.get('scope') || '',
      q: url.searchParams.get('q') || '',
      sida: url.searchParams.get('sida') || '',
      ko: url.searchParams.get('ko') || '',
      produkt: url.searchParams.get('produkt') || ''
    };
  }
  function ixDomParts() {
    var ix = document.getElementById('ix');
    var form = document.querySelector('#ix-list form.ix-lhead');
    var scopeEl = form ? form.querySelector('input[name=scope]') : null;
    var qEl = form ? form.querySelector('input[name=q]') : null;
    var sida = '';
    var ko = '';
    var produkt = '';
    var typ = '';
    try {
      var here = new URL(location.href);
      if (!here.searchParams.get('id')) { sida = here.searchParams.get('sida') || ''; }
      ko = here.searchParams.get('ko') || '';
      produkt = here.searchParams.get('produkt') || '';
      typ = here.searchParams.get('typ') || '';
    } catch (e) {}
    return {
      box: ix ? (ix.getAttribute('data-ix-box') || '') : '',
      view: ix ? (ix.getAttribute('data-ix-view') || '') : '',
      typ: typ,
      scope: scopeEl ? scopeEl.value : '',
      q: qEl ? qEl.value : '',
      sida: sida,
      ko: ko,
      produkt: produkt
    };
  }
  function ixRememberList(url) {
    var wrap = document.getElementById('ix-items-wrap');
    if (!wrap) { return; }
    var parts = url ? ixListPartsFromUrl(url) : ixDomParts();
    if (url) { parts.sida = url.searchParams.get('sida') || ''; }
    ixLists[window.flowInkorgListKey(parts)] = {
      html: wrap.innerHTML,
      range: (document.getElementById('ix-range') || {}).textContent || '',
      title: (document.querySelector('#ix-list .crm-section-title') || {}).textContent || ''
    };
  }
  function ixSyncListChrome(url, title) {
    var ix = document.getElementById('ix');
    var view = url.searchParams.get('view') || '';
    var scope = url.searchParams.get('scope') || 'allas';
    var box = url.searchParams.get('box') || (ix ? (ix.getAttribute('data-ix-box') || '') : '');
    if (ix) {
      if (view) { ix.setAttribute('data-ix-view', view); }
      if (box) { ix.setAttribute('data-ix-box', box); }
      ix.classList.remove('is-open');
      ix.removeAttribute('data-ix-open');
      ix.removeAttribute('aria-busy');
    }
    var form = document.querySelector('#ix-list form.ix-lhead');
    if (form) {
      var v = form.querySelector('input[name=view]');
      if (v) { v.value = view; }
      var s = form.querySelector('input[name=scope]');
      if (s) { s.value = scope; }
      var q = form.querySelector('input[name=q]');
      if (q) { q.value = url.searchParams.get('q') || ''; }
    }
    if (title) {
      var heading = document.querySelector('#ix-list .crm-section-title');
      if (heading) { heading.textContent = title; }
    }
    ixMarkScope(scope);
    ixMarkQueue(url.searchParams.get('ko') || '');
    ixSyncScopeHrefs(url);
    var list = document.getElementById('ix-list');
    if (list) { list.setAttribute('data-ix-q', url.searchParams.get('q') || ''); }
    document.querySelectorAll('[data-ix-view]').forEach(function (el) {
      var on = el.getAttribute('data-ix-view') === view;
      el.classList.toggle('is-on', on);
      if (on) { el.setAttribute('aria-current', 'page'); } else { el.removeAttribute('aria-current'); }
    });
  }
  function ixAppliedQ() {
    var list = document.getElementById('ix-list');
    return list ? String(list.getAttribute('data-ix-q') || '') : '';
  }
  function ixPerformBack(url, fromPop) {
    var asked = String(url.searchParams.get('q') || '');
    if (asked !== ixAppliedQ()) { return false; }
    var urlKey = window.flowInkorgListKey(ixListPartsFromUrl(url));
    var domKey = window.flowInkorgListKey(ixDomParts());
    var plan = window.flowInkorgBackPlan({
      hasId: (url.searchParams.get('id') || '') !== '',
      sameFilters: domKey === urlKey,
      hasCache: Object.prototype.hasOwnProperty.call(ixLists, urlKey),
      inbox: true
    });
    if (!plan.reveal) { return false; }
    window.__ixBg = null;
    if (window.flowBackground) { window.flowBackground.abort(); }
    window.flowInkorgNavBack(ixNav, plan);
    ixFlight = ixNav.flight;
    ixAbort();
    ixClearPending();
    ixWaitEnd();
    ixBgRelease();
    if (domKey !== urlKey) {
      var hit = ixLists[urlKey];
      if (hit) {
        var wrap = document.getElementById('ix-items-wrap');
        if (wrap) { wrap.innerHTML = hit.html; }
        var range = document.getElementById('ix-range');
        if (range) { range.textContent = hit.range || ''; }
        ixSyncListChrome(url, hit.title || '');
      }
    } else {
      ixSyncListChrome(url, '');
    }
    var conv = document.getElementById('ix-conv');
    if (conv) { conv.outerHTML = emptyConv; }
    document.querySelectorAll('#ix-items-wrap .ix-it').forEach(function (el) {
      el.classList.remove('is-on', 'is-loading');
      el.removeAttribute('aria-busy');
      var a = el.querySelector('a');
      if (a) { a.classList.remove('is-on'); a.removeAttribute('aria-current'); }
    });
    var box = document.getElementById('ix');
    if (box) { box.removeAttribute('aria-busy'); box.classList.remove('is-open'); }
    if (!fromPop && window.history && history.pushState) {
      history.pushState({ ix: 'list' }, '', url.pathname + url.search);
    }
    if (window.flowInkorgSwipeBind) { window.flowInkorgSwipeBind(); }
    return true;
  }
  function ixMeasureDeskHead() {
    if (!window.matchMedia || !window.matchMedia('(min-width: 1024px)').matches) { return; }
    var chrome = document.querySelector('header.chrome');
    if (!chrome || !chrome.getBoundingClientRect) { return; }
    var px = Math.round(chrome.getBoundingClientRect().height);
    if (px > 0 && document.body) {
      document.body.style.setProperty('--ix-desk-head', px + 'px');
    }
  }
  function ixHoldDeskScroll() {
    var plan = window.__ixDeskSnap;
    if (!plan || !plan.desktop) { return; }
    var list = document.getElementById('ix-list');
    if (list) { list.scrollTop = plan.listTop; }
    var y = window.pageYOffset || document.documentElement.scrollTop || 0;
    if (y !== plan.pageY && window.scrollTo) { window.scrollTo(0, plan.pageY); }
    if (!plan.convDone) {
      var conv = document.getElementById('ix-conv');
      if (conv && plan.convTop === 0) { conv.scrollTop = 0; }
      plan.convDone = true;
    }
    if (window.requestAnimationFrame) {
      requestAnimationFrame(function () {
        var again = window.__ixDeskSnap;
        if (!again || !again.desktop) { return; }
        var list2 = document.getElementById('ix-list');
        if (list2) { list2.scrollTop = again.listTop; }
        var y2 = window.pageYOffset || document.documentElement.scrollTop || 0;
        if (y2 !== again.pageY && window.scrollTo) { window.scrollTo(0, again.pageY); }
      });
    }
  }
  function ixPaintThread(j, url, fromPop) {
    var conv = document.getElementById('ix-conv');
    if (!conv || !j || typeof j.html !== 'string') { throw new Error('conv'); }
    var id = window.flowInkorgPaintId(url.searchParams.get('id') || '', (j && j.id) || '');
    ixWaitEnd();
    conv.outerHTML = j.html;
    ixHoldDeskScroll();
    var box = document.getElementById('ix');
    if (box) {
      box.classList.add('is-open');
      box.setAttribute('data-ix-open', id);
      box.removeAttribute('aria-busy');
    }
    ixMark(id);
    ixClearPending();
    flowIxBind(document.getElementById('ix'));
    var readCard = ixCard(id);
    var cardUnread = !!(readCard && readCard.getAttribute('data-ix-unread') === '1');
    var readPlan = window.flowInkorgOpenReadPlan
      ? window.flowInkorgOpenReadPlan(j, cardUnread)
      : { send: !!j.read_on_open, refetch: false };
    if (readPlan.send) { ixOptimisticRead(id); }
    if (!fromPop && window.history && history.pushState) { history.pushState({ ix: 'thread' }, '', url.pathname + url.search); }
  }
  var ixWaitTok = null;
  function ixWaitEnd() {
    if (ixWaitTok && window.flowWait) { window.flowWait.done(ixWaitTok); }
    ixWaitTok = null;
  }
  function ixCardText(card, sel) {
    var el = card ? card.querySelector(sel) : null;
    return el ? (el.textContent || '').replace(/\s+/g, ' ').trim() : '';
  }
  function ixShowPending(id) {
    ixMark(id);
    ixClearPending();
    var card = ixCard(id);
    if (card) {
      card.classList.add('is-loading');
      card.setAttribute('aria-busy', 'true');
    }
    var box = document.getElementById('ix');
    if (!box) { return; }
    box.classList.add('is-open');
    box.setAttribute('aria-busy', 'true');
    if (box.getAttribute('data-ix-open') !== id) {
      var conv = document.getElementById('ix-conv');
      ixWaitEnd();
      if (conv && window.flowWait) {
        /* Kortets uppgifter visas direkt medan ärendet hämtas. */
        var who = ixCardText(card, '.ix-nm');
        var addr = ixCardText(card, '.ix-addr');
        ixWaitTok = window.flowWait.fill(conv, {
          title: ixCardText(card, '.ix-sub'),
          sub: who && addr ? who + ' · ' + addr : (who || addr),
          kicker: ixCardText(card, '.ix-prod')
        });
      }
    } else if (window.flowWait) {
      ixWaitEnd();
      ixWaitTok = window.flowWait.start(document.getElementById('ix-conv'));
    }
    ixHoldDeskScroll();
  }
  function ixClearPending() {
    document.querySelectorAll('#ix-items-wrap .ix-it.is-loading').forEach(function (el) {
      el.classList.remove('is-loading');
      el.removeAttribute('aria-busy');
    });
  }
  function ixMark(id) {
    document.querySelectorAll('#ix-items-wrap .ix-it').forEach(function (el) {
      var a = el.querySelector('a');
      var on = false;
      if (a) {
        try { on = new URL(a.href, location.href).searchParams.get('id') === id; } catch (e) {}
      }
      el.classList.toggle('is-on', on);
      if (a) {
        a.classList.toggle('is-on', on);
        if (on) { a.setAttribute('aria-current', 'true'); } else { a.removeAttribute('aria-current'); }
      }
    });
  }
  function ixThreadFail(url, fromPop, code) {
    var id = '';
    try { id = url.searchParams.get('id') || ''; } catch (e) {}
    var conv = document.getElementById('ix-conv');
    ixWaitEnd();
    if (conv) {
      conv.innerHTML = window.flowInkorgThreadFailHtml
        ? window.flowInkorgThreadFailHtml(code)
        : '<div class="ix-cmain"><p class="empty">Ärendet kunde inte öppnas.</p><p class="ix-empty-hint"><button type="button" class="ix-btn" data-ix-retry>Försök igen</button></p></div>';
      var btn = conv.querySelector('[data-ix-retry]');
      if (btn) {
        btn.addEventListener('click', function () {
          ixShowPending(id);
          ixFetch(url, 'thread', !!fromPop);
        });
      }
    }
    var box = document.getElementById('ix');
    if (box) {
      box.classList.add('is-open');
      box.removeAttribute('aria-busy');
    }
    ixClearPending();
  }
  function ixFetch(url, kind, fromPop) {
    ixCancelFlight();
    var epoch = ixNav.epoch;
    function live() { return epoch === ixNav.epoch; }
    var show = url.pathname + url.search;
    function done() {
      if (!live()) { return; }
      var box = document.getElementById('ix');
      if (box) { box.removeAttribute('aria-busy'); }
      ixClearPending();
      ixWaitEnd();
    }
    if (kind === 'thread') {
      var key = ixMemKey(url);
      if (ixMem[key] && typeof ixMem[key].html === 'string') {
        try { ixPaintThread(ixMem[key], url, fromPop); return; } catch (e) { delete ixMem[key]; }
      }
      var pendingSame = ixPending[key] || null;
      var busy = document.getElementById('ix');
      if (busy) { busy.setAttribute('aria-busy', 'true'); }
      if (!pendingSame) {
        ixAbort();
        ixCtrl = new AbortController();
      }
      var signal = ixCtrl ? ixCtrl.signal : null;
      var openedAt = Date.now();
      var busySeen = 0;
      function paint() {
        return ixLoadThread(url, true).then(function (j) {
          if (!live()) { return; }
          ixPaintThread(j, url, fromPop);
        });
      }
      function failCode(err) {
        return window.flowInkorgThreadFailCode ? window.flowInkorgThreadFailCode(err) : 'payload';
      }
      function onErr(err) {
        if (!live()) { return; }
        if (err && err.timeout) { ixThreadFail(url, fromPop, failCode(err)); return; }
        if (ixIsAbort(err) || (signal && signal.aborted)) {
          if (!pendingSame) { return; }
          delete ixPending[key];
          ixCtrl = new AbortController();
          signal = ixCtrl.signal;
          return ixLoadThread(url, true).then(function (j) {
            if (!live()) { return; }
            ixPaintThread(j, url, fromPop);
          }).catch(onErr);
        }
        if (err && err.busy && !(signal && signal.aborted)) {
          busySeen += 1;
          var elapsed = Date.now() - openedAt;
          var plan = window.flowInkorgThreadBusyPlan
            ? window.flowInkorgThreadBusyPlan(busySeen, elapsed)
            : { retry: busySeen < 3 && elapsed < 10000 };
          if (plan.retry) {
            return new Promise(function (resolve) { setTimeout(resolve, 200); }).then(function () {
              if (!live() || (signal && signal.aborted)) { return; }
              return paint().catch(onErr);
            });
          }
        }
        if ((ixIsAbort(err) || (signal && signal.aborted)) && !(err && err.timeout)) { return; }
        ixThreadFail(url, fromPop, failCode(err));
      }
      ixQueue.unshift(function () {
        if (!live()) { return; }
        return paint().catch(onErr).then(done);
      });
      ixPump();
      return;
    }
    var req = new URL(url.href);
    req.searchParams.set('ix_part', kind === 'list' ? 'all' : kind);
    ixAsk(req);
    req.searchParams.delete('ix_warm');
    var listBox = ixAddressBox(req);
    if (listBox) { req.searchParams.set('box', listBox); }
    ixAbort();
    ixCtrl = new AbortController();
    var listSignal = ixCtrl.signal;
    var ix = document.getElementById('ix');
    if (ix) { ix.setAttribute('aria-busy', 'true'); }
    ixWaitEnd();
    /* Listan står kvar nedtonad. Sökfältet ligger utanför, så det behåller fokus. */
    var waitEl = kind === 'app' ? ix : document.getElementById('ix-items-wrap');
    if (waitEl && window.flowWait) { ixWaitTok = window.flowWait.start(waitEl); }
    ixQueue.push(function () {
      function pull(left) {
        return fetch(req.pathname + '?' + req.searchParams.toString(), { signal: listSignal, headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-Flow-Interactive': '1' }, credentials: 'same-origin' })
          .then(function (r) { if (!r.ok) { throw new Error('status'); } return r.json(); })
          .then(function (j) {
            if (j && j.busy) {
              if (listSignal.aborted) { return null; }
              // Upptagen efter alla försök: ladda om sidan med adressen (t.ex. scope=allas).
              if (left <= 0) { var be = new Error('busy'); be.busy = true; throw be; }
              return new Promise(function (resolve) { setTimeout(resolve, 400); }).then(function () {
                return listSignal.aborted ? null : pull(left - 1);
              });
            }
            return j;
          });
      }
      return pull(4)
        .then(function (j) {
          if (!live()) { return; }
          if (!j) { return; }
          if (!j || j.ok === false || typeof j.html !== 'string') { throw new Error('payload'); }
          if (window.flowInkorgResponseLive) {
            var locBox = '';
            try { locBox = ixAddressBox(new URL(location.href)); } catch (e) {}
            if (!window.flowInkorgResponseLive(ixAddressBox(url), j.box || '', locBox)) { return; }
          }
          var locQ = '';
          try { locQ = new URL(location.href).searchParams.get('q') || ''; } catch (e) {}
          if (window.flowInkorgSearchStill && !window.flowInkorgSearchStill(url.searchParams.get('q') || '', locQ)) { return; }
          if (kind === 'app') {
            var cur = document.getElementById('ix');
            if (!cur) { throw new Error('ix'); }
            cur.outerHTML = j.html;
            document.querySelectorAll('.chrome-company a.chip').forEach(function (el) {
              var u;
              try { u = new URL(el.href, location.href); } catch (e) { return; }
              var on = (u.searchParams.get('box') || '') === (j.box || url.searchParams.get('box') || '');
              el.classList.toggle('is-on', on);
              if (on) { el.setAttribute('aria-current', 'true'); } else { el.removeAttribute('aria-current'); }
            });
            flowIxBind(document.getElementById('ix'));
            if (j.counts) { ixCounts(j.counts, typeof j.unread === 'number' ? j.unread : -1); }
            else { ixCountsRepaint(); }
            ixAutoOpenTop();
          } else {
            ixApplyList(j, url);
          }
          if (!fromPop && window.history && history.pushState) { history.pushState({ ix: kind }, '', show); }
        })
        .catch(function (err) {
          if (!live()) { return; }
          if (ixIsAbort(err) || listSignal.aborted) { return; }
          // Adressen är redan pushad vid Egna/Alla-klick: ladda den, annars står listan kvar på förra urvalet.
          if (fromPop) { location.replace(show); } else { location.href = show; }
        })
        .then(done);
    });
    ixPump();
  }
  if (!window.flowIxChrome) {
    window.flowIxChrome = true;
    document.addEventListener('click', function (ev) {
      var el = ixEventEl(ev);
      var b = el && el.closest('[data-menu-btn]');
      if (b && b.closest('#ix')) {
        ev.preventDefault();
        ev.stopPropagation();
        ixMenuToggleFromButton(b);
        return;
      }
      if (el && el.closest('#ix-conv .ix-dd, #ix-conv .ix-split, #ix-toast')) { return; }
      closeMenus(null);
    });
    window.addEventListener('resize', ixMenuReplace);
    document.addEventListener('change', function (ev) {
      if (ev.target && ev.target.closest && ev.target.closest('#ix-conv .ix-menu')) { ixMenuReplace(); }
    });
    document.addEventListener('scroll', function (ev) {
      var t = ev.target;
      if (t && t.nodeType === 1 && t.closest && t.closest('.ix-menu')) { return; }
      ixMenuReplace();
    }, true);
  }
  if (!window.flowIxNav) {
    window.flowIxNav = true;
    /* Skalet byter flik: en pågående trådhämtning får inte rita eller pusha längre. */
    window.addEventListener('flow:nav', function (ev) {
      var to = '';
      try { to = new URL((ev.detail && ev.detail.url) || '', location.href).searchParams.get('p') || ''; } catch (e) {}
      if (to === 'inkorg') { return; }
      ixCancelFlight();
      ixWaitEnd();
    });
    document.addEventListener('click', function (ev) {
      var more = ev.target && ev.target.closest ? ev.target.closest('a[data-ix-more]') : null;
      if (more && document.body && document.body.classList.contains('page-inkorg')) {
        if (ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) { return; }
        ev.preventDefault();
        if (ev.stopPropagation) { ev.stopPropagation(); }
        try { ixAppendPage(new URL(more.href, location.href)); } catch (e) {}
        return;
      }
      if (ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) { return; }
      var cardHit = ev.target && ev.target.closest ? ev.target.closest('#ix-items-wrap .ix-it') : null;
      if (ev.defaultPrevented && !cardHit) { return; }
      if (cardHit && ev.target.closest && ev.target.closest('button, [data-ix-act], input, textarea, select')) { return; }
      var a = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
      if (cardHit && (!a || !cardHit.contains(a))) { a = cardHit.querySelector('a.item-main'); }
      if (!a || (a.target && a.target !== '_self')) { return; }
      if (a.hasAttribute && a.hasAttribute('data-ix-scope')) { return; }
      if (!document.body || !document.body.classList.contains('page-inkorg')) { return; }
      var url;
      try { url = new URL(a.href, location.href); } catch (e) { return; }
      if (url.origin !== location.origin || url.searchParams.get('p') !== 'inkorg') { return; }
      if (a.closest && a.closest('.chrome-company')) {
        ev.preventDefault();
        location.href = window.flowInkorgCompanyHref ? window.flowInkorgCompanyHref(a.href) : a.href;
        return;
      }
      var cur;
      try { cur = new URL(location.href); } catch (e) { return; }
      var scopeAttr = a.getAttribute('data-ix-scope') || '';
      if (scopeAttr && !url.searchParams.get('scope')) { url.searchParams.set('scope', scopeAttr); }
      var ix = document.getElementById('ix');
      var domView = ix ? (ix.getAttribute('data-ix-view') || '') : '';
      var curBox = ix ? (ix.getAttribute('data-ix-box') || '') : (cur.searchParams.get('box') || '');
      var nextId = url.searchParams.get('id') || '';
      var curId = cur.searchParams.get('id') || '';
      var nextBox = url.searchParams.get('box') || curBox;
      var boxChanged = nextBox !== curBox;
      if (a.hasAttribute && a.hasAttribute('data-ix-view')) {
        url.searchParams.delete('q');
        var searchInput = document.querySelector('.ix-nd-search input[name=q], #ix-list form.ix-lhead input[name=q]');
        if (searchInput) { searchInput.value = ''; }
      }
      var nextView = url.searchParams.get('view') || '';
      var shownView = domView || cur.searchParams.get('view') || '';
      var plan = window.flowInkorgClickPlan ? window.flowInkorgClickPlan({
        sameUrl: url.pathname === cur.pathname && url.search === cur.search,
        shownView: shownView,
        nextView: nextView,
        boxChanged: boxChanged,
        company: false,
        nextId: nextId,
        curId: curId,
        scopeChanged: (url.searchParams.get('scope') || 'allas') !== (cur.searchParams.get('scope') || 'allas') || (!!scopeAttr && scopeAttr !== (cur.searchParams.get('scope') || 'allas')),
        qChanged: (url.searchParams.get('q') || '') !== (cur.searchParams.get('q') || ''),
        koChanged: (url.searchParams.get('ko') || '') !== (cur.searchParams.get('ko') || ''),
        produktChanged: (url.searchParams.get('produkt') || '') !== (cur.searchParams.get('produkt') || ''),
        pageChanged: (url.searchParams.get('sida') || '') !== (cur.searchParams.get('sida') || '')
      }) : null;
      if (!plan || plan.ignore) { return; }
      var kind = plan.kind;
      if (plan.reveal && nextId === '' && ixPerformBack(url, false)) {
        ev.preventDefault();
        return;
      }
      if (kind === 'thread') {
        if (window.__ixOpenId === nextId && window.__ixOpenAt && Date.now() - window.__ixOpenAt < 400) {
          ev.preventDefault();
          return;
        }
        window.__ixOpenId = nextId;
        window.__ixOpenAt = Date.now();
        ev.preventDefault();
        var listEl = document.getElementById('ix-list');
        var deskWide = window.matchMedia && window.matchMedia('(min-width: 1024px)').matches;
        window.__ixDeskSnap = window.flowInkorgDeskScrollPlan
          ? window.flowInkorgDeskScrollPlan(deskWide ? 1024 : 0, listEl ? listEl.scrollTop : 0, window.pageYOffset || document.documentElement.scrollTop || 0)
          : null;
        ixRememberList(null);
        ixShowPending(nextId);
      } else {
        window.__ixDeskSnap = null;
      }
      ev.preventDefault();
      window.__ixBg = null;
      if (window.flowBackground) { window.flowBackground.abort(); }
      if (plan.pushFirst && window.history && history.pushState) {
        history.pushState({ ix: kind }, '', url.pathname + url.search);
      }
      ixFetch(url, kind, !!plan.pushFirst);
    });
    document.addEventListener('pointerover', function (ev) {
      var a = ev.target && ev.target.closest ? ev.target.closest('#ix-items-wrap a.item-main') : null;
      if (!a) { return; }
      try { ixPrefetch(new URL(a.href, location.href)); } catch (e) {}
    }, true);
    document.addEventListener('touchstart', function (ev) {
      var a = ev.target && ev.target.closest ? ev.target.closest('#ix-items-wrap a.item-main') : null;
      if (!a) { return; }
      try { ixPrefetch(new URL(a.href, location.href)); } catch (e) {}
    }, { capture: true, passive: true });
    document.addEventListener('submit', function (ev) {
      var f = ev.target;
      if (!f || !f.querySelector || !document.body.classList.contains('page-inkorg')) { return; }
      var actionEl = f.querySelector('input[name=action]');
      var statusEl = f.querySelector('input[name=status]');
      if (!actionEl || actionEl.value !== 'inkorg.thread' || !statusEl || statusEl.value !== 'closed') { return; }
      ev.preventDefault();
      var idEl = f.querySelector('input[name=thread]');
      if (window.flowIxCloseRow && idEl) { window.flowIxCloseRow(idEl.value); }
    });
    window.addEventListener('popstate', function (ev) {
      try {
        var url = new URL(location.href);
        /* Skalet ritar Tillbaka till en annan flik från sin cache. Ingen omladdning. */
        if (url.searchParams.get('p') !== 'inkorg') { return; }
        if (window.flowStay && window.flowStay(ev)) { return; } // osparad anteckning; den här lyssnaren kan ligga före dirty-guard.js
        if (ev.stopImmediatePropagation) { ev.stopImmediatePropagation(); }
        if (!url.searchParams.get('id') && ixPerformBack(url, true)) { return; }
        ixFetch(url, url.searchParams.get('id') ? 'thread' : 'list', true);
      } catch (e) {}
    });
    window.addEventListener('pageshow', function (ev) {
      if (!ev.persisted) { return; }
      try {
        var url = new URL(location.href);
        if (url.searchParams.get('p') !== 'inkorg') { return; }
        ixCancelFlight();
        if (url.searchParams.get('id')) { return; }
        var box = document.getElementById('ix');
        if (box) {
          box.classList.remove('is-open');
          box.removeAttribute('data-ix-open');
          box.removeAttribute('aria-busy');
        }
        ixClearPending();
        if (!ixPerformBack(url, true)) {
          var conv = document.getElementById('ix-conv');
          if (conv && box && !box.classList.contains('is-open')) { conv.outerHTML = emptyConv; }
        }
      } catch (e) {}
    });
  }
  flowIxBind(document.getElementById('ix'));
  var ixSearchForm = document.querySelector('#ix-list form.ix-lhead');
  if (ixSearchForm && !ixSearchForm._ixSearch) {
    ixSearchForm._ixSearch = true;
    var ixSearchTimer = 0;
    var ixRunSearch = function () {
      var url = ixListUrlFromForm();
      var here;
      try { here = new URL(location.href); } catch (e) { return; }
      var same = (here.searchParams.get('q') || '') === (url.searchParams.get('q') || '')
        && (here.searchParams.get('view') || '') === (url.searchParams.get('view') || '')
        && (here.searchParams.get('scope') || 'allas') === (url.searchParams.get('scope') || 'allas')
        && (here.searchParams.get('id') || '') === '';
      if (same) { return; }
      if (window.history && history.pushState) {
        history.pushState({ ix: 'list', q: url.searchParams.get('q') || '' }, '', url.pathname + url.search);
      }
      ixFetch(url, 'list', true);
    };
    ixSearchForm.addEventListener('submit', function (ev) {
      if (ev.defaultPrevented) { return; }
      ev.preventDefault();
      window.clearTimeout(ixSearchTimer);
      ixRunSearch();
    });
    var ixSearchInput = ixSearchForm.querySelector('input[name=q]');
    if (ixSearchInput) {
      ixSearchInput.addEventListener('input', function () {
        window.clearTimeout(ixSearchTimer);
        ixSearchTimer = window.setTimeout(ixRunSearch, 300);
      });
    }
  }
  if (window.flowInkorgBindScopeClicks) {
    window.flowInkorgBindScopeClicks(function (hit) {
      var url = hit.url instanceof URL ? hit.url : new URL(hit.href, location.href);
      ixMarkScope(hit.scope);
      var form = document.querySelector('#ix-list form.ix-lhead');
      if (form) {
        var s = form.querySelector('input[name=scope]');
        if (s) { s.value = hit.scope; }
      }
      if (window.history && history.pushState) {
        history.pushState({ ix: 'list', scope: hit.scope }, '', url.pathname + '?' + url.searchParams.toString());
      }
      window.__ixBg = null;
      if (window.flowBackground) { window.flowBackground.abort(); }
      ixFetch(url, 'list', true);
    });
  }
  if (window.flowInkorgBindSearch) {
    window.flowInkorgBindSearch(function (hit) {
      var url = hit.url instanceof URL ? new URL(hit.url.href) : new URL(hit.href, location.href);
      var ix = document.getElementById('ix');
      var form = document.querySelector('#ix-list form.ix-lhead');
      var q = String(hit.q == null ? (url.searchParams.get('q') || '') : hit.q).trim();
      var view = String(hit.view || (ix && ix.getAttribute('data-ix-view')) || url.searchParams.get('view') || '');
      var box = (ix && ix.getAttribute('data-ix-box')) || url.searchParams.get('box') || '';
      var scope = url.searchParams.get('scope') || (form && (form.querySelector('input[name=scope]') || {}).value) || 'allas';
      url.searchParams.set('p', 'inkorg');
      if (box) { url.searchParams.set('box', box); }
      if (view) { url.searchParams.set('view', view); }
      url.searchParams.set('scope', ixScopeKey(scope));
      if (q) { url.searchParams.set('q', q); } else { url.searchParams.delete('q'); }
      url.searchParams.delete('id');
      url.searchParams.delete('ix_open');
      url.searchParams.delete('ix_part');
      url.searchParams.delete('sida');
      window.clearTimeout(ixSearchTimer);
      if (form) {
        var qEl = form.querySelector('input[name=q]');
        if (qEl) { qEl.value = q; }
        var vEl = form.querySelector('input[name=view]');
        if (vEl && view) { vEl.value = view; }
      }
      var show = url.pathname + '?' + url.searchParams.toString();
      if (window.history && history.pushState) {
        history.pushState({ ix: 'list', q: q }, '', show);
      }
      ixFetch(url, 'list', true);
    });
  }
  function ixShownThreadId() {
    var ix = document.getElementById('ix');
    return ix ? (ix.getAttribute('data-ix-open') || '') : '';
  }
  function ixEnsureAddressThread() {
    var addressed = window.flowInkorgThreadRequest ? window.flowInkorgThreadRequest(location.href) : null;
    if (!addressed || !addressed.id || ixShownThreadId() === addressed.id) { return; }
    var here;
    try { here = new URL(location.href); } catch (e) { return; }
    var id = addressed.id;
    ixLoadThread(here, true).then(function (j) {
      var now = window.flowInkorgThreadRequest ? window.flowInkorgThreadRequest(location.href) : null;
      if (!now || now.id !== id) { return; }
      ixPaintThread(j, here, true);
    }).catch(function () {});
  }
  ixMeasureDeskHead();
  window.addEventListener('resize', ixMeasureDeskHead);
  ixRememberList(null);
  ixEnsureAddressThread();
  ixAutoOpenTop();
  (function () {
    var ix = document.getElementById('ix');
    var box = ix ? (ix.getAttribute('data-ix-box') || '') : '';
    if (!box) { return; }
    var counts = {};
    document.querySelectorAll('#ix [data-ix-count]').forEach(function (el) {
      var id = el.getAttribute('data-ix-count') || '';
      var text = window.flowInkorgCountText ? window.flowInkorgCountText(el.textContent || '') : null;
      if (id && text !== null) { counts[id] = parseInt(text, 10); }
    });
    ixSaveBoxCounts(box, ixCountScope(null), counts, -1);
  })();
  var ixBoot = document.getElementById('ix');
  if (ixBoot && ixBoot.getAttribute('data-ix-read-on-open') === '1') {
    ixOptimisticRead(ixBoot.getAttribute('data-ix-open') || '');
  }
  /* KOM-173: sök befintlig kontakt för «Byt kontaktperson». Samma sökväg som Nytt ärende (intent=kontakt-sok); valet postas som vanligt formulär. */
  if (!window.flowIxCpSearch) {
    window.flowIxCpSearch = true;
    var cpTimer = 0, cpCtl = null;
    document.addEventListener('input', function (ev) {
      var inp = ev.target && ev.target.closest ? ev.target.closest('[data-ix-cp-search]') : null;
      if (!inp) { return; }
      var form = inp.form, list = form.querySelector('[data-ix-cp-hits]'), idIn = form.querySelector('[data-ix-cp-id]');
      var q = inp.value.trim();
      clearTimeout(cpTimer);
      if (cpCtl) { cpCtl.abort(); cpCtl = null; }
      list.textContent = '';
      list.hidden = true;
      if (q.length < 2) { return; }
      cpTimer = setTimeout(function () {
        var base = form.getAttribute('action') || '';
        cpCtl = new AbortController();
        fetch(base + (base.indexOf('?') < 0 ? '?' : '&') + 'intent=kontakt-sok&q=' + encodeURIComponent(q), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' }, signal: cpCtl.signal })
          .then(function (r) { return r.json(); })
          .then(function (j) {
            list.textContent = '';
            var hits = j && j.ok === true && Array.isArray(j.hits) ? j.hits : [];
            hits.forEach(function (h) {
              var li = document.createElement('li');
              var b = document.createElement('button');
              b.type = 'button'; b.className = 'ix-mi';
              var nm = document.createElement('b'); nm.textContent = h.name;
              var sub = document.createElement('small'); sub.textContent = [h.email, h.phone].filter(Boolean).join(' · ');
              b.appendChild(nm); b.appendChild(sub);
              b.addEventListener('click', function () { idIn.value = h.contact_id; form.submit(); });
              li.appendChild(b); list.appendChild(li);
            });
            if (!hits.length) { var none = document.createElement('li'); none.className = 'ix-cp-none'; none.textContent = 'Inga träffar.'; list.appendChild(none); }
            list.hidden = false;
          })
          .catch(function () {});
      }, 200);
    });
  }
  ixWarm();
})();
