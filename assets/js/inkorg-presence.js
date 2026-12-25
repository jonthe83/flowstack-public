/* Collision warning: polls for other users editing the same thread. */
(function () {
  'use strict';
  var POLL_MS = 15000;
  var timer = null;
  var currentThread = '';
  var activity = 'viewing';
  var openedAt = '';

  function threadId() {
    var ix = document.getElementById('ix');
    return ix ? (ix.getAttribute('data-ix-open') || '') : '';
  }

  function stop() {
    if (timer) { clearInterval(timer); timer = null; }
    if (currentThread) { leave(currentThread); }
    currentThread = '';
  }

  function leave(tid) {
    if (!tid) return;
    var url = location.pathname + '?p=inkorg&ix_part=presence&thread=' + encodeURIComponent(tid) + '&activity=leave';
    // GET som pollningen: sendBeacon blir en POST utan csrf och avvisas. keepalive låter anropet överleva sidbytet.
    fetch(url, { credentials: 'same-origin', keepalive: true }).catch(function () {});
  }

  function ensureBanner() {
    var cm = document.querySelector('.ix-cmain');
    if (!cm) return null;
    var el = cm.querySelector('.ix-presence');
    if (!el) {
      el = document.createElement('div');
      el.className = 'ix-presence';
      el.setAttribute('role', 'status');
      el.hidden = true;
      cm.insertBefore(el, cm.querySelector('.ix-casehead') || cm.firstChild);
    }
    return el;
  }

  function ensureNewMailBanner() {
    var cm = document.querySelector('.ix-cmain');
    if (!cm) return null;
    var el = cm.querySelector('.ix-new-mail-warn');
    if (!el) {
      el = document.createElement('div');
      el.className = 'ix-new-mail-warn';
      el.setAttribute('role', 'alert');
      el.hidden = true;
      cm.insertBefore(el, cm.querySelector('.ix-casehead') || cm.firstChild);
    }
    return el;
  }

  function poll() {
    var tid = threadId();
    if (!tid) { stop(); return; }
    var url = location.pathname + '?p=inkorg&ix_part=presence&thread=' + encodeURIComponent(tid)
      + '&activity=' + encodeURIComponent(activity)
      + (openedAt ? '&since=' + encodeURIComponent(openedAt) : '');
    fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.ok) return;
        var banner = ensureBanner();
        if (banner) {
          var composing = (d.others || []).filter(function (o) { return o.composing; });
          if (composing.length > 0) {
            var names = composing.map(function (o) { return o.name || 'En kollega'; }).join(', ');
            banner.innerHTML = '<span class="ix-presence-dot"></span>' + escHtml(names + ' skriver ett svar');
            banner.hidden = false;
          } else {
            banner.hidden = true;
          }
        }
        var mailBanner = ensureNewMailBanner();
        if (mailBanner) {
          if ((d.new_messages || 0) > 0) {
            mailBanner.textContent = '⚠ Nytt mejl har kommit i tråden';
            mailBanner.hidden = false;
          } else {
            mailBanner.hidden = true;
          }
        }
      })
      .catch(function () {});
  }

  function escHtml(s) {
    var d = document.createElement('span');
    d.textContent = s;
    return d.innerHTML;
  }

  function start() {
    var tid = threadId();
    if (!tid || tid === currentThread) return;
    stop();
    currentThread = tid;
    openedAt = new Date().toISOString().replace('T', ' ').substring(0, 19);
    activity = 'viewing';
    poll();
    timer = setInterval(poll, POLL_MS);
  }

  // Track compose activity
  document.addEventListener('focusin', function (e) {
    if (e.target && (e.target.matches && (e.target.matches('.ix-reply textarea, .ix-reply [contenteditable], [data-ix-compose-area]')))) {
      activity = 'composing';
    }
  });
  document.addEventListener('focusout', function (e) {
    if (e.target && (e.target.matches && (e.target.matches('.ix-reply textarea, .ix-reply [contenteditable], [data-ix-compose-area]')))) {
      activity = 'viewing';
    }
  });

  // Observe thread open/close
  var obs = new MutationObserver(function () {
    var tid = threadId();
    if (tid && tid !== currentThread) { start(); }
    else if (!tid && currentThread) { stop(); }
  });
  var ix = document.getElementById('ix');
  if (ix) { obs.observe(ix, { attributes: true, attributeFilter: ['data-ix-open'] }); }

  // Initial check
  if (threadId()) { start(); }

  window.addEventListener('beforeunload', function () { stop(); });
})();
