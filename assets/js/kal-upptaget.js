/* Bokningsarket: egen månadsväljare med upptagna dagar, lista «Redan bokat den dagen» och varning vid krock.
   Skrivskyddad (intent=calendar-occupancy). Sparflödet och värdelistorna rörs inte. Saknas JS eller svar används webbläsarens väljare. */
(function () {
  'use strict';
  var sheet = document.getElementById('booking-sheet');
  var dayInput = document.getElementById('booking-start-day');
  var startSel = document.getElementById('booking-start-time');
  var endSel = document.getElementById('booking-end-time');
  var idField = document.getElementById('booking-id');
  var whenField = dayInput && dayInput.closest('.field-when');
  if (!sheet || !dayInput || !startSel || !endSel || !whenField) {
    return;
  }
  var MONTHS = ['januari', 'februari', 'mars', 'april', 'maj', 'juni', 'juli', 'augusti', 'september', 'oktober', 'november', 'december'];
  var DOW = ['mån', 'tis', 'ons', 'tors', 'fre', 'lör', 'sön'];
  var cache = {};
  var bypass = false;
  var viewMonth = '';

  var box = document.createElement('div');
  box.className = 'upt';
  box.innerHTML = '<div class="upt-pop" hidden role="dialog" aria-label="Välj dag"></div>' +
    '<div class="upt-list" hidden></div><p class="upt-warn" role="alert" hidden></p>';
  whenField.parentNode.insertBefore(box, whenField.nextSibling);
  var pop = box.querySelector('.upt-pop');
  var list = box.querySelector('.upt-list');
  var warn = box.querySelector('.upt-warn');

  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function iso(y, m, d) { return y + '-' + pad(m + 1) + '-' + pad(d); }
  function bookingId() { return String((idField && idField.value) || ''); }
  function isOpen() { return sheet.hasAttribute('open') || sheet.open === true; }

  function load(month) {
    var key = month + '|' + bookingId();
    if (cache[key]) {
      return Promise.resolve(cache[key]);
    }
    var url = new URL(window.location.href);
    ['open', 'intent', 'month', 'exclude'].forEach(function (k) { url.searchParams.delete(k); });
    url.searchParams.set('intent', 'calendar-occupancy');
    url.searchParams.set('month', month);
    if (bookingId() !== '') {
      url.searchParams.set('exclude', bookingId());
    }
    return fetch(url.pathname + url.search, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (r) { return r.json(); }).then(function (data) {
      if (!data || data.ok !== true || !data.days) {
        throw new Error('upptaget');
      }
      cache[key] = data;
      return data;
    });
  }

  function monthOf(v) { return /^\d{4}-\d{2}-\d{2}$/.test(v) ? v.slice(0, 7) : ''; }

  function draw(data) {
    var parts = viewMonth.split('-');
    var y = +parts[0], m = +parts[1] - 1;
    var first = new Date(y, m, 1);
    var lead = (first.getDay() + 6) % 7;
    var total = new Date(y, m + 1, 0).getDate();
    var now = new Date();
    var today = iso(now.getFullYear(), now.getMonth(), now.getDate());
    var h = '<div class="upt-head"><button type="button" class="upt-arr" data-step="-1" aria-label="Föregående månad">‹</button>' +
      '<strong>' + MONTHS[m] + ' ' + y + '</strong>' +
      '<button type="button" class="upt-arr" data-step="1" aria-label="Nästa månad">›</button></div><div class="upt-grid">';
    DOW.forEach(function (d) { h += '<span class="upt-dow">' + d + '</span>'; });
    for (var i = 0; i < lead; i++) { h += '<span></span>'; }
    for (var d = 1; d <= total; d++) {
      var key = iso(y, m, d);
      var info = data && data.days ? data.days[key] : null;
      var cls = 'upt-day' + (info ? ' is-' + info.state : '') + (key === dayInput.value ? ' is-on' : '') + (key === today ? ' is-today' : '');
      h += '<button type="button" class="' + cls + '" data-day="' + key + '">' + d + '</button>';
    }
    h += '</div><p class="upt-legend">Röd = 09–10 och 14–15 bokade · Gul = något bokat</p>';
    pop.innerHTML = h;
  }

  function openPicker() {
    var cur = monthOf(dayInput.value);
    if (!cur) {
      var n = new Date();
      cur = n.getFullYear() + '-' + pad(n.getMonth() + 1);
    }
    viewMonth = cur;
    load(viewMonth).then(function (data) {
      draw(data);
      pop.hidden = false;
    }).catch(function () {
      bypass = true;
      try { dayInput.showPicker(); } catch (e) { dayInput.focus(); }
      bypass = false;
    });
  }

  function step(delta) {
    var p = viewMonth.split('-');
    var d = new Date(+p[0], +p[1] - 1 + delta, 1);
    viewMonth = d.getFullYear() + '-' + pad(d.getMonth() + 1);
    load(viewMonth).then(draw).catch(function () { draw(null); });
  }

  pop.addEventListener('click', function (ev) {
    var t = ev.target.closest('button');
    if (!t) { return; }
    if (t.dataset.step) { step(+t.dataset.step); return; }
    if (t.dataset.day) {
      dayInput.value = t.dataset.day;
      pop.hidden = true;
      dayInput.dispatchEvent(new Event('input', { bubbles: true }));
      dayInput.dispatchEvent(new Event('change', { bubbles: true }));
    }
  });

  dayInput.addEventListener('click', function (ev) {
    if (bypass || !isOpen()) { return; }
    ev.stopImmediatePropagation();
    ev.preventDefault();
    if (pop.hidden) { openPicker(); } else { pop.hidden = true; }
  }, true);
  dayInput.addEventListener('keydown', function (ev) {
    if (bypass || !isOpen()) { return; }
    if (ev.key === 'Enter' || ev.key === ' ') {
      ev.stopImmediatePropagation();
      ev.preventDefault();
      openPicker();
    }
  }, true);
  document.addEventListener('click', function (ev) {
    if (!pop.hidden && ev.composedPath().indexOf(pop) === -1 && ev.composedPath().indexOf(dayInput) === -1) { pop.hidden = true; }
  });

  function clearMarks(sel) {
    Array.prototype.forEach.call(sel.options, function (o) {
      if (o.dataset.uptOrig !== undefined) {
        o.textContent = o.dataset.uptOrig;
        o.classList.remove('upt-busy');
      }
    });
  }
  function mark(sel, items, isEnd) {
    Array.prototype.forEach.call(sel.options, function (o) {
      if (!o.value) { return; }
      if (o.dataset.uptOrig === undefined) { o.dataset.uptOrig = o.textContent; }
      var hit = items.some(function (it) {
        return !it.all_day && (isEnd ? (o.value > it.start && o.value <= it.end) : (o.value >= it.start && o.value < it.end));
      });
      if (hit) {
        o.textContent = o.dataset.uptOrig + ' · bokad';
        o.classList.add('upt-busy');
      }
    });
  }

  function refresh() {
    var day = dayInput.value;
    clearMarks(startSel);
    clearMarks(endSel);
    list.hidden = true;
    warn.hidden = true;
    if (!isOpen() || !monthOf(day)) { return; }
    load(monthOf(day)).then(function (data) {
      if (day !== dayInput.value) { return; }
      var info = data.days[day];
      var items = info ? info.items : [];
      if (!items.length) { return; }
      var h = '<strong>Redan bokat den dagen</strong><ul>';
      items.slice(0, 6).forEach(function (it) {
        var t = document.createElement('span');
        t.textContent = it.time + ' · ' + String(it.title).slice(0, 40);
        h += '<li>' + t.innerHTML + '</li>';
      });
      h += '</ul>' + (items.length > 6 ? '<span class="upt-more">+' + (items.length - 6) + ' till</span>' : '');
      list.innerHTML = h;
      list.hidden = false;
      mark(startSel, items, false);
      mark(endSel, items, true);
      var s = startSel.value, e = endSel.value;
      if (s && e) {
        var c = items.filter(function (it) { return it.all_day || (s < it.end && e > it.start); })[0];
        if (c) {
          var span = c.all_day ? 'heldag' : 'kl ' + c.start + '–' + c.end;
          var w = 'Det finns redan en bokning ' + span + ' (' + String(c.title).slice(0, 40) + ') den här tiden. Du kan ändå spara.';
          warn.textContent = w;
          warn.hidden = false;
        }
      }
    }).catch(function () {});
  }

  [dayInput, startSel, endSel].forEach(function (el) {
    el.addEventListener('change', refresh);
    el.addEventListener('input', refresh);
  });
  new MutationObserver(function () {
    cache = {};
    pop.hidden = true;
    setTimeout(refresh, 50);
    setTimeout(refresh, 400);
  }).observe(sheet, { attributes: true, attributeFilter: ['open'] });
  var form = sheet.querySelector('form');
  if (form) {
    form.addEventListener('submit', function () { cache = {}; });
  }
})();
