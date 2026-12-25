/* Anteckningar med inklistrade bilder på ordersidan (ordrar v3).
   Delegerade händelser på document, så kortet kan ritas om utan att något tappas.
   Bilder skalas på klienten (canvas, längsta sidan högst 1600 px, JPEG 0,82) före uppladdning. */
(function () {
  'use strict';
  if (window.__flowOnote) { return; }
  window.__flowOnote = true;

  var MAX_SIDE = 1600;
  var QUALITY = 0.82;
  var items = []; // { blob, url }
  var busy = false;

  function $(sel, el) { return (el || document).querySelector(sel); }
  function dlg() { return document.getElementById('v3-onote'); }
  function full() { return document.getElementById('v3-onote-full'); }
  function toast(msg) {
    var t = $('[data-v3-toast]');
    if (!t) { return; }
    t.textContent = msg;
    t.classList.add('is-show');
    setTimeout(function () { t.classList.remove('is-show'); }, 2600);
  }

  /* ---------- ruta ---------- */
  function dirty() {
    var d = dlg();
    var ta = d ? $('textarea', d) : null;
    return items.length > 0 || (ta && ta.value.trim() !== '');
  }
  function reset() {
    items.forEach(function (it) { URL.revokeObjectURL(it.url); });
    items = [];
    var d = dlg();
    if (!d) { return; }
    $('textarea', d).value = '';
    var err = $('[data-onote-err]', d);
    err.hidden = true;
    renderThumbs();
  }
  function openDlg() {
    var d = dlg();
    if (!d) { return; }
    d.hidden = false;
    var drop = $('[data-onote-drop]', d);
    if (drop) { drop.focus(); }
  }
  function closeDlg(force) {
    var d = dlg();
    if (!d || d.hidden) { return; }
    if (!force && dirty() && !window.confirm('Kasta anteckningen? Text och bilder sparas inte.')) { return; }
    reset();
    d.hidden = true;
  }
  function showErr(msg) {
    var e = $('[data-onote-err]', dlg());
    e.textContent = msg;
    e.hidden = !msg;
  }
  function renderThumbs() {
    var box = $('[data-onote-thumbs]', dlg());
    if (!box) { return; }
    box.innerHTML = '';
    items.forEach(function (it, i) {
      var w = document.createElement('div');
      w.className = 'v3-onote-th';
      var im = document.createElement('img');
      im.src = it.url;
      im.alt = '';
      var b = document.createElement('button');
      b.type = 'button';
      b.setAttribute('aria-label', 'Ta bort bilden');
      b.textContent = '×';
      b.addEventListener('click', function () {
        URL.revokeObjectURL(it.url);
        items.splice(items.indexOf(it), 1);
        renderThumbs();
      });
      w.appendChild(im);
      w.appendChild(b);
      box.appendChild(w);
    });
  }

  /* ---------- komprimering ---------- */
  function loadBitmap(file) {
    if (window.createImageBitmap) {
      return createImageBitmap(file, { imageOrientation: 'from-image' }).catch(function () { return createImageBitmap(file); });
    }
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file);
      var im = new Image();
      im.onload = function () { URL.revokeObjectURL(url); resolve(im); };
      im.onerror = function () { URL.revokeObjectURL(url); reject(new Error('bild')); };
      im.src = url;
    });
  }
  function compress(file) {
    return loadBitmap(file).then(function (bmp) {
      var w = bmp.width || bmp.naturalWidth;
      var h = bmp.height || bmp.naturalHeight;
      var k = Math.min(1, MAX_SIDE / Math.max(w, h));
      var cw = Math.max(1, Math.round(w * k));
      var ch = Math.max(1, Math.round(h * k));
      var c = document.createElement('canvas');
      c.width = cw;
      c.height = ch;
      var ctx = c.getContext('2d');
      ctx.fillStyle = '#fff';
      ctx.fillRect(0, 0, cw, ch);
      ctx.drawImage(bmp, 0, 0, cw, ch);
      if (bmp.close) { bmp.close(); }
      return new Promise(function (resolve, reject) {
        c.toBlob(function (blob) { return blob ? resolve(blob) : reject(new Error('bild')); }, 'image/jpeg', QUALITY);
      });
    });
  }
  function addFiles(files) {
    var d = dlg();
    var max = parseInt(d.getAttribute('data-max-images') || '10', 10);
    var list = Array.prototype.slice.call(files).filter(function (f) { return f && /^image\//.test(f.type); });
    if (!list.length) { return; }
    showErr('');
    list.reduce(function (p, f) {
      return p.then(function () {
        if (items.length >= max) { showErr('Högst ' + max + ' bilder per anteckning.'); return; }
        return compress(f).then(function (blob) {
          items.push({ blob: blob, url: URL.createObjectURL(blob) });
          renderThumbs();
        }).catch(function () { showErr('Bilden gick inte att läsa.'); });
      });
    }, Promise.resolve());
  }

  /* ---------- skicka ---------- */
  function send(fd, url) {
    return fetch(url, {
      method: 'POST', body: fd, credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
    }).then(function (res) {
      return res.json().catch(function () { return { ok: false, error: 'Något gick fel.' }; });
    });
  }
  function swapCard(html) {
    var wrap = $('[data-v3-notes-wrap]');
    if (wrap && html) { wrap.innerHTML = html; }
  }
  function submit(form) {
    if (busy) { return; }
    var ta = $('textarea', form);
    if (!items.length && ta.value.trim() === '') { showErr('Skriv en text eller lägg till en bild.'); return; }
    busy = true;
    var btn = $('[data-onote-save]', form);
    btn.disabled = true;
    var fd = new FormData(form);
    items.forEach(function (it, i) { fd.append('images[]', it.blob, 'bild-' + (i + 1) + '.jpg'); });
    send(fd, form.getAttribute('action') || window.location.href).then(function (r) {
      if (r && r.ok) {
        swapCard(r.card);
        closeDlg(true);
        toast(r.flash || 'Anteckningen är sparad.');
      } else {
        showErr((r && r.error) || 'Kunde inte spara.');
      }
    }).catch(function () { showErr('Ingen kontakt med servern.'); }).then(function () {
      busy = false;
      btn.disabled = false;
    });
  }
  function removeNote(id) {
    if (!window.confirm('Ta bort anteckningen?')) { return; }
    var d = dlg();
    var form = $('form', d);
    var fd = new FormData();
    fd.append('_csrf', $('input[name="_csrf"]', form).value);
    fd.append('action', 'ordrar.anteckning_radera');
    fd.append('id', d.getAttribute('data-order'));
    fd.append('note_id', id);
    fd.append('v3', '1');
    send(fd, form.getAttribute('action') || window.location.href).then(function (r) {
      if (r && r.ok) { swapCard(r.card); toast(r.flash || 'Anteckningen är borttagen.'); } else { toast((r && r.error) || 'Kunde inte ta bort.'); }
    });
  }

  /* ---------- helskärm ---------- */
  var z = { s: 1, x: 0, y: 0 };
  function applyZ() {
    var im = $('[data-onote-fullimg]');
    if (z.s <= 1) { z.x = 0; z.y = 0; z.s = 1; }
    im.style.transform = 'translate(' + z.x + 'px,' + z.y + 'px) scale(' + z.s + ')';
  }
  function openFull(btn) {
    var f = full();
    var note = btn.closest('.v3-onote-item');
    $('[data-onote-fullimg]', f).src = btn.getAttribute('data-src');
    var cap = $('[data-onote-cap]', f);
    cap.innerHTML = '';
    if (note) {
      var t = $('.v3-note-text', note);
      var m = $('.v3-note-meta', note);
      if (t) { var p = document.createElement('div'); p.textContent = t.textContent; cap.appendChild(p); }
      if (m) {
        var s = document.createElement('small');
        s.textContent = m.firstChild ? m.firstChild.textContent.trim() : '';
        cap.appendChild(s);
      }
    }
    z = { s: 1, x: 0, y: 0 };
    applyZ();
    f.hidden = false;
  }
  function closeFull() { var f = full(); if (f) { f.hidden = true; $('[data-onote-fullimg]', f).removeAttribute('src'); } }

  var lastTap = 0;
  var pts = {};
  var startDist = 0;
  var startScale = 1;
  document.addEventListener('pointerdown', function (e) {
    var stage = e.target.closest ? e.target.closest('[data-onote-stage]') : null;
    if (!stage) { return; }
    pts[e.pointerId] = { x: e.clientX, y: e.clientY };
    var ids = Object.keys(pts);
    if (ids.length === 2) {
      startDist = Math.hypot(pts[ids[0]].x - pts[ids[1]].x, pts[ids[0]].y - pts[ids[1]].y);
      startScale = z.s;
    } else {
      var now = Date.now();
      if (now - lastTap < 300) { z.s = z.s > 1 ? 1 : 2.5; applyZ(); }
      lastTap = now;
    }
  });
  document.addEventListener('pointermove', function (e) {
    var p = pts[e.pointerId];
    if (!p) { return; }
    var ids = Object.keys(pts);
    if (ids.length === 2) {
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      var d = Math.hypot(pts[ids[0]].x - pts[ids[1]].x, pts[ids[0]].y - pts[ids[1]].y);
      if (startDist > 0) { z.s = Math.min(6, Math.max(1, startScale * d / startDist)); applyZ(); }
    } else if (z.s > 1) {
      z.x += e.clientX - p.x;
      z.y += e.clientY - p.y;
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      applyZ();
    }
  });
  function endPtr(e) { delete pts[e.pointerId]; }
  document.addEventListener('pointerup', endPtr);
  document.addEventListener('pointercancel', endPtr);
  document.addEventListener('wheel', function (e) {
    if (!e.target.closest || !e.target.closest('[data-onote-stage]')) { return; }
    e.preventDefault();
    z.s = Math.min(6, Math.max(1, z.s * (e.deltaY < 0 ? 1.15 : 1 / 1.15)));
    applyZ();
  }, { passive: false });

  /* ---------- händelser ---------- */
  document.addEventListener('click', function (e) {
    var el = e.target.closest ? e.target.closest('[data-onote]') : null;
    var d = dlg();
    if (d && e.target === d) { closeDlg(false); return; }
    if (!el) { return; }
    var act = el.getAttribute('data-onote');
    if (act === 'open') { openDlg(); }
    else if (act === 'close') { closeDlg(false); }
    else if (act === 'pick') { $('[data-onote-file]', d).click(); }
    else if (act === 'zoom') { openFull(el); }
    else if (act === 'zoomclose') { closeFull(); }
    else if (act === 'delete') { removeNote(el.getAttribute('data-note-id')); }
    else if (act === 'toggle') {
      var card = el.closest('[data-v3-notes]');
      var open = !card.classList.contains('is-open');
      card.classList.toggle('is-open', open);
      $('.v3-notes-all', card).hidden = !open;
      el.setAttribute('aria-expanded', open ? 'true' : 'false');
      el.textContent = el.getAttribute(open ? 'data-less' : 'data-all');
    }
  });
  document.addEventListener('change', function (e) {
    if (e.target.matches && e.target.matches('[data-onote-file]')) {
      addFiles(e.target.files);
      e.target.value = '';
    }
  });
  document.addEventListener('submit', function (e) {
    if (e.target.closest && e.target.closest('#v3-onote')) { e.preventDefault(); submit(e.target); }
  });
  document.addEventListener('paste', function (e) {
    var d = dlg();
    if (!d || d.hidden || !e.clipboardData) { return; }
    var files = [];
    var its = e.clipboardData.items || [];
    for (var i = 0; i < its.length; i++) {
      if (its[i].kind === 'file' && /^image\//.test(its[i].type)) {
        var f = its[i].getAsFile();
        if (f) { files.push(f); }
      }
    }
    if (!files.length && e.clipboardData.files) {
      files = Array.prototype.filter.call(e.clipboardData.files, function (f) { return /^image\//.test(f.type); });
    }
    if (files.length) { e.preventDefault(); addFiles(files); }
  });
  document.addEventListener('dragover', function (e) {
    var z0 = e.target.closest ? e.target.closest('[data-onote-drop]') : null;
    if (z0) { e.preventDefault(); z0.classList.add('is-over'); }
  });
  document.addEventListener('dragleave', function (e) {
    var z0 = e.target.closest ? e.target.closest('[data-onote-drop]') : null;
    if (z0) { z0.classList.remove('is-over'); }
  });
  document.addEventListener('drop', function (e) {
    var z0 = e.target.closest ? e.target.closest('[data-onote-drop]') : null;
    if (!z0) { return; }
    e.preventDefault();
    z0.classList.remove('is-over');
    if (e.dataTransfer) { addFiles(e.dataTransfer.files); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') { return; }
    var f = full();
    if (f && !f.hidden) { closeFull(); return; }
    var d = dlg();
    if (d && !d.hidden) { closeDlg(false); }
  });
  window.addEventListener('beforeunload', function (e) {
    var d = dlg();
    if (d && !d.hidden && dirty()) { e.preventDefault(); e.returnValue = ''; }
  });
})();
