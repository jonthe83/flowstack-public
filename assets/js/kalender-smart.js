/* Kalenderns smarta delar (bara kund, tenant ≥ 2): Per person, snabbinmatning, Hitta tid, mötesförberedelse och buffert.
   Allt lyssnar på document, så mjuk navigering kan byta ut sidan. Inget sparas härifrån utom buffertvalet; bokningen sparas av formuläret. */
(function () {
  'use strict';
  if (window.__flowKalSmart) {
    return;
  }
  window.__flowKalSmart = true;

  var DESK = window.matchMedia ? window.matchMedia('(min-width: 920px)') : { matches: true };
  var DOW = ['sön', 'mån', 'tis', 'ons', 'tor', 'fre', 'lör'];
  var KEY = 'flow-kal-per-person';
  var NONE = 'Ej tilldelad';
  var perPerson = false;
  var picked = '';
  var cards = [];
  try {
    perPerson = window.localStorage.getItem(KEY) === '1';
  } catch (e) { /* privat läge: valet gäller bara sidan */ }

  function q(name, root) {
    return (root || document).querySelector('[data-js="' + name + '"]');
  }
  function esc(text) {
    return String(text == null ? '' : text).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }
  function getJson(intent, params) {
    var url = new URL(window.location.href);
    var co = url.searchParams.get('co');
    var form = document.getElementById('booking-company');
    url.search = '';
    url.searchParams.set('p', 'bookings');
    url.searchParams.set('co', (form && form.value) || co || '');
    url.searchParams.set('intent', intent);
    Object.keys(params).forEach(function (k) { url.searchParams.set(k, params[k]); });
    return fetch(url.pathname + url.search, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (r) { return r.json(); }).then(function (data) {
      if (!data || data.ok !== true) {
        throw new Error((data && data.error) || 'Det gick inte att hämta. Försök igen.');
      }
      return data;
    });
  }
  function errText(e) {
    return e instanceof TypeError || e instanceof SyntaxError ? 'Det gick inte att hämta. Försök igen.' : e.message;
  }
  /* Öppnar bokningsformuläret ifyllt genom samma väg som «Boka från Att göra» (app.js). Sparar inget. */
  function openSheet(seed) {
    if (typeof window.flowOpenFromReminder !== 'function') {
      return;
    }
    var el = document.getElementById('from-reminder-seed');
    if (!el) {
      el = document.createElement('script');
      el.type = 'application/json';
      el.id = 'from-reminder-seed';
      document.querySelector('.cal-page').appendChild(el);
    }
    el.removeAttribute('data-consumed');
    el.textContent = JSON.stringify(seed);
    window.flowOpenFromReminder();
  }

  /* ---- Per person ---- */
  function setCls(el, name, on) {
    if (el.classList.contains(name) !== on) {
      el.classList.toggle(name, on);
    }
  }
  function people() {
    var all = false;
    var list = [];
    document.querySelectorAll('.cal-filter-people a.cal-check').forEach(function (a) {
      var name = (a.querySelector('.cal-check-label') || a).textContent.trim();
      var av = a.querySelector('.cal-av');
      if (!av) {
        all = a.classList.contains('is-on');
      } else {
        list.push({ name: name, on: a.classList.contains('is-on'), p: av.getAttribute('data-p') || '' });
      }
    });
    var shown = list.filter(function (n) { return all || n.on; });
    return shown.length ? shown : list;
  }
  function nextDay(day) {
    var d = new Date(day + 'T12:00:00');
    d.setDate(d.getDate() + 1);
    return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
  }
  function collect(grid) {
    var seen = {};
    var out = [];
    grid.querySelectorAll('.wg-item:not(.wg-ghost), .wg-out-item').forEach(function (el) {
      var d = el.dataset;
      var key = [d.id || d.title || '', d.starts, d.ends, d.assignees || d.who || ''].join('|');
      if (!d.starts || seen[key]) {
        return;
      }
      seen[key] = true;
      out.push({ el: el, d: d, who: String(d.assignees || d.who || '').split(',').map(function (n) { return n.trim(); }).filter(Boolean) });
    });
    return out.sort(function (a, b) { return a.d.starts < b.d.starts ? -1 : (a.d.starts > b.d.starts ? 1 : 0); });
  }
  function cardHtml(item, day) {
    var d = item.d;
    var time = 'Heldag';
    if (d.allday !== '1') {
      time = (d.starts.slice(0, 10) < day ? '00:00' : d.starts.slice(11, 16)) + '–' + (d.ends.slice(0, 10) > day ? '24:00' : d.ends.slice(11, 16));
    }
    var lead = d.customer || d.title || (item.el.querySelector('.wg-lead') || {}).textContent || 'Bokning';
    var body = '<span class="pp-time">' + esc(time) + '</span><strong>' + esc(lead) + '</strong>'
      + (d.address ? '<span class="pp-addr">' + esc(d.address) + '</span>' : '')
      + (d.travel ? '<span class="pp-travel' + (d.travelShort ? ' is-short' : '') + '">' + esc(d.travel) + '</span>' : '');
    if (!d.id) {
      return '<div class="pp-card is-busy">' + body + '</div>';
    }
    cards.push(item.el);
    return '<button type="button" class="pp-card" data-pp-card="' + (cards.length - 1) + '">' + body + '</button>';
  }
  function renderBoard() {
    var pg = q('cal-page');
    var btn = q('cal-pp');
    if (!pg || !btn) {
      return;
    }
    if (btn.getAttribute('aria-pressed') !== String(perPerson)) {
      btn.setAttribute('aria-pressed', String(perPerson));
      setCls(btn, 'is-on', perPerson);
    }
    var colors = {};
    people().forEach(function (n) { colors[n.name] = n.p; });
    pg.querySelectorAll('.cal-person').forEach(function (el) { // dagvyns rubriker får samma färg som bokningarna
      el.setAttribute('data-p', colors[(el.querySelector('b') || el).textContent] || '');
    });
    var grid = pg.querySelector('.week-grid');
    var dayView = pg.classList.contains('is-day');
    // Dag på dator har redan en kolumn per person i rutnätet (kalender-vyer.js).
    var on = perPerson && !!grid && (dayView ? !DESK.matches : pg.classList.contains('is-week'));
    setCls(pg, 'cal-pp-on', on);
    var box = q('cal-board', pg);
    if (!on) {
      if (box) { box.remove(); }
      return;
    }
    var cols = Array.prototype.slice.call(grid.querySelectorAll('.wg-day-col[data-day]'));
    var items = collect(grid);
    var names = people();
    var known = {};
    names.forEach(function (n) { known[n.name] = true; });
    var loose = function (it) { return !it.who.some(function (n) { return known[n]; }); };
    if (items.some(loose)) {
      names = names.concat([{ name: NONE, p: '' }]);
    }
    if (!names.length || !cols.length) {
      return;
    }
    if (!names.some(function (n) { return n.name === picked; })) {
      picked = names[0].name;
    }
    var shown = DESK.matches ? names : names.filter(function (n) { return n.name === picked; });
    cards = [];
    var html = '<div class="pp-pick" role="group" aria-label="Person">' + names.map(function (n) {
      return '<button type="button" class="pp-chip' + (n.name === picked ? ' is-on' : '') + '" data-p="' + esc(n.p) + '" data-pp-pick="' + esc(n.name)
        + '" aria-pressed="' + (n.name === picked) + '"><i aria-hidden="true"></i>' + esc(n.name) + '</button>';
    }).join('') + '</div><div class="pp-scroll"><table class="pp-table" style="--pp-n:' + shown.length + '"><thead><tr><th class="pp-corner"><span class="pp-sr">Dag</span></th>'
      + shown.map(function (n) {
        return '<th scope="col" data-p="' + esc(n.p) + '"><span class="pp-name"><i aria-hidden="true"></i>' + esc(n.name) + '</span></th>';
      }).join('') + '</tr></thead><tbody>' + cols.map(function (c) {
        var day = c.getAttribute('data-day');
        var end = nextDay(day);
        var d = new Date(day + 'T12:00:00');
        var today = items.filter(function (it) { return it.d.starts < end + 'T00:00' && (it.d.ends > day + 'T00:00' || it.d.starts.slice(0, 10) === day); });
        return '<tr class="' + (c.classList.contains('is-today') ? 'is-today' : '') + (c.classList.contains('is-red') ? ' is-red' : '') + '"><th scope="row"><span>' + DOW[d.getDay()] + '</span><b>' + d.getDate() + '</b></th>'
          + shown.map(function (n) {
            var mine = today.filter(function (it) { return n.name === NONE ? loose(it) : it.who.indexOf(n.name) >= 0; });
            return '<td data-p="' + esc(n.p) + '">' + mine.map(function (it) { return cardHtml(it, day); }).join('')
              + '<button type="button" class="pp-add" data-pp-day="' + day + '" data-pp-who="' + esc(n.name === NONE ? '' : n.name) + '" aria-label="Boka ' + esc(n.name) + ' ' + DOW[d.getDay()] + ' ' + d.getDate() + '">+ Boka</button></td>';
          }).join('') + '</tr>';
      }).join('') + '</tbody></table></div>';
    if (!box) {
      box = document.createElement('div');
      box.className = 'cal-board';
      box.setAttribute('data-js', 'cal-board');
      grid.parentNode.insertBefore(box, grid);
    }
    if (box.__flowHtml !== html) {
      var scroll = box.querySelector('.pp-scroll');
      var left = scroll ? scroll.scrollLeft : 0;
      box.innerHTML = html;
      box.__flowHtml = html;
      box.querySelector('.pp-scroll').scrollLeft = left;
    }
  }
  var queued = false;
  function later() {
    if (queued) {
      return;
    }
    queued = true;
    window.requestAnimationFrame(function () {
      queued = false;
      renderBoard();
    });
  }

  /* ---- Snabbinmatning ---- */
  var quickGen = 0;
  var quickTimer = 0;
  var quick = null; // { text, data } för det som visas
  function quickText() {
    var input = q('cal-quick-in');
    return input ? input.value.trim() : '';
  }
  function quickPaint(html) {
    var out = q('cal-quick-out');
    if (out) {
      out.innerHTML = html;
      out.hidden = html === '';
    }
  }
  function quickLoad() {
    var text = quickText();
    var gen = ++quickGen;
    window.clearTimeout(quickTimer);
    if (text === '') {
      quick = null;
      quickPaint('');
      return Promise.resolve(null);
    }
    if (quick && quick.text === text) {
      return Promise.resolve(quick.data);
    }
    return getJson('calendar-quick', { q: text }).then(function (data) {
      if (gen !== quickGen) {
        return null;
      }
      quick = { text: text, data: data };
      if (!data.seed) {
        quickPaint('<span>Jag förstår inte dagen eller tiden. Prova «tis 14» eller «14 jan kl 9».</span>');
        return data;
      }
      var s = data.seed;
      quickPaint('<b>' + esc(data.when) + '</b>'
        + [s.name, s.assignee, s.address, ((s.postal || '') + ' ' + (s.city || '')).trim(), s.notes].filter(Boolean).map(function (t) { return '<span>' + esc(t) + '</span>'; }).join('')
        + (data.hits.length ? '<span class="cal-quick-hits">Vem menar du? ' + data.hits.map(function (h, i) {
          return '<button type="button" class="cal-quick-hit" data-quick-hit="' + i + '">' + esc([h.name, h.city].filter(Boolean).join(', ')) + '</button>';
        }).join('') + '</span>' : ''));
      return data;
    }).catch(function (e) {
      if (gen === quickGen) {
        quickPaint('<span class="is-error">' + esc(errText(e)) + '</span>');
      }
      return null;
    });
  }
  function quickOpen(hit) {
    quickLoad().then(function (data) {
      if (!data || !data.seed) {
        return;
      }
      var seed = Object.assign({}, data.seed);
      if (hit) {
        Object.assign(seed, hit);
        if (data.seed.address || data.seed.postal) { // den skrivna adressen gäller före kontaktens
          Object.assign(seed, { address: data.seed.address, postal: data.seed.postal, city: data.seed.city });
        }
      }
      var input = q('cal-quick-in');
      input.value = '';
      quick = null;
      quickPaint('');
      openSheet(seed);
    });
  }

  /* ---- Hitta tid ---- */
  var findGen = 0;
  /* Tömmer förslagen; ett svar som fortfarande hämtas ritas inte. */
  function findClear() {
    findGen++;
    q('find-out').innerHTML = '';
  }
  function findSync() {
    var on = {};
    document.querySelectorAll('#booking-form input[name="assignees[]"]:checked').forEach(function (b) { on[b.value] = true; });
    document.querySelectorAll('#booking-form [data-find-who]').forEach(function (b) { b.checked = !!on[b.value]; });
    findClear();
  }
  function findToggle(open) {
    var panel = q('find-panel');
    if (panel) {
      panel.hidden = !open;
      q('find-toggle').setAttribute('aria-expanded', String(open));
    }
  }
  /* Ny bokning i arket: inget från den förra får ligga kvar. Slår upp elementen varje gång, arket byts vid mjuk navigering. */
  function findReset() {
    if (!q('find-panel')) {
      return;
    }
    findToggle(false);
    findClear();
    document.querySelectorAll('#booking-form [data-find-who]').forEach(function (b) { b.checked = false; });
    q('find-len').selectedIndex = 0;
  }
  function findNames() {
    return Array.prototype.map.call(document.querySelectorAll('#booking-form [data-find-who]:checked'), function (b) { return b.value; });
  }
  function findGo() {
    var gen = ++findGen;
    var out = q('find-out');
    var val = function (id) { return ((document.getElementById(id) || {}).value || '').trim(); };
    out.innerHTML = '<p class="find-note">Letar…</p>';
    getJson('calendar-find', {
      people: findNames().join(','),
      minutes: q('find-len').value,
      exclude: val('booking-id'),
      address: [val('booking-address'), (val('booking-postal') + ' ' + val('booking-city')).trim()].filter(Boolean).join(', ')
    }).then(function (data) {
      if (gen === findGen) {
        out.innerHTML = (data.warning ? '<p class="find-note is-error" role="alert">' + esc(data.warning) + '</p>' : '') + (data.slots.length ? data.slots.map(function (s) {
          return '<button type="button" class="find-slot" data-day="' + esc(s.day) + '" data-start="' + esc(s.start) + '" data-end="' + esc(s.end) + '">' + esc(s.label) + '</button>';
        }).join('') : '<p class="find-note">Ingen gemensam ledig tid de närmaste 14 dagarna. Prova en kortare tid eller färre personer.</p>');
      }
    }).catch(function (e) {
      if (gen === findGen) {
        out.innerHTML = '<p class="find-note is-error" role="alert">' + esc(errText(e)) + '</p>';
      }
    });
  }
  function findUse(slot) {
    var day = document.getElementById('booking-start-day');
    document.getElementById('booking-start-time').value = slot.dataset.start;
    document.getElementById('booking-end-time').value = slot.dataset.end;
    day.value = slot.dataset.day;
    day.dispatchEvent(new Event('change', { bubbles: true })); // app.js läser dag, start och slut och uppdaterar formuläret
    var names = findNames();
    document.querySelectorAll('#booking-form input[name="assignees[]"]').forEach(function (b) {
      var want = names.indexOf(b.value) >= 0;
      if (b.checked !== want) {
        b.checked = want;
        b.dispatchEvent(new Event('change', { bubbles: true }));
      }
    });
    findToggle(false);
    q('find-toggle').focus();
  }

  /* ---- Mötesförberedelse ---- */
  var prepGen = 0;
  function prepList(title, rows) {
    return rows.length ? '<h3>' + title + '</h3><ul>' + rows.map(function (r) {
      var text = '<span class="prep-t">' + esc(r.title) + '</span><span class="prep-s">' + esc([r.when, r.sub].filter(Boolean).join(' · ')) + '</span>';
      return '<li>' + (r.href ? '<a href="' + esc(r.href) + '">' + text + '</a>' : '<div>' + text + '</div>') + '</li>';
    }).join('') + '</ul>' : '';
  }
  function prepTabs(box) {
    if (box.closest('form')) { // ny flik: ändringar i arket ska inte gå förlorade
      box.querySelectorAll('a').forEach(function (a) { a.target = '_blank'; a.rel = 'noopener'; });
    }
  }
  function prepShow(box, el) {
    var gen = ++prepGen;
    if (!box) {
      return;
    }
    box.hidden = !el;
    if (!el) {
      box.innerHTML = '';
      return;
    }
    var d = el.dataset;
    var travel = d.travel ? '<p class="prep-travel' + (d.travelShort ? ' is-short' : '') + '">' + esc(d.travel) + '</p>' : '';
    box.innerHTML = travel + '<p class="prep-note">Hämtar kontakt och historik…</p>';
    getJson('calendar-prep', { id: d.id || '', series_id: d.series || '', occ: d.occ || '' }).then(function (data) {
      if (gen !== prepGen) {
        return;
      }
      var c = data.contact;
      var own = prepList('Interna anteckningar', data.interna || []);
      if (!c) {
        box.innerHTML = travel + '<p class="prep-note">Ingen kontakt är kopplad till bokningen.</p>' + own;
        prepTabs(box);
        return;
      }
      var lists = own + prepList('Öppna affärer', data.affarer) + prepList('Senaste mejl', data.mejl)
        + prepList('Anteckningar', data.anteckningar) + prepList('Tidigare bokningar', data.bokningar);
      box.innerHTML = travel + '<a class="prep-contact" href="' + esc(c.href) + '"><span class="prep-av" aria-hidden="true">' + esc(c.name.charAt(0).toUpperCase())
        + '</span><span><b>' + esc(c.name) + '</b><span class="prep-s">' + esc(c.sub) + '</span></span></a>'
        + (lists || '<p class="prep-note">Ingen tidigare historik.</p>');
      prepTabs(box);
    }).catch(function (e) {
      if (gen === prepGen) {
        box.innerHTML = travel + '<p class="prep-note is-error">' + esc(errText(e)) + '</p>';
      }
    });
  }
  /* «Skriv mötesanteckning»: servern hämtar titel, tid och kund ur bokningen och öppnar den anteckning som redan finns. */
  function noteFor(el) {
    var form = document.getElementById('cal-note-form');
    document.querySelectorAll('[data-js="cal-note"]').forEach(function (b) { b.hidden = !el || !form; });
    if (el && form) {
      form.elements.booking_id.value = el.dataset.id || '';
      form.elements.series_id.value = el.dataset.series || '';
      form.elements.occ.value = el.dataset.occ || '';
    }
  }
  document.addEventListener('flow:cal-read', function (ev) { prepShow(q('cal-prep'), ev.detail); noteFor(ev.detail); });
  document.addEventListener('flow:cal-edit', function (ev) {
    findReset();
    prepShow(q('cal-prep-sheet'), ev.detail);
    noteFor(ev.detail);
  });

  /* ---- Händelser ---- */
  document.addEventListener('click', function (ev) {
    var t = ev.target && ev.target.closest ? ev.target.closest('button') : null;
    if (!t) {
      return;
    }
    var js = t.getAttribute('data-js');
    if (js === 'cal-pp') {
      perPerson = !perPerson;
      try { window.localStorage.setItem(KEY, perPerson ? '1' : '0'); } catch (e) { /* valet gäller bara sidan */ }
      renderBoard();
      window.dispatchEvent(new Event('resize')); // rutnätet mäter sin höjd igen
    } else if (js === 'find-toggle') {
      var open = q('find-panel').hidden;
      if (open) { findSync(); }
      findToggle(open);
    } else if (js === 'find-go') {
      findGo();
    } else if (t.classList.contains('find-slot')) {
      findUse(t);
    } else if (t.hasAttribute('data-pp-pick')) {
      picked = t.getAttribute('data-pp-pick');
      renderBoard();
    } else if (t.hasAttribute('data-pp-card')) {
      var card = cards[+t.getAttribute('data-pp-card')];
      if (card) {
        card.flowAnchor = t; // showSheet i app.js placerar arket här
        card.click();
      }
    } else if (t.hasAttribute('data-pp-day')) {
      var day = t.getAttribute('data-pp-day');
      openSheet({ id: 0, starts: day + 'T09:00', ends: day + 'T10:00', assignee: t.getAttribute('data-pp-who') });
    } else if (t.hasAttribute('data-quick-hit') && quick) {
      quickOpen(quick.data.hits[+t.getAttribute('data-quick-hit')]);
    }
  });
  document.addEventListener('input', function (ev) {
    if (ev.target.matches && ev.target.matches('[data-js="cal-quick-in"]')) {
      window.clearTimeout(quickTimer);
      quickTimer = window.setTimeout(quickLoad, 250);
    }
  });
  document.addEventListener('submit', function (ev) {
    if (ev.target.matches('[data-js="cal-quick"]')) {
      ev.preventDefault();
      quickOpen(null);
    }
  });
  document.addEventListener('change', function (ev) {
    var sel = ev.target;
    if (sel.matches && sel.matches('[data-find-who], [data-js="find-len"]')) {
      findClear(); // förslagen gällde de förra personerna eller längden
      return;
    }
    if (sel.matches && sel.matches('[data-js="cal-ext"]')) {
      save({ action: 'booking.external', what: sel.value, on: sel.checked ? '1' : '' }, 'cal-ext-note', function () {
        sel.checked = !sel.checked;
      });
      return;
    }
    if (sel.matches && sel.matches('[data-js="cal-buffer"]')) {
      save({ action: 'booking.buffer', buffer: sel.value }, 'cal-buffer-note');
    }
  });
  function save(fields, noteName, undo) {
    var note = q(noteName);
    fetch(document.getElementById('booking-form').getAttribute('action'), {
      method: 'POST',
      credentials: 'same-origin',
      body: new URLSearchParams(fields),
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '' }
    }).then(function (r) { return r.json(); }).then(function (data) {
      if (!data || data.ok !== true) {
        throw new Error((data && data.error) || 'Det gick inte att spara.');
      }
      window.location.reload(); // varningar och externa händelser räknas av servern
    }).catch(function (e) {
      if (undo) {
        undo();
      }
      note.textContent = e instanceof TypeError || e instanceof SyntaxError ? 'Det gick inte att spara. Försök igen.' : e.message;
    });
  }
  document.addEventListener('close', function (ev) { // bubblar inte, men fångas här även för ett ark som bytts ut
    if (ev.target.id === 'booking-sheet') {
      findReset();
    }
  }, true);

  if (DESK.addEventListener) {
    DESK.addEventListener('change', later);
  }
  window.addEventListener('flow:nav', later);
  [document.querySelector('main.main') || document.body, document.querySelector('.chrome .side-slot')].forEach(function (host) {
    if (host) {
      new MutationObserver(later).observe(host, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
    }
  });
  renderBoard();
})();
