(function () {
  /* Listhuvudet: «N st · M olästa» och rubriken följer listan och den valda mappen. */
  var subTotal = null;
  var pending = false;
  function paint() {
    pending = false;
    var sub = document.querySelector('[data-ix-sub]');
    var title = document.querySelector('[data-ix-title]');
    if (sub) {
      if (subTotal === null && sub.getAttribute('data-total')) { subTotal = parseInt(sub.getAttribute('data-total'), 10); }
      var rows = document.querySelectorAll('#ix-items-wrap li.ix-it');
      var n = subTotal === null || isNaN(subTotal) ? rows.length : subTotal;
      var u = document.querySelectorAll('#ix-items-wrap li.ix-it[data-ix-unread="1"]').length;
      sub.textContent = n + ' st · ' + u + ' olästa';
    }
    var on = document.querySelector('.ixs-i[data-ix-view].is-on .ixs-t') || document.querySelector('.ix-nd-views .ix-nd-tab[data-ix-view].is-on') || document.querySelector('.ixs-i.is-on .ixs-t');
    if (title && on) {
      var t = (on.firstChild && on.firstChild.nodeType === 3 ? on.firstChild.textContent : on.textContent) || '';
      t = t.replace(/\s+/g, ' ').trim();
      if (t) { title.textContent = t; }
    }
  }
  window.flowIxNdSub = function (total) {
    subTotal = typeof total === 'number' ? total : null;
    var sub = document.querySelector('[data-ix-sub]');
    if (sub && subTotal === null) { sub.removeAttribute('data-total'); }
    setTimeout(paint, 0);
  };
  /* ⌘K / Ctrl+K sätter markören i sökfältet. Anropas från den enda keydown-lyssnaren längre ner. */
  window.flowIxNdK = function (ev) {
    if (!ev || !(ev.metaKey || ev.ctrlKey) || String(ev.key).toLowerCase() !== 'k') { return false; }
    var box = document.querySelector('.ix-nd-search input[type="search"]');
    if (!box) { return false; }
    ev.preventDefault();
    box.focus();
    box.select();
    return true;
  };
  var wrap = document.getElementById('ix-items-wrap');
  if (wrap && window.MutationObserver) {
    new MutationObserver(function () {
      if (pending) { return; }
      pending = true;
      (window.requestAnimationFrame || setTimeout)(paint);
    }).observe(wrap, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-ix-unread', 'class'] });
  }
})();
(function () {
  var root = document.getElementById('ix');
  function formOf(node) {
    if (!node || !node.closest) { return null; }
    return node.closest('.ix-nd-compose');
  }
  function bodyOf(form) {
    return form ? form.querySelector('textarea[name="body"]') : null;
  }
  function textOf(form) {
    var ta = bodyOf(form);
    return ta ? String(ta.value || '') : '';
  }
  var REPLY_H_KEY = 'flow-ix-reply-box-h2';
  try { window.localStorage.removeItem('flow-ix-reply-box-h'); } catch (e) {}
  function viewH() {
    var vv = window.visualViewport;
    var h = vv && vv.height ? vv.height : window.innerHeight;
    return h > 0 ? h : 600;
  }
  function replyMetrics(ta) {
    var cs = window.getComputedStyle(ta);
    var fs = parseFloat(cs.fontSize) || 16;
    var lh = parseFloat(cs.lineHeight);
    if (!lh || lh < fs) { lh = fs * 1.5; }
    var pad = (parseFloat(cs.paddingTop) || 0) + (parseFloat(cs.paddingBottom) || 0);
    var border = (parseFloat(cs.borderTopWidth) || 0) + (parseFloat(cs.borderBottomWidth) || 0);
    return { lh: lh, pad: pad, border: border };
  }
  function rowsPx(ta, rows) {
    var m = replyMetrics(ta);
    return Math.round(m.lh * rows + m.pad + m.border);
  }
  function replyClamp(px, minPx, maxPx) {
    var n = Math.round(Number(px) || 0);
    if (maxPx < minPx) { maxPx = minPx; }
    if (n < minPx) { return minPx; }
    if (n > maxPx) { return maxPx; }
    return n;
  }
  function replyChrome(ta) {
    var form = ta.closest ? ta.closest('form') : null;
    if (!form) { return 0; }
    return Math.max(0, Math.round(form.getBoundingClientRect().height - ta.getBoundingClientRect().height));
  }
  /* Sex rader brödtext i läsrutan. Radhöjden mäts från .ix-body (på dator 15 px × 1,65 = 24,75 px). */
  function replyFloor(lineH) {
    var l = Number(lineH) > 0 ? Number(lineH) : 24.75;
    return Math.ceil(l * 6);
  }
  function bodyLineH(ta) {
    var root = ta.closest ? ta.closest('.ix-readreply') : null;
    var body = root && root.querySelector ? root.querySelector('.ix-body') : null;
    var lh = body ? parseFloat(window.getComputedStyle(body).lineHeight) : 0;
    return lh > 0 ? lh : 24.75;
  }
  function replyBudget(view, box, chrome, slack, lineH) {
    var v = Math.round(Number(view) || 0);
    var b = Math.min(Math.round(Number(box) || 0), v);
    var c = Math.max(0, Math.round(Number(chrome) || 0));
    var g = Math.max(0, Math.round(Number(slack) || 0));
    var floor = replyFloor(lineH);
    /* Inte högre än fönstret: på mobil kan läsrutans box vara högre än skärmen. */
    var room = b - g - floor - c;
    if (room < 0) { room = 0; }
    return { floor: floor, room: room, auto: room, drag: room };
  }
  function replySlack(ta) {
    var box = ta.closest ? ta.closest('.ix-readreply') : null;
    var form = ta.closest ? ta.closest('form') : null;
    if (!box || !form || (box.classList && box.classList.contains('is-reply-full'))) { return 0; }
    var msgs = box.querySelector ? box.querySelector('.ix-msgs') : null;
    if (!msgs) { return 0; }
    var mh = msgs.offsetHeight || msgs.clientHeight || 0;
    var fh = form.offsetHeight || form.clientHeight || 0;
    if (!(mh > 0) || !(fh > 0) || !(box.clientHeight > 0)) { return 0; }
    var slack = box.clientHeight - mh - fh;
    return slack > 0 ? slack : 0;
  }
  function replyCap(ta, kind) {
    var view = viewH();
    var box = ta.closest ? ta.closest('.ix-readreply') : null;
    var boxH = view;
    var slack = 0;
    if (box && !box.classList.contains('is-reply-full') && box.clientHeight > 80) {
      boxH = box.clientHeight;
      slack = replySlack(ta);
    }
    var budget = replyBudget(view, boxH, replyChrome(ta), slack, bodyLineH(ta));
    return kind === 'drag' ? budget.drag : budget.auto;
  }
  function replyMinPx(ta) {
    var rem = 16;
    try {
      var docEl = document.documentElement;
      if (docEl) {
        var parsed = parseFloat(window.getComputedStyle(docEl).fontSize);
        if (parsed > 0) { rem = parsed; }
      }
    } catch (e) {}
    return Math.max(rowsPx(ta, 3), Math.round(rem * 6.5));
  }
  function readPin(minPx) {
    try {
      var n = parseInt(window.localStorage.getItem(REPLY_H_KEY) || '', 10);
      if (!(n > 40)) { return 0; }
      if (minPx && n <= minPx) { return 0; }
      return n;
    } catch (e) { return 0; }
  }
  function writePin(px) {
    try { window.localStorage.setItem(REPLY_H_KEY, String(Math.round(px))); } catch (e) {}
  }
  window.flowInkorgReplyBox = {
    key: REPLY_H_KEY,
    clamp: replyClamp,
    rowsPx: function (line, pad, border, rows) { return Math.round(line * rows + pad + border); },
    floor: replyFloor,
    bodyLineH: bodyLineH,
    budget: replyBudget
  };
  if (!root || !root.classList.contains('ix-nd')) { return; }
  function grow(form) {
    var ta = bodyOf(form);
    if (!ta || !form.classList.contains('is-grown')) { return; }
    var box = ta.closest ? ta.closest('.ix-readreply') : null;
    ta.style.overflowY = 'auto';
    if (box && box.classList.contains('is-reply-full')) { return; }
    var min3 = rowsPx(ta, 3);
    var min4 = rowsPx(ta, 4);
    /* Växer med texten upp till rummet som finns kvar när läsrutan står på sitt golv. Därefter scrollar svaret.
       En pinnad höjd (handtaget) är bara en nedre gräns; auto-växningen skriver aldrig över pinnen. */
    var room = Math.max(min3, replyCap(ta, 'drag'));
    var pinned = readPin(replyMinPx(ta));
    var base = pinned ? replyClamp(pinned, min3, room) : min4;
    ta.style.flexShrink = '0';
    ta.style.maxHeight = room + 'px';
    ta.style.height = 'auto';
    var content = ta.scrollHeight;
    ta.style.height = replyClamp(Math.max(base, content), min3, room) + 'px';
    form.classList.toggle('is-reply-sized', !!pinned);
  }
  function syncWriting() {
    var live = document.getElementById('ix') || root;
    if (!live || !live.classList) { return; }
    var writing = false;
    var active = document.activeElement;
    live.querySelectorAll('.ix-nd-compose.is-grown').forEach(function (form) {
      var ta = bodyOf(form);
      var focused = !!(active && form.contains && form.contains(active));
      if ((ta && String(ta.value || '').trim() !== '') || focused) { writing = true; }
    });
    live.classList.toggle('is-reply-writing', writing);
  }
  /* Partiella renderingar (ärendebyte, sök, vybyte, popstate) byter ut #ix-conv eller #ix utan att syncWriting körs.
     Därför räknas klassen om efter varje DOM-byte. Ändringen av klassen på #ix är en attributändring och triggar inte observern igen. */
  window.flowIxSyncWriting = syncWriting;
  if (window.MutationObserver && document.body) {
    new MutationObserver(function () { syncWriting(); }).observe(document.body, { childList: true, subtree: true });
  }
  window.addEventListener('popstate', function () { syncWriting(); });
  function openForm(form) {
    if (!form) { return; }
    form.classList.add('is-grown');
    syncWriting();
    grow(form);
  }
  function shutForm(form) {
    if (!form || textOf(form).trim() !== '') { return; }
    var box = form.closest ? form.closest('.ix-readreply') : null;
    if (box && box.classList.contains('is-reply-full')) { return; }
    form.classList.remove('is-grown');
    var ta = bodyOf(form);
    if (ta) { ta.style.height = ''; ta.style.maxHeight = ''; ta.style.overflowY = ''; ta.style.flexShrink = ''; }
    syncWriting();
  }
  function setFull(form, on) {
    var box = form.closest ? form.closest('.ix-readreply') : null;
    if (!box) { return; }
    var btn = form.querySelector('[data-ix-reply-full]');
    var ta = bodyOf(form);
    box.classList.toggle('is-reply-full', !!on);
    if (btn) {
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      btn.setAttribute('aria-label', on ? 'Stäng helskärm' : 'Helskärm för svaret');
      btn.textContent = on ? 'Stäng' : 'Helskärm';
    }
    if (on) {
      if (ta) { ta.style.flexShrink = ''; }
      var latest = box.querySelector('[data-ix-latest="1"]');
      if (latest && latest.scrollIntoView) {
        try { latest.scrollIntoView({ block: 'start' }); } catch (e) {}
      }
    } else {
      grow(form);
    }
    if (ta) {
      try { ta.focus({ preventScroll: true }); } catch (e2) { try { ta.focus(); } catch (e3) {} }
    }
  }
  var replyDrag = null;
  function endReplyDrag() {
    if (!replyDrag) { return; }
    var ta = replyDrag.ta;
    replyDrag = null;
    if (ta && ta.getBoundingClientRect) { writePin(ta.getBoundingClientRect().height); }
  }
  if (!window.__ixReplyBox) {
    window.__ixReplyBox = true;
    document.addEventListener('pointerdown', function (ev) {
      var grip = ev.target && ev.target.closest ? ev.target.closest('[data-ix-reply-grip]') : null;
      if (!grip) { return; }
      var live = document.getElementById('ix');
      if (!live || !live.classList.contains('ix-nd') || (live.contains && !live.contains(grip))) { return; }
      var form = formOf(grip);
      var ta = bodyOf(form);
      if (!form || !ta) { return; }
      if (ev.button !== undefined && ev.button !== 0) { return; }
      var box = ta.closest ? ta.closest('.ix-readreply') : null;
      if (box && box.classList.contains('is-reply-full')) { return; }
      ev.preventDefault();
      openForm(form);
      replyDrag = { ta: ta, form: form, startY: ev.clientY, startH: ta.getBoundingClientRect().height, pointerId: ev.pointerId };
      try { grip.setPointerCapture(ev.pointerId); } catch (err) {}
    });
    document.addEventListener('pointermove', function (ev) {
      if (!replyDrag) { return; }
      if (ev.pointerId !== undefined && replyDrag.pointerId !== undefined && ev.pointerId !== replyDrag.pointerId) { return; }
      var ta = replyDrag.ta;
      var form = replyDrag.form;
      if (!ta || !form) { return; }
      var dragCap = Math.max(rowsPx(ta, 3), replyCap(ta, 'drag'));
      var h = replyClamp(replyDrag.startH + (replyDrag.startY - ev.clientY), rowsPx(ta, 3), dragCap);
      ta.style.flexShrink = '0';
      ta.style.overflowY = 'auto';
      ta.style.maxHeight = dragCap + 'px';
      ta.style.height = h + 'px';
      form.classList.add('is-reply-sized');
    });
    document.addEventListener('pointerup', endReplyDrag);
    document.addEventListener('pointercancel', endReplyDrag);
    document.addEventListener('click', function (ev) {
      var btn = ev.target && ev.target.closest ? ev.target.closest('[data-ix-reply-full]') : null;
      if (!btn) { return; }
      var live = document.getElementById('ix');
      if (!live || !live.classList.contains('ix-nd') || (live.contains && !live.contains(btn))) { return; }
      var form = formOf(btn);
      if (!form) { return; }
      var box = form.closest ? form.closest('.ix-readreply') : null;
      var on = !(box && box.classList.contains('is-reply-full'));
      openForm(form);
      setFull(form, on);
    });
  }
  document.addEventListener('focusin', function (ev) {
    var form = formOf(ev.target);
    if (form) { openForm(form); }
  });
  document.addEventListener('input', function (ev) {
    var form = formOf(ev.target);
    if (!form) { return; }
    if (textOf(form).trim() !== '') { openForm(form); }
    else if (form.classList.contains('is-grown')) { grow(form); }
  });
  var downForm = null;
  document.addEventListener('pointerdown', function (ev) {
    downForm = formOf(ev.target);
  }, true);
  document.addEventListener('click', function (ev) {
    var chip = ev.target && ev.target.closest ? ev.target.closest('a[data-ix-granska]') : null;
    if (chip && root.contains(chip)) {
      ev.stopPropagation();
      downForm = null;
      return;
    }
    var inside = formOf(ev.target) || downForm;
    downForm = null;
    root.querySelectorAll('.ix-nd-compose.is-grown').forEach(function (form) {
      if (form !== inside) { shutForm(form); }
    });
    var grok = ev.target && ev.target.closest ? ev.target.closest('[data-ix-grok]') : null;
    if (grok && root.contains(grok)) { grok.classList.toggle('is-open'); }
    var tab = ev.target && ev.target.closest ? ev.target.closest('a[data-ix-view]') : null;
    if (!tab) { return; }
    try {
      var next = new URL(tab.href, location.href);
      ['view', 'ansvarig', 'produkt', 'typ', 'alder', 'q'].forEach(function (key) {
        var val = next.searchParams.get(key) || '';
        root.querySelectorAll('#ix-nd-filterform [name="' + key + '"], .ix-nd-search [name="' + key + '"]').forEach(function (el) {
          el.value = val;
        });
      });
    } catch (e) {}
  }, true);
  root.querySelectorAll('.ix-nd-compose').forEach(function (form) {
    if (textOf(form).trim() !== '') { openForm(form); }
  });
  function regrow() {
    var live = document.getElementById('ix') || root;
    if (!live) { return; }
    live.querySelectorAll('.ix-nd-compose.is-grown').forEach(function (form) { grow(form); });
  }
  window.addEventListener('resize', regrow);
  if (window.visualViewport && window.visualViewport.addEventListener) {
    window.visualViewport.addEventListener('resize', regrow);
  }
  var sheetBtn = root.querySelector('[data-ix-filter]');
  var sheet = document.getElementById('ix-nd-filterform');
  function sheetSet(on) {
    if (!sheet) { return; }
    sheet.classList.toggle('is-sheet', on);
    if (sheetBtn) { sheetBtn.setAttribute('aria-expanded', on ? 'true' : 'false'); }
  }
  if (sheetBtn) {
    sheetBtn.addEventListener('click', function () { sheetSet(!sheet.classList.contains('is-sheet')); });
  }
  root.querySelectorAll('[data-ix-filter-close]').forEach(function (btn) {
    btn.addEventListener('click', function () { sheetSet(false); });
  });
  if (!window.__ixNdMenus) {
    window.__ixNdMenus = true;
    function ixNdRoot() { return document.getElementById('ix'); }
    function ixNdMenus() {
      var box = ixNdRoot();
      return box ? box.querySelectorAll('details.ix-nd-more, details.ix-nd-gear') : [];
    }
    function ixNdState() {
      var state = { more: false, gear: false };
      ixNdMenus().forEach(function (el) {
        var key = el.classList && el.classList.contains('ix-nd-gear') ? 'gear' : 'more';
        state[key] = !!el.open;
      });
      return state;
    }
    function ixNdApply(plan) {
      ixNdMenus().forEach(function (el) {
        var key = el.classList && el.classList.contains('ix-nd-gear') ? 'gear' : 'more';
        el.open = !!(plan && plan[key]);
      });
    }
    function ixNdPlan(kind, which, isOpen) {
      var plan = window.flowInkorgMenuPlan
        ? window.flowInkorgMenuPlan(ixNdState(), { kind: kind, which: which, open: !!isOpen })
        : null;
      if (plan) { ixNdApply(plan); }
    }
    document.addEventListener('toggle', function (ev) {
      var el = ev.target;
      if (!el || !el.matches || !el.matches('details.ix-nd-more, details.ix-nd-gear')) { return; }
      var box = ixNdRoot();
      if (!box || !box.contains(el)) { return; }
      var which = el.classList && el.classList.contains('ix-nd-gear') ? 'gear' : 'more';
      ixNdPlan('toggle', which, el.open);
    }, true);
    document.addEventListener('keydown', function (ev) {
      if (window.flowIxNdK(ev)) { return; }
      if (!ev || ev.key !== 'Escape') { return; }
      var root = ixNdRoot();
      var box = root ? root.querySelector('.ix-readreply.is-reply-full') : null;
      if (!box) { ixNdPlan('escape'); return; }
      ev.preventDefault();
      ev.stopPropagation();
      if (ev.stopImmediatePropagation) { ev.stopImmediatePropagation(); }
      var form = box.querySelector('.ix-nd-compose');
      if (form) { setFull(form, false); }
    });
    document.addEventListener('click', function (ev) {
      var box = ixNdRoot();
      if (!box) { return; }
      var hit = ev.target && ev.target.closest ? ev.target.closest('details.ix-nd-more, details.ix-nd-gear') : null;
      if (!hit || !box.contains(hit)) { ixNdPlan('outside'); return; }
      var choice = ev.target.closest ? ev.target.closest('a[href]') : null;
      if (choice && hit.contains(choice) && !(choice.closest && choice.closest('summary'))) { ixNdPlan('selection'); return; }
      var view = ev.target.closest ? ev.target.closest('a[data-ix-view]') : null;
      if (view) { ixNdPlan('view'); return; }
      ixNdPlan('inside');
    });
    document.addEventListener('focusin', function (ev) {
      var box = ixNdRoot();
      if (!box) { return; }
      var hit = ev.target && ev.target.closest ? ev.target.closest('details.ix-nd-more, details.ix-nd-gear') : null;
      ixNdPlan(hit && box.contains(hit) ? 'focusin' : 'focusout');
    });
  }
})();
