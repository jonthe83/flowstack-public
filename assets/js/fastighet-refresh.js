(function () {
  if (window.__flowFastighetRefresh) {
    return;
  }
  window.__flowFastighetRefresh = true;

  var pending = 0;
  var pendingCompany = '';
  var pickedRaw = '';
  var pickedId = '';
  var pickedPostal = '';
  var pickedTown = '';
  var pickedStreet = '';
  var savedBatch = '';
  var suggestTimer = 0;
  var suggestGen = 0;
  var previewGen = 0;
  var lastQuery = '';
  var queuedThisOpen = false;
  var lastPointerPick = 0;

  function csrf() {
    var el = document.querySelector('input[name="_csrf"]');
    return el ? el.value : '';
  }

  function dialog() {
    return document.querySelector('[data-fastighet-dialog]');
  }

  function q(sel) {
    var root = dialog();
    return root ? root.querySelector(sel) : null;
  }

  function clear(node) {
    while (node && node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  function showErr(message) {
    var err = q('[data-fastighet-err]');
    if (!err) {
      return;
    }
    err.hidden = false;
    err.textContent = message || 'Uppslaget misslyckades.';
  }

  function hideErr() {
    var err = q('[data-fastighet-err]');
    if (!err) {
      return;
    }
    err.hidden = true;
    err.textContent = '';
  }

  function hideList() {
    var list = q('[data-fastighet-list]');
    if (!list) {
      return;
    }
    clear(list);
    list.hidden = true;
  }

  function clearPick() {
    previewGen += 1;
    pickedRaw = '';
    pickedId = '';
    pickedPostal = '';
    pickedTown = '';
    pickedStreet = '';
    var save = q('[data-fastighet-save]');
    if (save) {
      save.hidden = true;
      save.disabled = false;
    }
    clear(q('[data-fastighet-body]'));
  }

  function post(fields) {
    var body = new FormData();
    Object.keys(fields).forEach(function (key) {
      body.set(key, fields[key]);
    });
    body.set('_csrf', csrf());
    return fetch(location.pathname + location.search, {
      method: 'POST',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
        'X-CSRF-Token': csrf()
      },
      body: body
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (!res.ok || !data || data.ok === false) {
          throw new Error((data && data.error) || 'Uppslaget misslyckades.');
        }
        return data;
      });
    });
  }

  function rowText(item) {
    var label = item && item.label ? String(item.label) : (item && item.raw ? String(item.raw) : '');
    var kommun = item && item.kommun ? String(item.kommun) : '';
    if (kommun && label.toLowerCase().indexOf(kommun.toLowerCase()) === -1) {
      label = label ? label + ', ' + kommun : kommun;
    }
    return label;
  }

  function ownerText(list) {
    if (!list || !list.length) {
      return '–';
    }
    return list.map(function (owner) {
      var name = owner && owner.name ? String(owner.name) : '–';
      var extra = [];
      if (owner && owner.andel) {
        extra.push(String(owner.andel));
      }
      if (owner && owner.lagfart) {
        extra.push(String(owner.lagfart));
      }
      return extra.length ? name + ' (' + extra.join(', ') + ')' : name;
    }).join(', ');
  }

  function line(label, text) {
    var p = document.createElement('p');
    p.className = 'fastighet-refresh-line';
    var b = document.createElement('b');
    b.textContent = label;
    p.appendChild(b);
    p.appendChild(document.createTextNode(' ' + (text || '–')));
    return p;
  }

  function setNamedValue(name, value) {
    var text = String(value || '').trim();
    if (!text) {
      return;
    }
    document.querySelectorAll('[name="' + name + '"]').forEach(function (el) {
      el.value = text;
      if ('defaultValue' in el) {
        el.defaultValue = text;
      }
      el.removeAttribute('aria-invalid');
    });
  }

  function applyDesignation(beteckning) {
    var value = String(beteckning || '').trim();
    if (!value) {
      return;
    }
    setNamedValue('objekt_fastighetsbeteckning', value);
    setNamedValue('fastighetsbeteckning', value);
    document.querySelectorAll('[data-v3-missing-fast]').forEach(function (el) {
      el.remove();
    });
    document.querySelectorAll('.v3-fast-val').forEach(function (el) {
      el.textContent = value;
    });
    document.querySelectorAll('details[data-sub="agare"] > summary .v3-s').forEach(function (el) {
      var html = el.innerHTML || '';
      var sep = html.indexOf(' · ');
      if (sep >= 0) {
        el.innerHTML = value.replace(/&/g, '&amp;').replace(/</g, '&lt;') + html.slice(sep);
      }
    });
  }

  function clearLmBanner() {
    document.querySelectorAll('[data-v3-lm]').forEach(function (el) {
      el.remove();
    });
  }

  function applySavedPlace(data) {
    if (!data) {
      return;
    }
    var map = {
      objekt_postnummer: data.postnummer || '',
      objekt_postort: data.ort || '',
      objekt_adress: data.gata || ''
    };
    Object.keys(map).forEach(function (name) {
      setNamedValue(name, map[name]);
    });
    applyDesignation(data.fastighetsbeteckning || '');
  }

  function showSuggestions(items) {
    var list = q('[data-fastighet-list]');
    if (!list) {
      return;
    }
    clear(list);
    if (!items.length) {
      list.hidden = true;
      return;
    }
    items.forEach(function (item) {
      var li = document.createElement('li');
      li.setAttribute('role', 'presentation');
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.setAttribute('role', 'option');
      btn.setAttribute('data-fastighet-pick', '1');
      btn.setAttribute('data-raw', item && item.raw ? String(item.raw) : '');
      btn.setAttribute('data-id', item && item.id ? String(item.id) : '');
      btn.setAttribute('data-postnummer', item && item.postnummer ? String(item.postnummer) : '');
      btn.setAttribute('data-ort', item && (item.postort || item.ort) ? String(item.postort || item.ort) : '');
      btn.setAttribute('data-gata', item && item.gata ? String(item.gata) : '');
      btn.textContent = rowText(item);
      li.appendChild(btn);
      list.appendChild(li);
    });
    list.hidden = false;
  }

  function requestSuggestions(value) {
    var query = String(value || '').replace(/,/g, ' ').replace(/\s+/g, ' ').trim();
    window.clearTimeout(suggestTimer);
    if (query.length < 3) {
      hideList();
      lastQuery = '';
      var waitShort = q('[data-fastighet-wait]');
      if (waitShort) {
        waitShort.hidden = true;
      }
      return;
    }
    suggestTimer = window.setTimeout(function () {
      if (query === lastQuery) {
        return;
      }
      var gen = ++suggestGen;
      lastQuery = query;
      var wait = q('[data-fastighet-wait]');
      if (wait) {
        wait.textContent = 'Söker…';
        wait.hidden = false;
      }
      var fields = {
        action: 'order.fastighet_suggest',
        order_id: String(pending),
        query: query
      };
      if (pendingCompany) {
        fields.co = pendingCompany;
      }
      var office = String(pendingCompany || '').toLowerCase();
      var kommun = '';
      if (office === 'branch') {
        kommun = 'Filial';
      } else if (pendingCompany === 'hq') {
        kommun = 'Huvudkontor';
      }
      if (kommun) {
        fields.kommun = kommun;
      }
      post(fields).then(function (data) {
        if (gen !== suggestGen) {
          return;
        }
        if (wait) {
          wait.hidden = true;
        }
        var items = data && data.suggestions ? data.suggestions : [];
        showSuggestions(items);
        if (!items.length) {
          showErr(data && data.notice ? String(data.notice) : 'Ingen adress hittades.');
        } else if (data && data.notice) {
          showErr(String(data.notice));
        } else {
          hideErr();
        }
      }).catch(function (err) {
        if (gen !== suggestGen) {
          return;
        }
        if (wait) {
          wait.hidden = true;
        }
        hideList();
        showErr(err && err.message ? err.message : '');
      });
    }, 220);
  }

  function rowHasNumber(text) {
    var line = String(text || '').replace(/[,;]/g, ' ').replace(/\s+/g, ' ').trim();
    line = line.replace(/\b\d{3}\s?\d{2}\b/g, ' ').replace(/\s+/g, ' ').trim();
    if (!line) {
      return false;
    }
    var tokens = line.split(' ');
    var numAt = -1;
    for (var i = 0; i < tokens.length; i += 1) {
      if (/\d/.test(tokens[i])) {
        numAt = i;
        break;
      }
    }
    if (numAt < 0) {
      return false;
    }
    var end = numAt;
    var next = tokens[numAt + 1] || '';
    if (/^\p{L}$/u.test(next)) {
      end = numAt + 1;
    }
    var street = tokens.slice(0, end + 1).join(' ');
    return /^(.*?)(\d+)(?:\s*[-–—]\s*\d+)?\s*(\p{L})?$/u.test(street);
  }

  function placePayload() {
    var fields = {};
    if (pickedPostal) {
      fields.postnummer = pickedPostal;
    }
    if (pickedTown) {
      fields.ort = pickedTown;
    }
    if (pickedStreet) {
      fields.gata = pickedStreet;
    }
    return fields;
  }

  // Valt förslag med husnummer och objekt-id: spara direkt (order.fastighet_save, dry=0).
  // Dialogen stannar öppen med väntetext tills beteckningen är skriven, så fälten inte lämnas tomma med «Hämtas…».
  function savePick(raw, id, place) {
    if (queuedThisOpen || !pending) {
      return;
    }
    if (!id) {
      showErr('Förslaget saknar objekt-id. Välj ett annat förslag i listan.');
      return;
    }
    queuedThisOpen = true;
    pickedRaw = raw;
    pickedId = id;
    pickedPostal = place && place.postnummer ? String(place.postnummer) : '';
    pickedTown = place && place.ort ? String(place.ort) : '';
    pickedStreet = place && place.gata ? String(place.gata) : '';
    var wait = q('[data-fastighet-wait]');
    if (wait) {
      wait.hidden = false;
      wait.textContent = 'Hämtar fastighetsinfo…';
    }
    hideErr();
    var fields = {
      action: 'order.fastighet_save',
      order_id: String(pending),
      q_raw: raw,
      q_id: id,
      dry: '0'
    };
    var extra = placePayload();
    Object.keys(extra).forEach(function (key) {
      fields[key] = extra[key];
    });
    post(fields).then(function (data) {
      savedBatch = data && data.batch_id ? String(data.batch_id) : '';
      applySavedPlace(data);
      clearLmBanner();
      if (wait) {
        wait.hidden = true;
      }
      closeDialog(false);
      if (savedBatch) {
        showOutsideUndo(savedBatch);
      }
      orderChanged('fastighet_save', data);
    }).catch(function (err) {
      queuedThisOpen = false;
      if (wait) {
        wait.hidden = true;
      }
      var root = dialog();
      if (root) {
        root.hidden = false;
      }
      showErr(err && err.message ? err.message : '');
    });
  }

  function handlePick(pick) {
    var raw = pick.getAttribute('data-raw') || '';
    var label = pick.textContent || '';
    var id = pick.getAttribute('data-id') || '';
    hideList();
    if (!rowHasNumber(raw) && !rowHasNumber(label)) {
      var typed = q('[data-fastighet-q]');
      var next = String(label || raw).replace(/\s+/g, ' ').trim();
      if (typed) {
        typed.value = next;
        if (typed.focus) {
          typed.focus();
        }
      }
      lastQuery = '';
      var wait = q('[data-fastighet-wait]');
      if (wait) {
        wait.hidden = false;
      }
      requestSuggestions(next);
      return;
    }
    savePick(raw || label, id, {
      postnummer: pick.getAttribute('data-postnummer') || '',
      ort: pick.getAttribute('data-ort') || '',
      gata: pick.getAttribute('data-gata') || ''
    });
  }

  function undoAnchor() {
    var refresh = document.querySelector('[data-fastighet-refresh]');
    var host = refresh ? refresh.parentElement : null;
    if (!refresh || !host) {
      return null;
    }
    if (host.closest && host.closest('.ordrar-objekt-zip, .ordrar-objekt-addr')) {
      return null;
    }
    return { refresh: refresh, host: host };
  }

  function showUndoFail(btn, message) {
    if (!btn) {
      return;
    }
    var note = document.querySelector('[data-fastighet-undo-note]');
    if (!note) {
      note = document.createElement('p');
      note.className = 'fastighet-refresh-err fastighet-undo-note';
      note.setAttribute('data-fastighet-undo-note', '1');
      note.setAttribute('role', 'status');
      btn.insertAdjacentElement('afterend', note);
    }
    note.hidden = false;
    note.textContent = message || 'Kunde inte ångra.';
  }

  function showOutsideUndo(batch) {
    var place = undoAnchor();
    if (!place || !batch) {
      return;
    }
    var btn = document.querySelector('[data-fastighet-undo-outside]');
    if (!btn) {
      btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ordrar-secondary v3-btn is-sec fastighet-undo-outside';
      btn.setAttribute('data-fastighet-undo-outside', '1');
      btn.textContent = 'Ångra';
      place.host.insertBefore(btn, place.refresh.nextSibling);
    } else if (btn.parentElement !== place.host) {
      place.host.insertBefore(btn, place.refresh.nextSibling);
    }
    btn.hidden = false;
    btn.disabled = false;
    btn.textContent = 'Ångra';
    btn.setAttribute('data-batch', batch);
    var old = document.querySelector('[data-fastighet-undo-note]');
    if (old) {
      old.hidden = true;
      old.textContent = '';
    }
  }

  // Ordern har ändrats: sidan byter rutorna som visar orderdata (flowOrderChanged i ordrar-v3.js), utan omladdning.
  function orderChanged(source, data) {
    if (typeof window.flowOrderChanged !== 'function') {
      location.reload();
      return;
    }
    window.flowOrderChanged({ source: source, orderId: pending, panels: data && data.panels });
  }

  // Kortet med uppdateringsknappen byts: lägg tillbaka Ångra intill den.
  document.addEventListener('flow:order-changed', function () {
    if (savedBatch) {
      showOutsideUndo(savedBatch);
    }
  });

  function closeDialog(reload) {
    window.clearTimeout(suggestTimer);
    suggestGen += 1;
    previewGen += 1;
    var open = dialog();
    if (open) {
      open.hidden = true;
    }
    if (reload) {
      location.reload();
    }
  }

  // pointerdown registrerar valet före klicket (listan kan ritas om mellan ner och upp). Klicket efteråt ska inte nå bakgrunden (Avbryt).
  document.addEventListener('pointerdown', function (event) {
    var pick = event.target && event.target.closest ? event.target.closest('[data-fastighet-pick]') : null;
    if (!pick) {
      return;
    }
    event.preventDefault();
    event.stopPropagation();
    lastPointerPick = Date.now();
    handlePick(pick);
  }, true);

  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!target || !target.closest) {
      return;
    }
    // Svälj bara efterskalvet av valet (samma förslag eller klick på bakgrunden när listan/dialogen just stängts).
    // Andra klick (Ångra, en annan knapp) måste gå fram även inom 700 ms.
    if (Date.now() - lastPointerPick < 700) {
      var swallow = target.closest('[data-fastighet-pick]')
        || target.closest('[data-fastighet-cancel]')
        || target.closest('[data-fastighet-dialog]')
        || target === dialog();
      if (swallow) {
        event.preventDefault();
        event.stopPropagation();
        return;
      }
    }
    var openBtn = target.closest('[data-fastighet-refresh]');
    if (openBtn) {
      event.preventDefault();
      event.stopPropagation();
      pending = parseInt(openBtn.getAttribute('data-order-id') || '0', 10) || 0;
      pendingCompany = openBtn.getAttribute('data-company') || '';
      var root = dialog();
      if (!root || !pending) {
        return;
      }
      clearPick();
      hideErr();
      hideList();
      lastQuery = '';
      queuedThisOpen = false;
      var undo = q('[data-fastighet-undo]');
      if (undo) {
        undo.hidden = true;
        undo.disabled = false;
      }
      var input = q('[data-fastighet-q]');
      var prefill = openBtn.getAttribute('data-query') || '';
      if (input) {
        input.value = prefill;
      }
      var waitOpen = q('[data-fastighet-wait]');
      if (waitOpen) {
        waitOpen.textContent = 'Söker…';
        waitOpen.hidden = true;
      }
      root.hidden = false;
      if (input && input.focus) {
        input.focus();
      }
      requestSuggestions(prefill);
      return;
    }
    var pick = target.closest('[data-fastighet-pick]');
    if (pick) {
      event.preventDefault();
      event.stopPropagation();
      handlePick(pick);
      return;
    }
    if (target.closest('[data-fastighet-undo-outside]')) {
      if (!savedBatch) {
        return;
      }
      var out = target.closest('[data-fastighet-undo-outside]');
      if (out) {
        out.disabled = true;
      }
      post({
        action: 'order.fastighet_undo',
        batch_id: savedBatch
      }).then(function (data) {
        savedBatch = '';
        if (out) {
          out.hidden = true;
        }
        orderChanged('fastighet_undo', data);
      }).catch(function (err) {
        if (out) {
          out.disabled = false;
        }
        showUndoFail(out, err && err.message ? err.message : 'Kunde inte ångra.');
      });
      return;
    }
    if (target.closest('[data-fastighet-undo]')) {
      if (!savedBatch) {
        return;
      }
      var undoBtn = q('[data-fastighet-undo]');
      if (undoBtn) {
        undoBtn.disabled = true;
      }
      post({
        action: 'order.fastighet_undo',
        batch_id: savedBatch
      }).then(function (data) {
        savedBatch = '';
        closeDialog(false);
        orderChanged('fastighet_undo', data);
      }).catch(function (err) {
        if (undoBtn) {
          undoBtn.disabled = false;
        }
        showErr(err && err.message ? err.message : '');
      });
      return;
    }
    if (target.closest('[data-fastighet-cancel]') || target === dialog()) {
      closeDialog(false);
      return;
    }
    if (target.closest('[data-fastighet-save]')) {
      if (!pending || !pickedRaw || !pickedId) {
        return;
      }
      var btn = q('[data-fastighet-save]');
      if (btn) {
        btn.disabled = true;
      }
      var saveFields = {
        action: 'order.fastighet_save',
        order_id: String(pending),
        q_raw: pickedRaw,
        q_id: pickedId,
        dry: '0'
      };
      var savePlace = placePayload();
      Object.keys(savePlace).forEach(function (key) {
        saveFields[key] = savePlace[key];
      });
      document.querySelectorAll('[data-fastighet-match]').forEach(function (el) {
        if (el.checked && el.name) {
          saveFields[el.name] = el.value;
        }
      });
      post(saveFields).then(function (data) {
        savedBatch = data && data.batch_id ? String(data.batch_id) : '';
        applySavedPlace(data);
        closeDialog(false);
        showOutsideUndo(savedBatch);
        orderChanged('fastighet_save', data);
      }).catch(function (err) {
        if (btn) {
          btn.disabled = false;
        }
        showErr(err && err.message ? err.message : '');
      });
    }
  });

  document.addEventListener('input', function (event) {
    var input = event.target;
    if (!input || !input.matches || !input.matches('[data-fastighet-q]')) {
      return;
    }
    if (!dialog() || dialog().hidden) {
      return;
    }
    clearPick();
    hideErr();
    requestSuggestions(input.value);
  });

  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') {
      return;
    }
    var root = dialog();
    if (!root || root.hidden) {
      return;
    }
    event.preventDefault();
    closeDialog(false);
  });

  // ---------- Uppslagsrutan under flikraden (KOM-92) ----------
  // «Hämtas…» pollas efter sidladdning (GET via flowOrderChanged, inget nytt LM-anrop) i högst ~28 s. Därefter, eller när
  // servern redan vet att det är flera/inga/fel, öppnas en TVINGANDE modal: välj kandidat eller skriv beteckningen.
  // Modalen stängs bara aktivt (Avbryt/Stäng/Escape); då visas en statusrad med knapp som öppnar den igen.
  var lmPollTimer = 0;
  var lmPollStart = 0;
  var lmDismissed = {};
  var lmTimedOut = {};
  var lmKicked = {};
  var lmModal = null;
  var lmOpener = null;

  function lmNow() {
    return typeof window.__flowLmNow === 'function' ? window.__flowLmNow() : Date.now();
  }

  function lmBanner() {
    return document.querySelector('[data-v3-lm]');
  }

  function lmOrder(banner) {
    return parseInt(banner.getAttribute('data-order-id') || '0', 10) || 0;
  }

  function lmState(banner) {
    var st = banner.getAttribute('data-lm-state');
    if (st) {
      return st;
    }
    return String(banner.textContent || '').trim() === 'Hämtas…' ? 'pending' : 'fail';
  }

  function lmEl(tag, attrs, text) {
    var el = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (key) {
      el.setAttribute(key, attrs[key]);
    });
    if (text) {
      el.textContent = text;
    }
    return el;
  }

  function lmStopPoll() {
    window.clearTimeout(lmPollTimer);
    lmPollTimer = 0;
  }

  function lmSchedulePoll() {
    if (lmPollTimer) {
      return;
    }
    lmPollTimer = window.setTimeout(function () {
      lmPollTimer = 0;
      var banner = lmBanner();
      if (!banner || lmState(banner) !== 'pending') {
        lmSync();
        return;
      }
      var id = lmOrder(banner);
      if (lmNow() - lmPollStart >= (window.__flowLmLimitMs || 28000)) {
        lmTimedOut[id] = true;
        lmSync();
        return;
      }
      if (typeof window.flowOrderChanged !== 'function') {
        lmSchedulePoll();
        return;
      }
      Promise.resolve(window.flowOrderChanged({ source: 'lm_poll', orderId: id })).then(lmSync, lmSync);
    }, window.__flowLmPollMs || 4000);
  }

  // Tidsgränsen är nådd: rutan blir ett tydligt läge med knapp (aldrig kvar som «Hämtas…»).
  function lmMarkTimeout(banner) {
    banner.setAttribute('data-lm-state', 'fail');
    banner.className = 'v3-banner v3-lm is-fail';
    while (banner.firstChild) {
      banner.removeChild(banner.firstChild);
    }
    banner.appendChild(lmEl('span', {}, 'Fastigheten hämtades inte automatiskt. Välj fastighet genom att söka adressen på Lantmäteriet.'));
    banner.appendChild(lmEl('button', { type: 'button', 'class': 'v3-btn is-sec', 'data-lm-open': '1' }, 'Välj fastighet'));
  }

  // Sidan kör den köade raden nu (order.fastighet_kick) i stället för att vänta på cron. Ett försök per sidvisning.
  // Den röda rutan visas inte förrän kicken är klar; därefter pollas som förut.
  function lmKick(id) {
    post({ action: 'order.fastighet_kick', order_id: String(id), dry: '0' })
      .then(function (data) {
        return !!data && data.kicked === 1;
      }, function () {
        return false;
      })
      .then(function (kicked) {
        if (kicked) {
          if (typeof window.flowOrderChanged === 'function') {
            Promise.resolve(window.flowOrderChanged({ source: 'lm_kick', orderId: id })).then(lmSync, lmSync);
          } else {
            location.reload();
          }
          return;
        }
        lmPollStart = lmNow();
        lmSync();
      });
  }

  function lmSync() {
    var banner = lmBanner();
    if (!banner) {
      lmStopPoll();
      lmPollStart = 0;
      closeLmModal();
      return;
    }
    var id = lmOrder(banner);
    if (lmState(banner) === 'pending') {
      if (!lmTimedOut[id]) {
        if (!lmKicked[id]) {
          lmKicked[id] = true;
          lmKick(id);
          return;
        }
        if (!lmPollStart) {
          lmPollStart = lmNow();
        }
        lmSchedulePoll();
        return;
      }
      lmMarkTimeout(banner);
    }
    lmStopPoll();
    lmPollStart = 0;
    if (!lmDismissed[id]) {
      openLmModal(banner);
    }
  }

  function closeLmModal() {
    if (!lmModal) {
      return;
    }
    if (lmModal.parentNode) {
      lmModal.parentNode.removeChild(lmModal);
    }
    lmModal = null;
    if (lmOpener && lmOpener.focus && document.contains(lmOpener)) {
      lmOpener.focus();
    }
    lmOpener = null;
  }

  // Aktivt stängd (Avbryt, Stäng eller Escape): statusraden med knappen står kvar, modalen öppnas av knappen.
  function dismissLmModal() {
    var banner = lmBanner();
    if (banner) {
      lmDismissed[lmOrder(banner)] = true;
    }
    closeLmModal();
  }

  function lmChoices(banner) {
    var list = [];
    try {
      list = JSON.parse(banner.getAttribute('data-lm-choices') || '[]');
    } catch (e) {
      list = [];
    }
    return (Array.isArray(list) ? list : []).filter(function (c) {
      return c && c.id && c.address;
    });
  }

  function lmFail(message) {
    if (!lmModal) {
      return;
    }
    var err = lmModal.querySelector('[data-lm-err]');
    err.hidden = false;
    err.textContent = message || 'Det gick inte att spara.';
    lmModal.querySelectorAll('button, input').forEach(function (el) {
      el.disabled = false;
    });
  }

  // Sparar valet (befintlig väg) och ritar om vyn av sig själv: beteckning, ägare, adress, rutan borta.
  function lmSave(orderId, fields) {
    if (!lmModal || lmModal.getAttribute('data-busy')) {
      return;
    }
    lmModal.setAttribute('data-busy', '1');
    lmModal.querySelector('[data-lm-err]').hidden = true;
    lmModal.querySelectorAll('button[data-lm-pick], button[data-lm-manual-save], button[data-lm-search]').forEach(function (el) {
      el.disabled = true;
    });
    var all = { order_id: String(orderId), dry: '0' };
    Object.keys(fields).forEach(function (key) {
      all[key] = fields[key];
    });
    post(all).then(function (data) {
      applySavedPlace(data);
      clearLmBanner();
      delete lmDismissed[orderId];
      delete lmTimedOut[orderId];
      lmOpener = null;
      closeLmModal();
      if (data && data.batch_id) {
        savedBatch = String(data.batch_id);
        showOutsideUndo(savedBatch);
      }
      if (typeof window.flowOrderChanged !== 'function') {
        location.reload();
        return;
      }
      window.flowOrderChanged({ source: 'fastighet_save', orderId: orderId, panels: data && data.panels });
    }).catch(function (err) {
      if (lmModal) {
        lmModal.removeAttribute('data-busy');
      }
      lmFail(err && err.message ? err.message : '');
    });
  }

  var lmSearchGen = 0;

  // Förifylld adress: bannerns data-lm-query, annars sidans sökfält eller adress + ort.
  function lmPrefill(banner) {
    var query = String(banner.getAttribute('data-lm-query') || '').trim();
    if (!query) {
      var holder = document.querySelector('[data-fastighet-refresh]');
      query = holder ? String(holder.getAttribute('data-query') || '').trim() : '';
    }
    if (!query) {
      var addr = document.querySelector('[name="address"]');
      var town = document.querySelector('[name="ort"]');
      query = [addr ? addr.value : '', town ? town.value : ''].join(' ').replace(/\s+/g, ' ').trim();
    }
    return query;
  }

  function lmKommun(banner) {
    var co = String(banner.getAttribute('data-company') || '').toLowerCase();
    if (co === 'branch') {
      return 'Filial';
    }
    return co === 'hq' ? 'Huvudkontor' : '';
  }

  function lmFillList(items) {
    var ul = lmModal ? lmModal.querySelector('[data-lm-list]') : null;
    if (!ul) {
      return;
    }
    while (ul.firstChild) {
      ul.removeChild(ul.firstChild);
    }
    (items || []).forEach(function (c) {
      var raw = String(c.raw || c.address || c.label || '');
      if (!raw) {
        return;
      }
      var place = [c.postnummer || '', c.postort || c.ort || ''].join(' ').replace(/\s+/g, ' ').trim();
      var shown = String(c.label || raw);
      if (place && shown.indexOf(place) === -1) {
        shown += ', ' + place;
      }
      var attrs = { type: 'button', 'data-lm-pick': '1', 'data-id': String(c.id || ''), 'data-raw': raw };
      attrs['data-postnummer'] = String(c.postnummer || '');
      attrs['data-ort'] = String(c.postort || c.ort || '');
      attrs['data-gata'] = String(c.gata || '');
      var li = lmEl('li');
      li.appendChild(lmEl('button', attrs, shown));
      ul.appendChild(li);
    });
    ul.hidden = !ul.firstChild;
  }

  // Söker adressen på Lantmäteriet via order.fastighet_suggest. En ny sökning ersätter listan.
  function lmSearch() {
    var banner = lmBanner();
    if (!lmModal || !banner) {
      return;
    }
    var input = lmModal.querySelector('[data-lm-address-q]');
    var query = String(input.value || '').replace(/,/g, ' ').replace(/\s+/g, ' ').trim();
    var err = lmModal.querySelector('[data-lm-err]');
    err.hidden = true;
    if (/\d+\s*:\s*\d+/.test(query)) {
      var details = lmModal.querySelector('.fastighet-refresh-manual');
      details.open = true;
      lmModal.querySelector('[data-lm-manual]').value = query;
      lmModal.querySelector('[data-lm-manual]').focus();
      return;
    }
    if (query.length < 3) {
      lmFail('Skriv gatuadress och ort.');
      return;
    }
    var gen = ++lmSearchGen;
    var wait = lmModal.querySelector('[data-lm-wait]');
    wait.textContent = 'Söker…';
    wait.hidden = false;
    var fields = { action: 'order.fastighet_suggest', order_id: String(lmOrder(banner)), query: query };
    var company = String(banner.getAttribute('data-company') || '');
    if (company) {
      fields.co = company;
    }
    var kommun = lmKommun(banner);
    if (kommun) {
      fields.kommun = kommun;
    }
    post(fields).then(function (data) {
      if (gen !== lmSearchGen || !lmModal) {
        return;
      }
      wait.hidden = true;
      var items = data && data.suggestions ? data.suggestions : [];
      lmFillList(items);
      if (!items.length) {
        lmFail(data && data.notice ? String(data.notice) : 'Ingen adress hittades.');
      } else if (data && data.notice) {
        lmFail(String(data.notice));
      }
    }).catch(function (e) {
      if (gen !== lmSearchGen || !lmModal) {
        return;
      }
      wait.hidden = true;
      lmFillList([]);
      lmFail(e && e.message ? e.message : '');
    });
  }

  function openLmModal(banner) {
    if (lmModal || !banner) {
      return;
    }
    var id = lmOrder(banner);
    if (!id) {
      return;
    }
    var choices = lmChoices(banner);
    var bg = lmEl('div', { 'class': 'fastighet-refresh-bg', 'data-lm-modal': '1' });
    var box = lmEl('div', { 'class': 'fastighet-refresh-modal', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'lm-modal-title' });
    box.appendChild(lmEl('h3', { id: 'lm-modal-title' }, 'Välj fastighet'));
    box.appendChild(lmEl('p', { 'class': 'fastighet-refresh-line' }, choices.length
      ? 'Det finns flera fastigheter på adressen. Välj rätt fastighet eller sök adressen på Lantmäteriet igen.'
      : 'Fastigheten gick inte att hämta automatiskt. Sök adressen på Lantmäteriet och välj träffen.'));
    var label = lmEl('label', { 'class': 'fastighet-refresh-search' }, 'Adress');
    var input = lmEl('input', { type: 'search', 'data-lm-address-q': '1', autocomplete: 'off', maxlength: '120', placeholder: 'Gatuadress och ort' });
    input.value = lmPrefill(banner);
    label.appendChild(input);
    box.appendChild(label);
    var searchRow = lmEl('div', { 'class': 'fastighet-refresh-row' });
    searchRow.appendChild(lmEl('button', { type: 'button', 'class': 'ordrar-secondary v3-btn is-sec', 'data-lm-search': '1' }, 'Sök'));
    box.appendChild(searchRow);
    var wait = lmEl('p', { 'class': 'fastighet-refresh-line', 'data-lm-wait': '1', 'aria-live': 'polite' }, 'Söker…');
    wait.hidden = true;
    box.appendChild(wait);
    box.appendChild(lmEl('ul', { 'class': 'fastighet-refresh-list', 'data-lm-list': '1', 'aria-label': 'Fastigheter från Lantmäteriet' }));
    var err = lmEl('p', { 'class': 'fastighet-refresh-err', 'data-lm-err': '1', role: 'alert' });
    err.hidden = true;
    box.appendChild(err);
    var details = lmEl('details', { 'class': 'fastighet-refresh-manual' });
    details.appendChild(lmEl('summary', {}, 'Ange fastighetsbeteckning manuellt'));
    var mlabel = lmEl('label', { 'class': 'fastighet-refresh-search' }, 'Fastighetsbeteckning');
    mlabel.appendChild(lmEl('input', { type: 'text', 'data-lm-manual': '1', autocomplete: 'off', maxlength: '80', placeholder: 'Till exempel Ekby 1:23' }));
    details.appendChild(mlabel);
    details.appendChild(lmEl('button', { type: 'button', 'class': 'ordrar-primary v3-btn is-primary', 'data-lm-manual-save': '1' }, 'Spara'));
    box.appendChild(details);
    var row = lmEl('div', { 'class': 'fastighet-refresh-row' });
    row.appendChild(lmEl('button', { type: 'button', 'class': 'ordrar-secondary v3-btn is-sec', 'data-lm-cancel': '1' }, 'Avbryt'));
    box.appendChild(row);
    bg.appendChild(box);
    document.body.appendChild(bg);
    lmModal = bg;
    lmFillList(choices);
    lmOpener = document.activeElement && document.activeElement !== document.body ? document.activeElement : null;
    input.focus();
  }

  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!target || !target.closest) {
      return;
    }
    var open = target.closest('[data-lm-open]');
    if (open) {
      var banner = lmBanner();
      if (banner) {
        event.preventDefault();
        lmOpener = open;
        delete lmDismissed[lmOrder(banner)];
        openLmModal(banner);
      }
      return;
    }
    if (!lmModal || !lmModal.contains(target)) {
      return;
    }
    var banner2 = lmBanner();
    var id = banner2 ? lmOrder(banner2) : 0;
    var pick = target.closest('[data-lm-pick]');
    if (target.closest('[data-lm-search]')) {
      lmSearch();
    } else if (pick && id) {
      var raw = pick.getAttribute('data-raw') || '';
      var pickId = pick.getAttribute('data-id') || '';
      if (!rowHasNumber(raw) || !pickId) {
        // Träffen saknar husnummer: lägg den i adressfältet och sök vidare efter numret.
        var addrInput = lmModal.querySelector('[data-lm-address-q]');
        addrInput.value = raw + ' ';
        addrInput.focus();
        lmSearch();
        return;
      }
      lmSave(id, {
        action: 'order.fastighet_save',
        q_raw: raw,
        q_id: pickId,
        postnummer: pick.getAttribute('data-postnummer') || '',
        ort: pick.getAttribute('data-ort') || '',
        gata: pick.getAttribute('data-gata') || ''
      });
    } else if (target.closest('[data-lm-manual-save]') && id) {
      var typed = String(lmModal.querySelector('[data-lm-manual]').value || '').replace(/\s+/g, ' ').trim();
      if (!typed) {
        lmFail('Skriv fastighetsbeteckningen, till exempel Ekby 1:23.');
        return;
      }
      lmSave(id, { action: 'order.fastighet_manual', beteckning: typed });
    } else if (target.closest('[data-lm-cancel]')) {
      dismissLmModal();
    }
  });

  document.addEventListener('keydown', function (event) {
    if (!lmModal) {
      return;
    }
    if (event.key === 'Escape') {
      event.preventDefault();
      dismissLmModal();
      return;
    }
    if (event.key === 'Enter' && event.target && event.target.matches && event.target.matches('[data-lm-address-q]')) {
      event.preventDefault();
      lmSearch();
      return;
    }
    if (event.key === 'Enter' && event.target && event.target.matches && event.target.matches('[data-lm-manual]')) {
      event.preventDefault();
      var save = lmModal.querySelector('[data-lm-manual-save]');
      if (save) {
        save.click();
      }
      return;
    }
    if (event.key === 'Tab') {
      var items = Array.prototype.filter.call(lmModal.querySelectorAll('button, input, summary'), function (el) {
        var det = el.closest('details');
        return !el.disabled && !(det && !det.open && el.tagName !== 'SUMMARY');
      });
      if (!items.length) {
        return;
      }
      var at = items.indexOf(document.activeElement);
      var next = event.shiftKey ? (at <= 0 ? items.length - 1 : at - 1) : (at < 0 || at === items.length - 1 ? 0 : at + 1);
      event.preventDefault();
      items[next].focus();
    }
  });

  document.addEventListener('flow:order-changed', lmSync);
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', lmSync);
  } else {
    lmSync();
  }
})();
