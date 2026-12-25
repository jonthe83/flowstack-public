(function () {
  var zone = document.querySelector('[data-esign-drop]');
  var input = document.getElementById('esign-pdf');
  if (zone && input) {
    ['dragenter', 'dragover'].forEach(function (name) {
      zone.addEventListener(name, function (ev) {
        ev.preventDefault();
        zone.classList.add('is-over');
      });
    });
    ['dragleave', 'drop'].forEach(function (name) {
      zone.addEventListener(name, function (ev) {
        ev.preventDefault();
        zone.classList.remove('is-over');
      });
    });
    zone.addEventListener('drop', function (ev) {
      var files = ev.dataTransfer && ev.dataTransfer.files;
      if (!files || !files.length) return;
      input.files = files;
    });
  }

  // «+ Nytt dokument» öppnar filväljaren; utan skript hoppar länken till uppladdningsraden.
  var fresh = document.querySelector('[data-esign-new]');
  if (fresh && input) {
    fresh.addEventListener('click', function (ev) {
      ev.preventDefault();
      if (zone && zone.scrollIntoView) zone.scrollIntoView({ block: 'nearest' });
      input.click();
    });
  }

  function token() {
    var meta = document.querySelector('meta[name="csrf"]');
    return meta ? meta.getAttribute('content') || '' : '';
  }

  // Mjuk navigering (shell.js) kör skriptet igen. Dokumentlyssnarna får bara bindas
  // en gång, annars ser lyssnare nummer två formuläret som upptaget och stoppar det.
  var firstRun = !window.__flowEsignDocBound;
  window.__flowEsignDocBound = true;

  if (firstRun) document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form || !form.closest || !form.closest('.esign')) return;
    // Stoppades formuläret av en annan lyssnare (till exempel placeraren) skickas inget: stäng inte av knapparna.
    if (ev.defaultPrevented) return;
    if (form.getAttribute('data-esign-busy') === '1') {
      ev.preventDefault();
      return;
    }
    form.setAttribute('data-esign-busy', '1');
    var chosen = ev.submitter || null;
    // Avstängda knappar följer inte med i formulärdatat, inte heller den man tryckte på.
    // Kopiera knappens name/value till ett dolt fält innan knapparna stängs av.
    // Finns redan ett dolt fält med samma namn sätts bara värdet.
    form.querySelectorAll('input[data-esign-submitter]').forEach(function (old) {
      old.parentNode.removeChild(old);
    });
    if (chosen && chosen.name) {
      var existing = null;
      var nodes = form.querySelectorAll('input[type="hidden"]');
      for (var n = 0; n < nodes.length; n++) {
        if (nodes[n].getAttribute('name') === chosen.name) {
          existing = nodes[n];
          break;
        }
      }
      if (existing) {
        existing.value = chosen.value || '';
      } else {
        var carry = document.createElement('input');
        carry.type = 'hidden';
        carry.name = chosen.name;
        carry.value = chosen.value || '';
        carry.setAttribute('data-esign-submitter', '1');
        form.appendChild(carry);
      }
    }
    form.querySelectorAll('button[type="submit"]').forEach(function (btn) {
      btn.disabled = true;
    });
    if (!chosen) return;
    var value = chosen.getAttribute('value') || '';
    if (value === 'esign.create') {
      chosen.textContent = 'Sparar…';
      return;
    }
    if (value === 'esign.send' || value === 'esign.send_new') {
      chosen.textContent = 'Skickar…';
    }
  });

  document.querySelectorAll('[data-esign-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var id = btn.getAttribute('data-esign-copy') || '';
      var body = new URLSearchParams();
      body.set('action', 'esign.copy');
      body.set('id', id);
      body.set('_csrf', token());
      var label = btn.textContent;
      var card = btn.closest('.esign-card');
      var status = card ? card.querySelector('[data-esign-status]') : null;
      function show(text) {
        btn.textContent = text;
        if (!status) return;
        status.hidden = false;
        status.textContent = text;
      }
      fetch(window.location.pathname + window.location.search, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-Token': token(),
          Accept: 'application/json'
        },
        body: body.toString(),
        credentials: 'same-origin'
      }).then(function (res) { return res.json(); }).then(function (data) {
        var url = data && data.url ? String(data.url) : '';
        if (!url) {
          show('Kunde inte kopiera');
          return;
        }
        var done = function () {
          show('Länken är kopierad');
          window.setTimeout(function () { btn.textContent = label; }, 1600);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          return navigator.clipboard.writeText(url).then(done).catch(function () {
            show(url);
          });
        }
        show(url);
      }).catch(function () {
        show('Kunde inte kopiera');
      });
    });
  });

  if (firstRun) document.addEventListener('click', function (ev) {
    var more = ev.target.closest && ev.target.closest('[data-esign-more]');
    if (!more) return;
    var url = more.getAttribute('href') || '';
    var part = more.getAttribute('data-esign-more') || '';
    if (!url || !part || more.getAttribute('data-esign-busy') === '1') return;
    ev.preventDefault();
    more.setAttribute('data-esign-busy', '1');
    more.textContent = 'Laddar…';
    var sep = url.indexOf('?') === -1 ? '?' : '&';
    fetch(url + sep + 'esign_part=' + encodeURIComponent(part), {
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json'
      },
      credentials: 'same-origin'
    }).then(function (res) { return res.json(); }).then(function (data) {
      if (!data || !data.ok) throw new Error('saknas');
      if (data.html) more.insertAdjacentHTML('beforebegin', data.html);
      if (data.more && data.next) {
        more.setAttribute('href', data.next);
        more.removeAttribute('data-esign-busy');
        more.textContent = 'Visa fler';
        return;
      }
      more.remove();
    }).catch(function () {
      window.location.href = url;
    });
  });

  // Tavlan scrollar i sidled och klipper allt som sticker ut, så en öppen ⋮-meny läggs
  // fast i fönstret vid sin knapp (uppåt om den inte får plats nedanför). Den stängs
  // vid scroll, ändrad storlek, Escape och klick utanför. Mobilens tavla scrollar inte.
  function boardMenu(el) {
    var menu = el && el.closest ? el.closest('.esign-board details.esign-menu, .esign-tbl-wrap details.esign-menu') : null;
    if (!menu) return null;
    var board = menu.closest('.esign-board, .esign-tbl-wrap');
    return window.getComputedStyle(board).overflowX === 'visible' ? null : menu;
  }

  function placeMenu(menu) {
    var box = menu.querySelector(':scope > div');
    var btn = menu.querySelector(':scope > summary');
    if (!box || !btn) return;
    var r = btn.getBoundingClientRect();
    var room = window.innerHeight - 8;
    box.classList.add('is-fixed');
    box.style.right = Math.max(8, document.documentElement.clientWidth - r.right) + 'px';
    box.style.maxHeight = (room - 8) + 'px';
    box.style.top = r.bottom + 'px';
    var h = box.offsetHeight;
    if (r.bottom + h <= room) return;
    box.style.top = (r.top - h >= 8 ? r.top - h : Math.max(8, room - h)) + 'px';
  }

  function unplaceMenu(menu) {
    var box = menu.querySelector(':scope > div');
    if (!box) return;
    box.classList.remove('is-fixed');
    box.style.right = box.style.top = box.style.maxHeight = '';
  }

  function closeMenus(except) {
    document.querySelectorAll('.esign details.esign-menu[open]').forEach(function (menu) {
      if (menu !== except && menu.querySelector(':scope > div.is-fixed')) menu.removeAttribute('open');
    });
  }

  // toggle bubblar inte; capture fångar både menyn och «Radera»-bekräftelsen i den.
  if (firstRun) document.addEventListener('toggle', function (ev) {
    var menu = boardMenu(ev.target);
    if (!menu) return;
    if (!menu.open) {
      unplaceMenu(menu);
      menu.querySelectorAll('details.esign-confirm[open]').forEach(function (d) { d.removeAttribute('open'); });
      return;
    }
    if (ev.target === menu) closeMenus(menu);
    placeMenu(menu);
  }, true);

  if (firstRun) document.addEventListener('scroll', function (ev) {
    var t = ev.target;
    if (t && t.closest && t.closest('details.esign-menu')) return;
    closeMenus(null);
  }, true);

  if (firstRun) window.addEventListener('resize', function () { closeMenus(null); });

  if (firstRun) document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') return;
    var box = document.querySelector('.esign details.esign-menu[open] > div.is-fixed');
    var open = box ? box.parentNode : null;
    if (!open) return;
    closeMenus(null);
    var btn = open.querySelector(':scope > summary');
    if (btn) btn.focus();
  });

  if (firstRun) document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (t && t.closest && t.closest('.esign details.esign-menu[open]')) return;
    closeMenus(null);
  });

  // Kontaktväljaren: sök i Kontakter och fyll signatärens fält. Söksvaret har bara namn och plats, uppgifterna hämtas för den valda.
  function pickScope(el) { return el && el.closest ? el.closest('[data-esign-pick-scope]') : null; }

  function fillIn(scope, key, value) {
    var field = scope.querySelector('[data-esign-fill="' + key + '"]');
    if (field) field.value = value || '';
  }

  function setLinked(scope, id) {
    fillIn(scope, 'id', id);
    var mark = scope.querySelector('[data-esign-linked]');
    if (mark) mark.hidden = !id;
    // Uppladdningens kontakt gäller även «Starta från mall».
    if (scope.hasAttribute('data-esign-drop')) document.querySelectorAll('.esign-templates input[name="kontakt"]').forEach(function (field) { field.value = id; });
  }

  function askContacts(input, query) {
    return fetch(input.getAttribute('data-url') + query, {
      headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (res) {
      if (!res.ok) throw new Error('svar');
      return res.json();
    });
  }

  function showHits(list, hits, text) {
    list.textContent = '';
    hits.forEach(function (hit) {
      var li = document.createElement('li');
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.setAttribute('data-esign-hit', hit.id);
      btn.textContent = hit.name + (hit.place ? ' · ' + hit.place : '');
      li.appendChild(btn);
      list.appendChild(li);
    });
    if (text) {
      var note = document.createElement('li');
      note.className = 'esign-hits-none';
      note.textContent = text;
      list.appendChild(note);
    }
  }

  if (firstRun) document.addEventListener('input', function (ev) {
    var input = ev.target;
    var scope = pickScope(input);
    if (!scope) return;
    // Ändrad e-post kan vara en annan person: kopplingen till kontakten släpps. Saknade kontakten e-post är det bara en komplettering.
    if (input.getAttribute('data-esign-fill') === 'email' && (input._esignPicked ?? input.defaultValue) !== '') setLinked(scope, '');
    if (!input.hasAttribute('data-esign-contact-q')) return;
    var list = scope.querySelector('[data-esign-hits]');
    var q = input.value.trim();
    window.clearTimeout(input._esignTimer);
    // Gamla träffar bort direkt, annars väljer Enter en person från förra sökningen.
    showHits(list, [], '');
    if (q.length < 2) return;
    input._esignTimer = window.setTimeout(function () {
      askContacts(input, '&q=' + encodeURIComponent(q)).then(function (data) {
        if (input.value.trim() !== q) return;
        var hits = data && data.hits ? data.hits : [];
        showHits(list, hits, hits.length ? '' : 'Ingen träff. Skriv namn och e-post själv.');
      }).catch(function () {
        if (input.value.trim() === q) showHits(list, [], 'Sökningen gick inte. Försök igen.');
      });
    }, 250);
  });

  if (firstRun) document.addEventListener('keydown', function (ev) {
    // Enter i sökfältet väljer första träffen och skickar aldrig formuläret.
    if (ev.key !== 'Enter' || !ev.target.hasAttribute || !ev.target.hasAttribute('data-esign-contact-q')) return;
    ev.preventDefault();
    var hit = pickScope(ev.target).querySelector('[data-esign-hit]');
    if (hit) hit.click();
  });

  if (firstRun) document.addEventListener('click', function (ev) {
    var hit = ev.target.closest && ev.target.closest('[data-esign-hit]');
    var scope = pickScope(hit);
    if (!scope) return;
    var input = scope.querySelector('[data-esign-contact-q]');
    var list = scope.querySelector('[data-esign-hits]');
    askContacts(input, '&cid=' + encodeURIComponent(hit.getAttribute('data-esign-hit'))).then(function (data) {
      if (!data || !data.contact) throw new Error('saknas');
      ['name', 'email', 'phone'].forEach(function (key) { fillIn(scope, key, data.contact[key]); });
      scope.querySelector('[data-esign-fill="email"]')._esignPicked = data.contact.email || '';
      setLinked(scope, data.contact.id);
      input.value = '';
      showHits(list, [], data.contact.email ? '' : 'Kontakten saknar e-post. Skriv in den.');
      if (!data.contact.email) scope.querySelector('[data-esign-fill="email"]').focus();
    }).catch(function () {
      showHits(list, [], 'Kontakten gick inte att hämta. Försök igen.');
    });
  });

  // Bakåt från bfcache: formuläret ska gå att skicka igen.
  if (firstRun) window.addEventListener('pageshow', function (ev) {
    if (!ev.persisted) return;
    document.querySelectorAll('.esign form[data-esign-busy="1"]').forEach(function (form) {
      form.removeAttribute('data-esign-busy');
      form.querySelectorAll('button[type="submit"]').forEach(function (btn) {
        btn.disabled = false;
      });
      form.querySelectorAll('input[data-esign-submitter]').forEach(function (old) {
        old.parentNode.removeChild(old);
      });
    });
  });
})();
