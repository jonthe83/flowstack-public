(function () {
  function fullmaktToken() {
    var path = String(window.location.pathname || '');
    var fromPath = path.match(/\/fullmakt\/s\/([A-Za-z0-9_-]+)/);
    if (fromPath) return fromPath[1];
    var fromQuery = new URLSearchParams(window.location.search).get('token') || '';
    return /^[A-Za-z0-9_-]+$/.test(fromQuery) ? fromQuery : '';
  }

  function watchFullmaktView() {
    var token = fullmaktToken();
    if (!token) return;
    var left = 5000;
    var started = 0;
    var timer = 0;
    var sent = false;
    function send() {
      if (sent) return;
      sent = true;
      timer = 0;
      var body = new URLSearchParams();
      body.set('token', token);
      var base = document.body && document.body.dataset.fullmaktBase !== undefined ? document.body.dataset.fullmaktBase : '/fullmakt';
      fetch(base + '/viewed.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
        credentials: 'same-origin',
        keepalive: true
      }).catch(function () {});
    }
    function tick() {
      if (sent || document.visibilityState === 'hidden') return;
      if (left <= 0) {
        send();
        return;
      }
      started = Date.now();
      timer = window.setTimeout(send, left);
    }
    function pause() {
      if (!timer) return;
      window.clearTimeout(timer);
      timer = 0;
      left -= Date.now() - started;
    }
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') pause();
      else tick();
    });
    tick();
  }

  watchFullmaktView();

  var form = document.getElementById('sign-form');
  if (!form) return;

  // Signeringsbeviset: enhetens tidszon, språk och skärmstorlek. Servern validerar och kapar värdena.
  (function fillDevice() {
    function put(id, value) {
      var el = document.getElementById(id);
      if (el) el.value = String(value || '').slice(0, 64);
    }
    var tz = '';
    try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
    put('dev-tz', tz);
    put('dev-lang', navigator.language || '');
    put('dev-scr', window.screen && screen.width && screen.height ? screen.width + 'x' + screen.height : '');
  })();

  var canvas = document.getElementById('pad');
  var typed = document.getElementById('skriv-namn');
  var preview = document.getElementById('sign-preview');
  var hidden = document.getElementById('underskrift');
  var modeInput = document.getElementById('sign-mode');
  var clearBtn = document.getElementById('rensa');
  var submitBtn = document.getElementById('skicka');
  var ritaBtn = document.getElementById('mode-rita');
  var skrivBtn = document.getElementById('mode-skriv');
  var ritaYta = document.getElementById('yta-rita');
  var skrivYta = document.getElementById('yta-skriv');
  if (!canvas || !typed || !hidden || !clearBtn || !submitBtn || !ritaBtn || !skrivBtn) return;

  var aid = document.getElementById('anlaggnings_id');
  var boxes = document.getElementById('aid-boxes');

  function onlyDigits(value) {
    return String(value || '').replace(/\s+/g, '').replace(/\D+/g, '').slice(0, 18);
  }

  if (aid && boxes) {
    var cells = [];
    for (var g = 0; g < 6; g++) {
      var group = document.createElement('div');
      group.className = 'aid-group';
      for (var i = 0; i < 3; i++) {
        var cell = document.createElement('div');
        cell.className = 'aid-box';
        group.appendChild(cell);
        cells.push(cell);
      }
      boxes.appendChild(group);
    }
    function renderAid() {
      var v = onlyDigits(aid.value);
      if (aid.value !== v) aid.value = v;
      for (var n = 0; n < 18; n++) {
        cells[n].textContent = v[n] || '';
        cells[n].classList.toggle('is-focus', document.activeElement === aid && n === v.length);
      }
    }
    aid.addEventListener('input', renderAid);
    aid.addEventListener('focus', renderAid);
    aid.addEventListener('blur', function () {
      cells.forEach(function (c) { c.classList.remove('is-focus'); });
    });
    renderAid();
  }

  var ctx;
  var drawing = false;
  var dirtyDraw = false;
  var cssW = 0;
  var cssH = 0;
  var last = null;
  var mode = 'rita';
  var SIGN_FONT = 'Great Vibes';
  var SIGN_SIZE = 64;

  function signFontUrl() {
    var nodes = document.getElementsByTagName('script');
    for (var i = 0; i < nodes.length; i++) {
      var src = nodes[i].src || '';
      if (/\/assets\/app\.js(?:\?|$)/.test(src)) {
        return src.replace(/app\.js(\?.*)?$/, 'fonts/GreatVibes-Regular.woff2');
      }
    }
    return 'assets/fonts/GreatVibes-Regular.woff2';
  }

  function signFontSpec() {
    return SIGN_SIZE + 'px "' + SIGN_FONT + '", cursive';
  }

  var signFontReady = (function () {
    if (!window.FontFace || !document.fonts) return Promise.resolve();
    try {
      var face = new FontFace(SIGN_FONT, 'url(' + signFontUrl() + ')');
      return face.load().then(function (loaded) {
        document.fonts.add(loaded);
      }).catch(function () {
        return document.fonts.load(signFontSpec());
      });
    } catch (err) {
      return document.fonts.load ? document.fonts.load(signFontSpec()) : Promise.resolve();
    }
  })();

  function setupCanvas() {
    var dpr = window.devicePixelRatio || 1;
    var rect = canvas.getBoundingClientRect();
    cssW = rect.width || canvas.clientWidth || 640;
    cssH = rect.height || canvas.clientHeight || 180;
    if (cssW < 2) cssW = 640;
    if (cssH < 2) cssH = 180;
    canvas.width = Math.round(cssW * dpr);
    canvas.height = Math.round(cssH * dpr);
    ctx = canvas.getContext('2d');
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, cssW, cssH);
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#111111';
    ctx.lineWidth = 2.4;
  }

  function pos(ev) {
    var rect = canvas.getBoundingClientRect();
    var t = ev.touches ? ev.touches[0] : ev;
    return { x: t.clientX - rect.left, y: t.clientY - rect.top };
  }

  function start(ev) {
    if (mode !== 'rita') return;
    ev.preventDefault();
    drawing = true;
    last = pos(ev);
  }

  function move(ev) {
    if (!drawing || mode !== 'rita') return;
    ev.preventDefault();
    var p = pos(ev);
    ctx.beginPath();
    ctx.moveTo(last.x, last.y);
    ctx.lineTo(p.x, p.y);
    ctx.stroke();
    last = p;
    dirtyDraw = true;
    syncSubmit();
  }

  function end(ev) {
    if (!drawing) return;
    ev.preventDefault();
    drawing = false;
    last = null;
  }

  canvas.addEventListener('mousedown', start);
  canvas.addEventListener('mousemove', move);
  window.addEventListener('mouseup', end);
  canvas.addEventListener('touchstart', start, { passive: false });
  canvas.addEventListener('touchmove', move, { passive: false });
  canvas.addEventListener('touchend', end, { passive: false });

  function syncSubmit() {
    var ok = mode === 'skriv' ? typed.value.trim() !== '' : dirtyDraw;
    if (ok && typeof window.fullmaktExtraReady === 'function') ok = !!window.fullmaktExtraReady();
    if (form.hasAttribute('data-alp-form')) {
      // ALP: knappen är spärrad men inte disabled, så ett klick kan visa vad som saknas.
      submitBtn.disabled = false;
      submitBtn.setAttribute('aria-disabled', ok ? 'false' : 'true');
      submitBtn.classList.toggle('is-blocked', !ok);
    } else {
      submitBtn.disabled = !ok;
    }
  }
  window.fullmaktSyncSubmit = syncSubmit;
  window.fullmaktSignatureReady = function () { return mode === 'skriv' ? typed.value.trim() !== '' : dirtyDraw; };

  function showMode(next) {
    var leaving = mode;
    mode = next === 'skriv' ? 'skriv' : 'rita';
    if (modeInput) modeInput.value = mode;
    if (leaving !== mode && mode === 'rita') {
      typed.value = '';
      if (preview) preview.textContent = '';
    }
    if (leaving !== mode && mode === 'skriv') {
      dirtyDraw = false;
      drawing = false;
      setupCanvas();
    }
    ritaBtn.classList.toggle('is-on', mode === 'rita');
    skrivBtn.classList.toggle('is-on', mode === 'skriv');
    ritaBtn.setAttribute('aria-pressed', mode === 'rita' ? 'true' : 'false');
    skrivBtn.setAttribute('aria-pressed', mode === 'skriv' ? 'true' : 'false');
    if (ritaYta) ritaYta.hidden = mode !== 'rita';
    if (skrivYta) skrivYta.hidden = mode !== 'skriv';
    syncSubmit();
  }

  ritaBtn.addEventListener('click', function () { showMode('rita'); });
  skrivBtn.addEventListener('click', function () { showMode('skriv'); });

  typed.addEventListener('input', function () {
    if (preview) preview.textContent = typed.value.trim();
    syncSubmit();
  });

  clearBtn.addEventListener('click', function () {
    dirtyDraw = false;
    drawing = false;
    setupCanvas();
    syncSubmit();
  });

  function renderTypedPng(name) {
    return signFontReady.then(function () {
      var off = document.createElement('canvas');
      var dpr = 2;
      var w = 640;
      var h = 220;
      off.width = w * dpr;
      off.height = h * dpr;
      var c = off.getContext('2d');
      c.setTransform(dpr, 0, 0, dpr, 0, 0);
      c.clearRect(0, 0, w, h);
      c.fillStyle = '#111111';
      c.textAlign = 'center';
      c.textBaseline = 'middle';
      var size = 72;
      c.font = size + 'px "' + SIGN_FONT + '", cursive';
      var width = c.measureText(name).width;
      if (width > w - 32) {
        size = Math.max(28, Math.floor(size * (w - 32) / Math.max(width, 1)));
        c.font = size + 'px "' + SIGN_FONT + '", cursive';
      }
      c.fillText(name, w / 2, h / 2 + 8);
      return off.toDataURL('image/png');
    });
  }

  var aidError = document.getElementById('aid-error');
  var aidWrap = aid ? aid.closest('.aid-wrap') : null;

  function showAidError(message) {
    if (aidError) {
      aidError.hidden = false;
      aidError.textContent = message;
    }
    if (aid) aid.setAttribute('aria-invalid', 'true');
    if (aidWrap) aidWrap.classList.add('is-invalid');
  }

  function clearAidError() {
    if (aidError) {
      aidError.hidden = true;
      aidError.textContent = '';
    }
    if (aid) aid.setAttribute('aria-invalid', 'false');
    if (aidWrap) aidWrap.classList.remove('is-invalid');
  }

  if (aid) {
    aid.addEventListener('input', function () {
      if (onlyDigits(aid.value).length === 18) clearAidError();
    });
  }

  form.addEventListener('submit', function (ev) {
    if (form.getAttribute('data-ready') === '1') return;
    ev.preventDefault();
    if (aid) {
      var id = onlyDigits(aid.value);
      aid.value = id;
      if (id.length !== 18) {
        showAidError(id.length === 0
          ? 'Fyll i anläggnings-id innan du signerar. 18 siffror, står vid elmätaren och på elfakturan.'
          : 'Ange anläggnings-id med exakt 18 siffror. Inga bokstäver.');
        if (aidError && aidError.scrollIntoView) aidError.scrollIntoView({ block: 'nearest' });
        aid.focus();
        return;
      }
      clearAidError();
    }
    function commit(png) {
      hidden.value = png;
      form.setAttribute('data-ready', '1');
      submitBtn.disabled = true;
      form.submit();
    }
    if (mode === 'skriv') {
      var name = typed.value.trim();
      if (!name) {
        syncSubmit();
        typed.focus();
        return;
      }
      renderTypedPng(name).then(commit);
      return;
    }
    if (!dirtyDraw) {
      syncSubmit();
      return;
    }
    commit(canvas.toDataURL('image/png'));
  });

  showMode('rita');
  setupCanvas();
  window.addEventListener('resize', function () {
    if (mode !== 'rita') return;
    var prev = dirtyDraw ? canvas.toDataURL('image/png') : '';
    setupCanvas();
    if (prev) {
      var img = new Image();
      img.onload = function () {
        ctx.drawImage(img, 0, 0, cssW, cssH);
      };
      img.src = prev;
    }
  });
})();
