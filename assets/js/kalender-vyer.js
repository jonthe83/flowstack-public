/* Kalender, ny design (Design 3/4). Rör inte bokningar, drag-och-släpp eller ramväxling i app.js.
   1) På dator flyttas vyväxlaren (.cal-views) och filterpanelen (.cal-side) in i sidopanelens .side-slot, tillbaka på mobil.
   2) Dag (dator): en kolumn per montör för dagen. Vågorna placeras av CSS (--who-i/--who-n).
      Vecka visar alltid fem dagkolumner mån–fre (07–17) på dator och mobil, utan personkolumner.
   3) Dag (mobil, m-06): dagremsa + lista över dagen. Raderna är knappar som klickar på det riktiga kortet i det dolda rutnätet. */
(function () {
  'use strict';
  if (window.__flowKalVyer) {
    return;
  }
  window.__flowKalVyer = true;

  var DESK = window.matchMedia ? window.matchMedia('(min-width: 920px)') : { matches: true };
  var DOW = ['Sön', 'Mån', 'Tis', 'Ons', 'Tor', 'Fre', 'Lör'];
  var homes = {};
  var msel = '';
  var mrows = [];
  var JOB = { sol: 'Sol', batteri: 'Batteri', laddbox: 'Elbilsladdare', service: 'Service' };

  function page() {
    return document.querySelector('[data-js="cal-page"]');
  }

  function esc(text) {
    return String(text).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  /* Rör bara klassen när den ändras: observatören lyssnar på class och får annars en evig slinga. */
  function setCls(el, name, on) {
    if (el.classList.contains(name) !== on) {
      el.classList.toggle(name, on);
    }
  }

  function park(key, node) {
    // Efter mjuk navigering byts main/header; ersätt då ankaret som hamnat utanför sidan.
    if (!node || (homes[key] && document.contains(homes[key])) || !node.parentNode || node.closest('.side-slot')) {
      return;
    }
    var mark = document.createComment('cal-home-' + key);
    node.parentNode.insertBefore(mark, node);
    homes[key] = mark;
  }

  function giveBack(key, node) {
    var mark = homes[key];
    if (node && mark && document.contains(mark) && node.parentNode !== mark.parentNode) {
      mark.parentNode.insertBefore(node, mark);
    }
  }

  function place() {
    var pg = page();
    var slot = document.querySelector('.chrome .side-slot');
    var wrap = slot ? slot.querySelector('.cal-slot') : null;
    if (!pg) {
      if (wrap) {
        wrap.remove();
      }
      return;
    }
    setCls(pg, 'cal-docked', !!(DESK.matches && slot));
    var views = pg.querySelector('.cal-views') || (wrap && wrap.querySelector('.cal-views'));
    var side = document.getElementById('cal-side');
    if (DESK.matches && slot) {
      if (!wrap) {
        wrap = document.createElement('div');
        wrap.className = 'cal-slot';
        slot.appendChild(wrap);
      }
      park('views', views);
      park('side', side);
      Array.prototype.forEach.call(wrap.children, function (child) {
        if (child !== views && child !== side && !child.classList.contains('cal-slot-label')) {
          child.remove();
        }
      });
      if (!wrap.querySelector('.cal-slot-label')) {
        var label = document.createElement('div');
        label.className = 'cal-slot-label';
        label.textContent = 'Kalender';
        wrap.insertBefore(label, wrap.firstChild);
      }
      if (views && views.parentNode !== wrap) {
        wrap.insertBefore(views, wrap.querySelector('.cal-slot-label').nextSibling);
      }
      if (side && side.parentNode !== wrap) {
        wrap.appendChild(side);
      }
    } else {
      giveBack('views', views);
      giveBack('side', side);
      if (wrap) {
        wrap.remove();
      }
    }
  }

  function dayCols(grid) {
    return Array.prototype.slice.call(grid.querySelectorAll('.wg-day-col[data-day]'));
  }

  function peopleNames() {
    var box = document.querySelector('.cal-filter-people');
    var names = [];
    var all = false;
    if (!box) {
      return names;
    }
    box.querySelectorAll('a.cal-check').forEach(function (a) {
      var label = (a.querySelector('.cal-check-label') || a).textContent.trim();
      if (label === 'Alla') {
        all = a.classList.contains('is-on');
      } else {
        names.push({ name: label, on: a.classList.contains('is-on') });
      }
    });
    var shown = names.filter(function (n) { return all || n.on; });
    return (shown.length ? shown : names).map(function (n) { return n.name; });
  }

  function split() {
    var pg = page();
    return !!pg && DESK.matches && pg.classList.contains('is-day');
  }

  function render() {
    var pg = page();
    var grid = pg ? pg.querySelector('.week-grid') : null;
    if (!pg) {
      return;
    }
    var on = split() && !!grid;
    setCls(pg, 'cal-split', on);
    if (!on || !grid) {
      pg.querySelectorAll('.is-off').forEach(function (el) { setCls(el, 'is-off', false); });
      return;
    }
    var head = pg.querySelector('[data-js="cal-split-head"]');
    if (!head) {
      head = document.createElement('div');
      head.className = 'cal-split-head';
      head.setAttribute('data-js', 'cal-split-head');
      grid.parentNode.insertBefore(head, grid);
    }
    var names = peopleNames();
    // Poster utan känd montör får en smal kolumn sist i stället för att täcka alla.
    var extra = !!grid.querySelector('.wg-day-col [data-who-none]');
    if (extra) {
      names.push('Ej tilldelad');
    }
    if (pg.style.getPropertyValue('--who-x') !== (extra ? '1' : '0')) {
      pg.style.setProperty('--who-x', extra ? '1' : '0');
    }
    var people = names.map(function (n) {
      return '<span class="cal-person"><span class="cal-person-av" aria-hidden="true">' + esc(n.charAt(0).toUpperCase())
        + '</span><b>' + esc(n) + '</b></span>';
    }).join('');
    var html = '<div class="cal-people" data-js="cal-people" style="--who-n: ' + Math.max(1, names.length) + '">' + people + '</div>';
    if (head.__flowHtml !== html) {
      head.innerHTML = html;
      head.__flowHtml = html;
    }
  }

  function jobOf(item) {
    var m = /(?:^|\s)is-(sol|batteri|laddbox|service)(?:\s|$)/.exec(item.className);
    return m ? m[1] : '';
  }

  function shortWeek(text) {
    var m = /^(v\d+ · )(\d+) (\S+?)(?: \d{4})?–(\d+) (\S+?)(?: \d{4})?$/.exec(text || '');
    return m ? m[1] + m[2] + ' ' + m[3].slice(0, 3) + '–' + m[4] + ' ' + m[5].slice(0, 3) : text;
  }

  function renderMobile() {
    var pg = page();
    if (!pg) {
      return;
    }
    var grid = pg.querySelector('.week-grid');
    var on = !DESK.matches && !!grid && pg.classList.contains('is-day');
    setCls(pg, 'cal-mlist-on', on);
    var box = pg.querySelector('[data-js="cal-mlist"]');
    // Rutnätet ligger utanför bild på telefon: ur tabbordning och skärmläsare (programmatiska klick går fram).
    if (grid && grid.inert !== on) {
      grid.inert = on;
    }
    // Mobilrubriken: vecka över två månader med korta månadsnamn (som cal-phone-label), annars klipps slutdatumet vid 390 px.
    var label = pg.querySelector('.week-label');
    if (label) {
      var cur = label.textContent;
      if (cur !== label.__flowShown) {
        label.__flowLong = cur;
      }
      var want = !DESK.matches && pg.classList.contains('is-week') ? shortWeek(label.__flowLong) : label.__flowLong;
      if (cur !== want) {
        label.textContent = want;
      }
      label.__flowShown = want;
    }
    if (!on) {
      if (box) {
        box.remove();
      }
      return;
    }
    var cols = dayCols(grid);
    if (!cols.length) {
      return;
    }
    var days = cols.map(function (c) { return c.getAttribute('data-day'); });
    if (days.indexOf(msel) < 0) {
      msel = (cols.filter(function (c) { return c.classList.contains('is-today'); })[0]
        || cols.filter(function (c) { return !!c.querySelector('.wg-item'); })[0] || cols[0]).getAttribute('data-day');
    }
    if (!box) {
      box = document.createElement('div');
      box.className = 'cal-mlist';
      box.setAttribute('data-js', 'cal-mlist');
      grid.parentNode.insertBefore(box, grid);
    }
    var col = cols[days.indexOf(msel)];
    var dayIdx = days.indexOf(msel);
    var lead = function (el) { return el.querySelector('.wg-lead'); };
    // Heldag överst, sedan före 07, dagens kort och efter 17.
    var entries = [];
    grid.querySelectorAll('.wg-allday-item[data-wave="bookings"]').forEach(function (el) {
      var m = /(\d+)\s*\/\s*span\s*(\d+)/.exec(el.style.gridColumn || '');
      if (m && dayIdx + 2 >= +m[1] && dayIdx + 2 < +m[1] + +m[2] && lead(el)) {
        entries.push({ el: el, time: 'Heldag', lead: lead(el).textContent });
      }
    });
    var outs = function (when) {
      grid.querySelectorAll('.wg-out.is-' + when + ' .wg-out-cell[data-day="' + msel + '"] .wg-out-item[data-wave="bookings"]').forEach(function (el) {
        var t = el.querySelector('.wg-out-time');
        entries.push({ el: el, time: t ? t.textContent : '', lead: el.textContent.replace(t ? t.textContent : '', '') });
      });
    };
    outs('early');
    Array.prototype.forEach.call(col.querySelectorAll('.wg-item'), function (el) {
      if (lead(el)) {
        entries.push({ el: el, time: (el.querySelector('.wg-time') || {}).textContent || '', lead: lead(el).textContent });
      }
    });
    outs('late');
    var items = entries.map(function (e) { return e.el; });
    var strip = days.map(function (day, i) {
      var d = new Date(day + 'T12:00:00');
      var cls = 'cal-mday' + (day === msel ? ' is-sel' : '') + (cols[i].classList.contains('is-today') ? ' is-today' : '');
      return '<button type="button" class="' + cls + '" data-mpick="' + esc(day) + '"><span>' + DOW[d.getDay()] + '</span><b>' + d.getDate() + '</b></button>';
    }).join('');
    var rows = entries.map(function (entry, i) {
      var el = entry.el;
      var meta = [el.getAttribute('data-customer') || (el.querySelector('.wg-meta') || {}).textContent || '', JOB[jobOf(el)] || '', el.getAttribute('data-assignees') || '']
        .map(function (t) { return String(t).trim(); }).filter(Boolean).join(' · ');
      return '<button type="button" class="cal-mrow is-' + (jobOf(el) || 'none') + '" data-mrow="' + i + '"><span class="cal-mrow-t">' + esc(entry.time.trim())
        + '</span><span class="cal-mrow-b"><strong>' + esc(entry.lead.trim()) + '</strong><span>' + esc(meta) + '</span></span></button>';
    }).join('') || '<p class="cal-mempty">Inga bokningar den här dagen.</p>';
    var html = '<div class="cal-mstrip">' + strip + '</div><div class="cal-mrows">' + rows + '</div>';
    mrows = items;
    if (box.__flowHtml !== html) {
      box.innerHTML = html;
      box.__flowHtml = html;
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
      place();
      render();
      renderMobile();
    });
  }

  document.addEventListener('click', function (event) {
    var pick = event.target && event.target.closest ? event.target.closest('.cal-mday[data-mpick]') : null;
    if (pick) {
      event.preventDefault();
      msel = pick.getAttribute('data-mpick') || msel;
      renderMobile();
      return;
    }
    var row = event.target && event.target.closest ? event.target.closest('.cal-mrow[data-mrow]') : null;
    if (row) {
      var orig = mrows[+row.getAttribute('data-mrow')];
      if (orig) {
        orig.click();
      }
      return;
    }
  });

  if (DESK.addEventListener) {
    DESK.addEventListener('change', later);
  }
  window.addEventListener('flow:nav', later);
  window.addEventListener('resize', later);
  var host = document.querySelector('main.main') || document.body;
  new MutationObserver(later).observe(host, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
  var filterHost = document.querySelector('.chrome .side-slot');
  if (filterHost) {
    new MutationObserver(later).observe(filterHost, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
  }
  // Visa-menyn (details) stängs vid val och vid klick utanför.
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    document.querySelectorAll('details.cal-visa-pick[open]').forEach(function (d) {
      if (!d.contains(t) || (t.closest && t.closest('.cal-visa-menu a'))) {
        d.removeAttribute('open');
      }
    });
  });
  later();
  place();
  render();
  renderMobile();
})();
