(function () {
  var dataNode = document.getElementById('esign-place-data');
  var host = document.getElementById('esign-pages');
  var form = document.getElementById('esign-fields-form');
  var hidden = document.getElementById('esign-fields-json');
  if (!dataNode || !host || !form || !hidden) return;
  var data = {};
  try {
    data = JSON.parse(dataNode.textContent || '{}');
  } catch (err) {
    data = {};
  }

  var TYPE_NAMES = { signature: 'Signatur', name: 'Namn', date: 'Datum', text: 'Text', checkbox: 'Kryssruta' };
  var DEFAULT_SIZE = {
    signature: { w: 36, h: 8 },
    name: { w: 28, h: 4 },
    date: { w: 28, h: 4 },
    text: { w: 28, h: 4 },
    checkbox: { w: 6, h: 4 }
  };
  var DRAG_PX = 6;
  var TOUCH_DRAG_PX = 8;

  function num(value, fallback) {
    var n = parseFloat(value);
    return isFinite(n) ? n : fallback;
  }
  function r2(value) {
    return Math.round(value * 100) / 100;
  }
  function minSize(type) {
    return type === 'signature' ? { w: 8, h: 3 } : { w: 3, h: 2 };
  }
  // Håller fältet helt på sidan (0 ≤ x, x+w ≤ 100, 0 ≤ y, y+h ≤ 100) och över minsta storlek.
  function fit(field) {
    var min = minSize(field.type);
    var w = r2(Math.min(100, Math.max(min.w, num(field.w, DEFAULT_SIZE[field.type] ? DEFAULT_SIZE[field.type].w : 20))));
    var h = r2(Math.min(100, Math.max(min.h, num(field.h, DEFAULT_SIZE[field.type] ? DEFAULT_SIZE[field.type].h : 4))));
    var x = r2(Math.min(100 - w, Math.max(0, num(field.x, 0))));
    var y = r2(Math.min(100 - h, Math.max(0, num(field.y, 0))));
    if (x + w > 100) x = Math.max(0, Math.floor((100 - w) * 100) / 100);
    if (y + h > 100) y = Math.max(0, Math.floor((100 - h) * 100) / 100);
    field.x = x;
    field.y = y;
    field.w = w;
    field.h = h;
    return field;
  }

  // Signatur, namn och datum är alltid obligatoriska. Bara text och kryssruta kan vara valfria.
  function canBeOptional(type) {
    return type === 'text' || type === 'checkbox';
  }
  function clean(field) {
    field.label = String(field.label == null ? '' : field.label).replace(/[\r\n\0]+/g, ' ').slice(0, 80);
    if (field.type === 'text') field.value = String(field.value == null ? '' : field.value).slice(0, 500);
    if (!canBeOptional(field.type)) field.required = 1;
    else field.required = field.required === 0 || field.required === false || field.required === '0' ? 0 : 1;
    return field;
  }

  function foreign(f) {
    return !!f && f.unit != null && f.unit !== '' && f.unit !== 'pct';
  }

  // fields är den enda källan till sanning. Fält läses aldrig från DOM:en.
  var fields = (Array.isArray(data.fields) ? data.fields : []).map(function (f) {
    var copy = {};
    Object.keys(f).forEach(function (k) { copy[k] = f[k]; });
    // Fält i annat mått än procent (unit !== 'pct') går orörda tillbaka till servern: de ritas, flyttas
    // och klampas inte här.
    if (foreign(copy)) return copy;
    copy.page = Math.max(1, parseInt(copy.page, 10) || 1);
    if (!TYPE_NAMES[copy.type]) copy.type = 'signature';
    return fit(clean(copy));
  });
  var foreignCount = fields.filter(foreign).length;
  var selected = -1;
  var pageTotal = 0;
  var pageRatio = {};

  // Signatärens färg sätts av servern (data-color på valknappen). JS har inga egna index.
  var signerButtons = Array.prototype.slice.call(document.querySelectorAll('.esign-signer-btn'));
  function colorOf(signerIdValue) {
    for (var i = 0; i < signerButtons.length; i++) {
      if (parseInt(signerButtons[i].getAttribute('data-signer') || '0', 10) === signerIdValue) {
        var c = parseInt(signerButtons[i].getAttribute('data-color') || '-1', 10);
        return c >= 0 ? c : -1;
      }
    }
    return -1;
  }
  // Fält utan en signerande signatär på dokumentet (id 0, läsare, borttagen) är okopplade.
  function unlinked(field) {
    return colorOf(parseInt(field.signer_id, 10) || 0) < 0;
  }
  var activeSigner = signerButtons.length ? parseInt(signerButtons[0].getAttribute('data-signer') || '0', 10) || 0 : 0;
  function signerId() {
    return activeSigner > 0 ? activeSigner : 0;
  }
  function showSigner(id) {
    activeSigner = id;
    signerButtons.forEach(function (btn) {
      var on = parseInt(btn.getAttribute('data-signer') || '0', 10) === id;
      btn.classList.toggle('is-on', on);
      btn.setAttribute('aria-checked', on ? 'true' : 'false');
    });
  }
  var paletteButtons = Array.prototype.slice.call(document.querySelectorAll('.esign-palette button'));
  if (!signerId()) {
    // Utan signatär på dokumentet finns ingen att koppla fältet till: spara signatärer först.
    paletteButtons.forEach(function (btn) { btn.disabled = true; });
  }
  var statusNode = document.getElementById('esign-place-status');
  function say(text) {
    if (statusNode) statusNode.textContent = text || '';
  }
  if (foreignCount) say('Några fält är placerade i ett annat mått och kan inte flyttas här.');

  function write() {
    hidden.value = JSON.stringify(fields);
  }

  function fieldNode(index) {
    return host.querySelector('.esign-field[data-index="' + index + '"]');
  }

  function place(node, field) {
    node.style.left = field.x + '%';
    node.style.top = field.y + '%';
    node.style.width = field.w + '%';
    node.style.height = field.h + '%';
  }

  function refresh(index) {
    var node = fieldNode(index);
    if (node && fields[index]) place(node, fields[index]);
    write();
  }

  function captionOf(field) {
    return field.label ? field.label : (TYPE_NAMES[field.type] || field.type);
  }

  function buildField(field, index) {
    var el = document.createElement('div');
    var color = colorOf(parseInt(field.signer_id, 10) || 0);
    el.className = 'esign-field esign-field-' + field.type + (color >= 0 ? ' esign-sig-c' + color : ' esign-unlinked');
    el.setAttribute('tabindex', '0');
    el.setAttribute('role', 'group');
    el.setAttribute('aria-label', captionOf(field) + ', ' + (TYPE_NAMES[field.type] || field.type).toLowerCase() + 'fält');
    el.setAttribute('data-index', String(index));
    var text = document.createElement('span');
    text.className = 'esign-field-caption';
    text.textContent = captionOf(field);
    el.appendChild(text);
    var del = document.createElement('button');
    del.type = 'button';
    del.className = 'esign-field-del';
    del.setAttribute('aria-label', 'Ta bort fält');
    del.setAttribute('tabindex', '-1');
    del.textContent = '×';
    el.appendChild(del);
    ['nw', 'ne', 'sw', 'se'].forEach(function (corner) {
      var grip = document.createElement('span');
      grip.className = 'esign-grip esign-grip-' + corner;
      grip.setAttribute('data-corner', corner);
      el.appendChild(grip);
    });
    place(el, field);
    if (index === selected) el.classList.add('is-selected');
    return el;
  }

  function paint() {
    host.querySelectorAll('.esign-field').forEach(function (node) { node.remove(); });
    host.querySelectorAll('.esign-page').forEach(function (page) {
      var pageNo = parseInt(page.getAttribute('data-page') || '1', 10);
      fields.forEach(function (field, index) {
        if ((field.page || 1) !== pageNo || foreign(field)) return;
        page.appendChild(buildField(field, index));
      });
    });
    write();
    syncPanel();
  }

  function select(index) {
    selected = fields[index] ? index : -1;
    host.querySelectorAll('.esign-field').forEach(function (node) {
      node.classList.toggle('is-selected', parseInt(node.getAttribute('data-index') || '-1', 10) === selected);
    });
    syncPanel();
  }

  function removeSelected() {
    if (selected < 0 || !fields[selected]) return;
    fields.splice(selected, 1);
    selected = -1;
    paint();
  }

  function addField(type, pageNo, centerX, centerY) {
    if (!signerId()) return null;
    var size = DEFAULT_SIZE[type] || DEFAULT_SIZE.text;
    var field = fit(clean({
      signer_id: signerId(),
      page: pageNo,
      x: centerX - size.w / 2,
      y: centerY - size.h / 2,
      w: size.w,
      h: size.h,
      type: type,
      required: 1,
      label: ''
    }));
    fields.push(field);
    selected = fields.length - 1;
    paint();
    var node = fieldNode(selected);
    if (node) node.focus({ preventScroll: true });
    return field;
  }

  function pageAt(x, y) {
    var el = document.elementFromPoint(x, y);
    var page = el && el.closest ? el.closest('.esign-page') : null;
    return page && host.contains(page) ? page : null;
  }

  // Sidan som syns mest i fönstret, och mitten av den synliga delen.
  function visibleSpot() {
    var best = null;
    var bestSeen = 0;
    host.querySelectorAll('.esign-page').forEach(function (page) {
      var rect = page.getBoundingClientRect();
      var top = Math.max(rect.top, 0);
      var bottom = Math.min(rect.bottom, window.innerHeight);
      var seen = bottom - top;
      if (seen > bestSeen && rect.height > 0) {
        bestSeen = seen;
        best = { page: page, rect: rect, mid: (top + bottom) / 2 };
      }
    });
    if (!best) return null;
    return {
      page: parseInt(best.page.getAttribute('data-page') || '1', 10),
      x: 50,
      y: Math.min(100, Math.max(0, ((best.mid - best.rect.top) / best.rect.height) * 100))
    };
  }

  // Följer en pekare på ett element med pointer capture. Städar vid up, cancel och förlorad capture.
  function track(el, ev, onMove, onEnd) {
    var id = ev.pointerId;
    try { el.setPointerCapture(id); } catch (err) { /* ingen capture, fortsätt ändå */ }
    var done = false;
    function finish(cancelled) {
      if (done) return;
      done = true;
      el.removeEventListener('pointermove', move);
      el.removeEventListener('pointerup', up);
      el.removeEventListener('pointercancel', cancel);
      el.removeEventListener('lostpointercapture', cancel);
      try { el.releasePointerCapture(id); } catch (err) { /* redan släppt */ }
      onEnd(cancelled);
    }
    function move(e) { if (e.pointerId === id) onMove(e); }
    function up(e) { if (e.pointerId === id) finish(false); }
    function cancel(e) { if (e.pointerId === id) finish(true); }
    el.addEventListener('pointermove', move);
    el.addEventListener('pointerup', up);
    el.addEventListener('pointercancel', cancel);
    el.addEventListener('lostpointercapture', cancel);
  }

  // Egenskapspanelen (en enda): etikett, obligatoriskt (bara text och kryssruta), förifyllt värde (bara text).
  var propLabel = document.getElementById('esign-prop-label');
  var propRequired = document.getElementById('esign-prop-required');
  var propValue = document.getElementById('esign-prop-value');
  var propDup = document.getElementById('esign-prop-dup');
  var propAll = document.getElementById('esign-prop-all');
  var propHint = document.getElementById('esign-props-hint');
  var propSigner = document.getElementById('esign-prop-signer');
  function panelRow(input) {
    return input && input.closest ? input.closest('label') : null;
  }
  function syncPanel() {
    var field = fields[selected] || null;
    if (propLabel) {
      propLabel.disabled = !field;
      propLabel.value = field ? field.label : '';
    }
    var reqRow = panelRow(propRequired);
    if (reqRow) reqRow.hidden = !(field && canBeOptional(field.type));
    if (propRequired) propRequired.checked = !!(field && field.required);
    var valRow = panelRow(propValue);
    if (valRow) valRow.hidden = !(field && field.type === 'text');
    if (propValue) propValue.value = field && field.type === 'text' ? field.value : '';
    if (propSigner) {
      propSigner.disabled = !field;
      propSigner.value = field && colorOf(parseInt(field.signer_id, 10) || 0) >= 0 ? String(parseInt(field.signer_id, 10)) : '';
    }
    if (propDup) propDup.disabled = !field;
    if (propAll) propAll.disabled = !field || pageTotal < 2;
    if (propHint) propHint.hidden = !!field;
  }
  function refreshCaption(index) {
    var node = fieldNode(index);
    if (!node || !fields[index]) return;
    var cap = node.querySelector('.esign-field-caption');
    if (cap) cap.textContent = captionOf(fields[index]);
    node.setAttribute('aria-label', captionOf(fields[index]) + ', ' + (TYPE_NAMES[fields[index].type] || '').toLowerCase() + 'fält');
  }
  if (propLabel) {
    propLabel.addEventListener('input', function () {
      var field = fields[selected];
      if (!field) return;
      field.label = propLabel.value.replace(/[\r\n\0]+/g, ' ').slice(0, 80);
      refreshCaption(selected);
      write();
    });
  }
  if (propRequired) {
    propRequired.addEventListener('change', function () {
      var field = fields[selected];
      if (!field || !canBeOptional(field.type)) return;
      field.required = propRequired.checked ? 1 : 0;
      write();
    });
  }
  if (propValue) {
    propValue.addEventListener('input', function () {
      var field = fields[selected];
      if (!field || field.type !== 'text') return;
      field.value = propValue.value.slice(0, 500);
      write();
    });
  }
  // Enter i panelens fält får inte skicka formuläret.
  [propLabel, propValue].forEach(function (input) {
    if (!input) return;
    input.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') ev.preventDefault();
    });
  });

  function copyOf(field) {
    var copy = {};
    Object.keys(field).forEach(function (k) { if (k !== 'id') copy[k] = field[k]; });
    return copy;
  }
  function sameBox(a, b) {
    return a.page === b.page && a.type === b.type && (parseInt(a.signer_id, 10) || 0) === (parseInt(b.signer_id, 10) || 0) &&
      Math.abs(a.x - b.x) < 0.005 && Math.abs(a.y - b.y) < 0.005 && Math.abs(a.w - b.w) < 0.005 && Math.abs(a.h - b.h) < 0.005;
  }
  // Duplicera: förskjuts 2 % och klampas så att kopian ligger helt på sidan.
  function duplicateSelected() {
    var field = fields[selected];
    if (!field) return;
    var copy = copyOf(field);
    copy.x = field.x + 2;
    copy.y = field.y + 2;
    fit(copy);
    fields.push(copy);
    selected = fields.length - 1;
    paint();
    var node = fieldNode(selected);
    if (node) node.focus({ preventScroll: true });
    syncPanel();
  }
  // Kopiera till alla sidor: bara sidor som finns i dokumentet, samma procent, hoppar över sida med identiskt fält.
  function copyToAllPages() {
    var field = fields[selected];
    if (!field || pageTotal < 2) return;
    var added = 0;
    var odd = 0;
    var srcRatio = pageRatio[field.page] || 0;
    for (var p = 1; p <= pageTotal; p++) {
      if (p === field.page) continue;
      var copy = copyOf(field);
      copy.page = p;
      var dup = fields.some(function (other) { return sameBox(other, copy); });
      if (dup) continue;
      fields.push(copy);
      added++;
      if (srcRatio && pageRatio[p] && Math.abs(pageRatio[p] - srcRatio) / srcRatio > 0.02) odd++;
    }
    paint();
    var node = fieldNode(selected);
    if (node) node.focus({ preventScroll: true });
    var text = added === 0 ? 'Fältet finns redan på alla sidor.' : 'Fältet kopierades till ' + added + (added === 1 ? ' sida.' : ' sidor.');
    if (odd > 0) text += ' ' + odd + (odd === 1 ? ' sida har ' : ' sidor har ') + 'annat format (till exempel liggande). Samma procent ger en annan placering där, så kontrollera dem.';
    say(text);
  }
  if (propDup) propDup.addEventListener('click', duplicateSelected);
  if (propAll) propAll.addEventListener('click', copyToAllPages);

  // Valknappen gäller bara NYA fält. Den ändrar aldrig ägare på ett befintligt fält och avmarkerar fältet.
  signerButtons.forEach(function (btn) {
    btn.addEventListener('click', function () {
      showSigner(parseInt(btn.getAttribute('data-signer') || '0', 10) || 0);
      select(-1);
    });
  });
  // Ägarbyte på ett befintligt fält görs bara här, i egenskapspanelen.
  if (propSigner) {
    propSigner.addEventListener('change', function () {
      var field = fields[selected];
      var id = parseInt(propSigner.value, 10) || 0;
      if (!field || id < 1 || colorOf(id) < 0) return;
      field.signer_id = id;
      var keep = selected;
      paint();
      var node = fieldNode(keep);
      if (node) node.focus({ preventScroll: true });
    });
  }

  // Palett: dra till en sida, eller tryck för att lägga mitt på sidan som syns.
  var justDragged = false;
  document.querySelectorAll('.esign-palette button').forEach(function (btn) {
    var type = btn.getAttribute('data-tool') || 'signature';
    btn.addEventListener('pointerdown', function (ev) {
      if (ev.pointerType === 'mouse' && ev.button !== 0) return;
      var startX = ev.clientX;
      var startY = ev.clientY;
      var ghost = null;
      var size = DEFAULT_SIZE[type] || DEFAULT_SIZE.text;
      var hover = null;
      function setHover(page) {
        if (hover === page) return;
        if (hover) hover.classList.remove('is-drop');
        hover = page;
        if (hover) hover.classList.add('is-drop');
      }
      function moveGhost(e) {
        var page = pageAt(e.clientX, e.clientY);
        var rect = (page || host.querySelector('.esign-page') || host).getBoundingClientRect();
        ghost.style.width = (rect.width * size.w / 100) + 'px';
        ghost.style.height = (rect.height * size.h / 100) + 'px';
        ghost.style.left = (e.clientX - parseFloat(ghost.style.width) / 2) + 'px';
        ghost.style.top = (e.clientY - parseFloat(ghost.style.height) / 2) + 'px';
        setHover(page);
      }
      track(btn, ev, function (e) {
        if (!ghost) {
          if (Math.abs(e.clientX - startX) < DRAG_PX && Math.abs(e.clientY - startY) < DRAG_PX) return;
          ghost = document.createElement('div');
          ghost.className = 'esign-field esign-dragghost esign-field-' + type;
          ghost.setAttribute('aria-hidden', 'true');
          ghost.textContent = TYPE_NAMES[type] || type;
          document.body.appendChild(ghost);
        }
        moveGhost(e);
      }, function (cancelled) {
        var dragged = !!ghost;
        var dropX = 0;
        var dropY = 0;
        if (ghost) {
          var r = ghost.getBoundingClientRect();
          dropX = r.left + r.width / 2;
          dropY = r.top + r.height / 2;
          ghost.remove();
          ghost = null;
        }
        setHover(null);
        if (dragged) {
          justDragged = true;
          setTimeout(function () { justDragged = false; }, 60);
          if (cancelled) return;
          var page = pageAt(dropX, dropY);
          if (!page) return;
          var rect = page.getBoundingClientRect();
          if (!rect.width || !rect.height) return;
          addField(type, parseInt(page.getAttribute('data-page') || '1', 10),
            ((dropX - rect.left) / rect.width) * 100, ((dropY - rect.top) / rect.height) * 100);
        }
      });
    });
    // Tryck eller tangentbord (Enter/Mellanslag): lägg mitt på sidan som syns.
    btn.addEventListener('click', function () {
      if (justDragged) return;
      var spot = visibleSpot();
      if (spot) addField(type, spot.page, spot.x, spot.y);
    });
  });

  var add = document.getElementById('esign-add-signer');
  var rows = document.getElementById('esign-signer-rows');
  if (add && rows) {
    add.addEventListener('click', function () {
      var first = rows.querySelector('.esign-signer-row');
      if (!first) return;
      var copy = first.cloneNode(true);
      copy.querySelectorAll('input').forEach(function (input) {
        if (input.type === 'checkbox') {
          input.checked = false;
          return;
        }
        if (input.name === 'signer_contact[]') {
          input.value = '';
          return;
        }
        if (input.type === 'hidden') {
          return;
        }
        if (input.name === 'signer_order[]') input.value = String(rows.querySelectorAll('.esign-signer-row').length + 1);
        else input.value = '';
      });
      copy.querySelectorAll('[data-esign-hits]').forEach(function (hits) { hits.textContent = ''; });
      copy.querySelectorAll('[data-esign-linked]').forEach(function (mark) { mark.hidden = true; });
      rows.appendChild(copy);
      rows.querySelectorAll('.esign-signer-row').forEach(function (row, index) {
        row.querySelectorAll('[data-otp]').forEach(function (input) {
          input.name = 'signer_otp[' + index + ']';
        });
      });
    });
  }

  // Befintliga fält: flytta (kroppen) eller ändra storlek (hörngrepp).
  host.addEventListener('pointerdown', function (ev) {
    var target = ev.target;
    if (!target || !target.closest) return;
    if (target.closest('.esign-field-del')) return;
    var node = target.closest('.esign-field');
    if (!node) {
      // Tryck på tom yta skapar aldrig ett fält. Den avmarkerar bara.
      select(-1);
      return;
    }
    var index = parseInt(node.getAttribute('data-index') || '-1', 10);
    var field = fields[index];
    var pageEl = node.parentNode;
    if (!field || !pageEl) return;
    if (ev.pointerType === 'mouse' && ev.button !== 0) return;
    var corner = target.getAttribute ? target.getAttribute('data-corner') : null;
    var touchLike = !!ev.pointerType && ev.pointerType !== 'mouse';
    var wasSelected = selected === index;
    if (!touchLike) ev.preventDefault();
    // Pekskärm: ett omarkerat fält markeras först när fingret lyfts (pointerup), utan pointercancel och med
    // mindre rörelse än TOUCH_DRAG_PX. En scroll som börjar på fältet markerar eller flyttar alltså inget.
    if (touchLike && !corner && !wasSelected) {
      var tapX = ev.clientX;
      var tapY = ev.clientY;
      var tapMoved = false;
      track(node, ev, function (e) {
        if (Math.abs(e.clientX - tapX) >= TOUCH_DRAG_PX || Math.abs(e.clientY - tapY) >= TOUCH_DRAG_PX) tapMoved = true;
      }, function (cancelled) {
        if (cancelled || tapMoved) return;
        node.focus({ preventScroll: true });
        select(index);
      });
      return;
    }
    node.focus({ preventScroll: true });
    select(index);
    // Ett markerat fält flyttas först efter en dragning, och ingen preventDefault görs innan dragningen börjat.
    var rect = pageEl.getBoundingClientRect();
    if (!rect.width || !rect.height) return;
    var orig = { x: field.x, y: field.y, w: field.w, h: field.h };
    var startX = ev.clientX;
    var startY = ev.clientY;
    var min = minSize(field.type);
    var started = !touchLike || !!corner;
    track(node, ev, function (e) {
      if (!started) {
        if (Math.abs(e.clientX - startX) < TOUCH_DRAG_PX && Math.abs(e.clientY - startY) < TOUCH_DRAG_PX) return;
        started = true;
      }
      var dx = ((e.clientX - startX) / rect.width) * 100;
      var dy = ((e.clientY - startY) / rect.height) * 100;
      if (!corner) {
        field.x = orig.x + dx;
        field.y = orig.y + dy;
        fit(field);
      } else {
        var l = orig.x;
        var t = orig.y;
        var r = orig.x + orig.w;
        var b = orig.y + orig.h;
        if (corner.indexOf('w') >= 0) l = Math.min(r - min.w, Math.max(0, orig.x + dx));
        if (corner.indexOf('e') >= 0) r = Math.max(l + min.w, Math.min(100, orig.x + orig.w + dx));
        if (corner.charAt(0) === 'n') t = Math.min(b - min.h, Math.max(0, orig.y + dy));
        if (corner.charAt(0) === 's') b = Math.max(t + min.h, Math.min(100, orig.y + orig.h + dy));
        field.x = l;
        field.y = t;
        field.w = r - l;
        field.h = b - t;
        fit(field);
      }
      refresh(index);
    }, function (cancelled) {
      if (cancelled) {
        field.x = orig.x;
        field.y = orig.y;
        field.w = orig.w;
        field.h = orig.h;
        refresh(index);
      }
    });
  });

  host.addEventListener('click', function (ev) {
    if (ev.target.closest && ev.target.closest('.esign-field-del')) removeSelected();
  });

  host.addEventListener('focusin', function (ev) {
    var node = ev.target && ev.target.classList && ev.target.classList.contains('esign-field') ? ev.target : null;
    if (node) select(parseInt(node.getAttribute('data-index') || '-1', 10));
  });

  // Pilar flyttar bara när själva fältet har fokus: 0,5 %, med Skift 2 %.
  host.addEventListener('keydown', function (ev) {
    var node = ev.target;
    if (!node || !node.classList || !node.classList.contains('esign-field')) return;
    var dirs = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
    var dir = dirs[ev.key];
    if (!dir || ev.ctrlKey || ev.metaKey || ev.altKey) return;
    var index = parseInt(node.getAttribute('data-index') || '-1', 10);
    var field = fields[index];
    if (!field) return;
    ev.preventDefault();
    var step = ev.shiftKey ? 2 : 0.5;
    field.x += dir[0] * step;
    field.y += dir[1] * step;
    fit(field);
    refresh(index);
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Delete' && ev.key !== 'Backspace') return;
    var t = ev.target;
    // Bara när själva fältet har fokus: aldrig från knappar, zoom, palett eller panelens fält.
    if (!t || !t.classList || !t.classList.contains('esign-field')) return;
    if (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName)) return;
    if (selected < 0) return;
    ev.preventDefault();
    removeSelected();
  });

  form.addEventListener('submit', function (ev) {
    // Fält utan signerande signatär kan inte sparas eller skickas: tilldela dem först.
    var loose = [];
    fields.forEach(function (f, i) { if (unlinked(f)) loose.push(i); });
    if (loose.length) {
      ev.preventDefault();
      say(loose.length + ' fält saknar signatär. Markera fältet (röd streckad ram) och välj «Fältet tillhör» innan du sparar eller skickar.');
      select(loose[0]);
      var looseNode = fieldNode(loose[0]);
      if (looseNode) {
        looseNode.focus({ preventScroll: true });
        looseNode.scrollIntoView({ block: 'center' });
      }
      return;
    }
    write();
  });
  syncPanel();

  var frame = document.querySelector('.esign-pdf-frame');
  function showFrame() {
    if (frame) frame.hidden = false;
  }
  var pagebar = document.getElementById('esign-pagebar');
  var pageList = document.getElementById('esign-pagelist');
  var zoomOut = document.getElementById('esign-zoom-out');
  var zoomIn = document.getElementById('esign-zoom-in');
  var zoomLevel = document.getElementById('esign-zoom-level');
  var ZOOMS = [50, 75, 100, 125, 150, 175, 200];
  var zoom = 100;
  var baseWidth = 0;
  var pdfPages = {};
  var renderTasks = {};
  var visible = {};
  var observer = null;
  var dpr = Math.min(2, window.devicePixelRatio || 1);

  // Sidans visningsbredd i CSS-pixlar. Zoom ändrar bara den, aldrig fältens procentvärden.
  function cssWidth() {
    return Math.round(baseWidth * zoom / 100);
  }
  function fitBase() {
    baseWidth = Math.max(240, Math.min(host.clientWidth || 600, 900));
  }
  function sizePage(el) {
    var n = parseInt(el.getAttribute('data-page') || '1', 10);
    el.style.width = cssWidth() + 'px';
    el.style.aspectRatio = String(pageRatio[n] || (595 / 842));
  }

  function renderPage(el) {
    var n = parseInt(el.getAttribute('data-page') || '1', 10);
    var pg = pdfPages[n];
    var canvas = el.querySelector('canvas');
    var width = el.clientWidth;
    if (!pg || !canvas || !width) return;
    var key = width + '@' + dpr;
    if (el.getAttribute('data-rendered') === key) return;
    if (renderTasks[n]) {
      try { renderTasks[n].cancel(); } catch (err) { /* klar redan */ }
      delete renderTasks[n];
    }
    var base = pg.getViewport({ scale: 1 });
    var viewport = pg.getViewport({ scale: Math.min(width * dpr, 3200) / base.width });
    canvas.width = Math.max(1, Math.floor(viewport.width));
    canvas.height = Math.max(1, Math.floor(viewport.height));
    el.removeAttribute('data-rendered');
    var task = pg.render({ canvasContext: canvas.getContext('2d'), viewport: viewport });
    renderTasks[n] = task;
    task.promise.then(function () {
      if (renderTasks[n] !== task) return;
      delete renderTasks[n];
      el.setAttribute('data-rendered', key);
    }).catch(function () { /* avbruten av ny zoom */ });
  }

  // Sidan som syns mest markeras i sidlistan.
  var currentPage = 1;
  var currentQueued = false;
  function updateCurrent() {
    currentQueued = false;
    var best = 0;
    var bestSeen = 0;
    host.querySelectorAll('.esign-page').forEach(function (page) {
      var rect = page.getBoundingClientRect();
      var seen = Math.min(rect.bottom, window.innerHeight) - Math.max(rect.top, 0);
      if (seen > bestSeen) {
        bestSeen = seen;
        best = parseInt(page.getAttribute('data-page') || '1', 10);
      }
    });
    if (!best) return;
    currentPage = best;
    if (!pageList) return;
    pageList.querySelectorAll('button').forEach(function (btn) {
      var on = parseInt(btn.getAttribute('data-goto') || '0', 10) === best;
      btn.classList.toggle('is-on', on);
      if (on) btn.setAttribute('aria-current', 'page');
      else btn.removeAttribute('aria-current');
    });
  }
  function queueCurrent() {
    if (currentQueued) return;
    currentQueued = true;
    window.requestAnimationFrame(updateCurrent);
  }
  window.addEventListener('scroll', queueCurrent, { passive: true });

  function buildPageList(total) {
    if (!pageList) return;
    pageList.textContent = '';
    for (var n = 1; n <= total; n++) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.setAttribute('data-goto', String(n));
      btn.textContent = 'Sida ' + n;
      pageList.appendChild(btn);
    }
    pageList.addEventListener('click', function (ev) {
      var btn = ev.target && ev.target.closest ? ev.target.closest('button[data-goto]') : null;
      if (!btn) return;
      var target = host.querySelector('.esign-page[data-page="' + btn.getAttribute('data-goto') + '"]');
      if (target) target.scrollIntoView({ block: 'start' });
      queueCurrent();
    });
  }

  function setZoom(next) {
    next = Math.max(ZOOMS[0], Math.min(ZOOMS[ZOOMS.length - 1], next));
    if (next === zoom) return;
    // Behåll läget i dokumentet: samma del av samma sida ligger kvar i bild.
    var anchor = host.querySelector('.esign-page[data-page="' + currentPage + '"]');
    var frac = 0;
    if (anchor) {
      var before = anchor.getBoundingClientRect();
      frac = before.height ? -before.top / before.height : 0;
    }
    zoom = next;
    if (zoomLevel) zoomLevel.textContent = zoom + ' %';
    if (zoomOut) zoomOut.disabled = zoom <= ZOOMS[0];
    if (zoomIn) zoomIn.disabled = zoom >= ZOOMS[ZOOMS.length - 1];
    host.querySelectorAll('.esign-page').forEach(function (el) {
      sizePage(el);
      var n = parseInt(el.getAttribute('data-page') || '1', 10);
      if (observer && !visible[n]) {
        // Sidor långt från vyn släpper sin bild. De ritas om när de närmar sig. Fälten ligger kvar.
        if (renderTasks[n]) {
          try { renderTasks[n].cancel(); } catch (err) { /* klar redan */ }
          delete renderTasks[n];
        }
        el.removeAttribute('data-rendered');
        var canvas = el.querySelector('canvas');
        if (canvas) { canvas.width = 1; canvas.height = 1; }
      }
    });
    if (anchor) {
      var after = anchor.getBoundingClientRect();
      window.scrollBy(0, after.top + frac * after.height);
    }
    if (observer) {
      Object.keys(visible).forEach(function (n) {
        if (visible[n]) renderPage(visible[n]);
      });
    } else {
      // Utan IntersectionObserver finns ingen lazy-rendering: rita varje sida om direkt.
      host.querySelectorAll('.esign-page').forEach(renderPage);
    }
    queueCurrent();
  }
  function stepZoom(dir) {
    var at = ZOOMS.indexOf(zoom);
    setZoom(ZOOMS[Math.max(0, Math.min(ZOOMS.length - 1, at + dir))]);
  }
  if (zoomOut) zoomOut.addEventListener('click', function () { stepZoom(-1); });
  if (zoomIn) zoomIn.addEventListener('click', function () { stepZoom(1); });
  if (zoomOut) zoomOut.disabled = true;
  if (zoomIn) zoomIn.disabled = true;

  var pdfjs = window.pdfjsLib;
  if (!pdfjs || !data.pdf) {
    showFrame();
    write();
    return;
  }
  if (pagebar) pagebar.hidden = false;
  pdfjs.GlobalWorkerOptions.workerSrc = data.worker || '';
  // isEvalSupported:false är säkerhetshärdning: pdf.js får inte köra genererad kod.
  pdfjs.getDocument({ url: data.pdf, withCredentials: true, isEvalSupported: false }).promise.then(function (pdf) {
    pageTotal = pdf.numPages;
    fitBase();
    if ('IntersectionObserver' in window) {
      observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          var n = parseInt(entry.target.getAttribute('data-page') || '0', 10);
          if (entry.isIntersecting) {
            visible[n] = entry.target;
            renderPage(entry.target);
          } else {
            delete visible[n];
          }
        });
        queueCurrent();
      }, { rootMargin: '800px 0px' });
    }
    var chain = Promise.resolve();
    for (var i = 1; i <= pdf.numPages; i++) {
      (function (pageNo) {
        chain = chain.then(function () {
          return pdf.getPage(pageNo).then(function (page) {
            // Platshållaren får sidans egna proportioner (efter rotation) innan något ritas.
            var vp = page.getViewport({ scale: 1 });
            pdfPages[pageNo] = page;
            pageRatio[pageNo] = vp.width / vp.height;
            var wrap = document.createElement('div');
            wrap.className = 'esign-page';
            wrap.setAttribute('data-page', String(pageNo));
            wrap.setAttribute('data-ratio', String(pageRatio[pageNo]));
            var canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            wrap.appendChild(canvas);
            sizePage(wrap);
            host.appendChild(wrap);
            if (observer) observer.observe(wrap);
            else renderPage(wrap);
          });
        });
      })(i);
    }
    return chain.then(function () {
      // Fält på sidor som inte finns (till exempel från en mall med fler sidor) flyttas till sista sidan.
      var moved = 0;
      fields.forEach(function (f) {
        if (!foreign(f) && f.page > pdf.numPages) {
          f.page = pdf.numPages;
          fit(f);
          moved++;
        }
      });
      if (moved) say(moved + ' fält låg på sidor som inte finns i dokumentet och flyttades till sista sidan (sida ' + pdf.numPages + '). Kontrollera placeringen.');
      buildPageList(pdf.numPages);
      if (zoomOut) zoomOut.disabled = false;
      if (zoomIn) zoomIn.disabled = false;
      if (zoomLevel) zoomLevel.textContent = zoom + ' %';
      paint();
      queueCurrent();
    });
  }).catch(function () {
    showFrame();
    write();
  });

  var resizeTimer = 0;
  window.addEventListener('resize', function () {
    window.clearTimeout(resizeTimer);
    resizeTimer = window.setTimeout(function () {
      if (!pageTotal) return;
      fitBase();
      host.querySelectorAll('.esign-page').forEach(sizePage);
      Object.keys(visible).forEach(function (n) { renderPage(visible[n]); });
    }, 150);
  });
})();
