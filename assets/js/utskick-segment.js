/* Utskick > Mottagare: antalet uppdateras när villkoren ändras. Utan skript fungerar knappen «Visa mottagare». */
(function () {
  'use strict';
  window.flowUtskickSegment = true; // shell.js laddar inte skriptet igen
  var timer = 0;
  var turn = 0;

  function update(form) {
    var out = form.querySelector('[data-seg-count]');
    var mine = ++turn;
    var q = new URLSearchParams(new FormData(form));
    q.set('intent', 'antal');
    out.setAttribute('aria-busy', 'true');
    fetch(form.action + '?' + q.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { if (!r.ok) { throw new Error('antal'); } return r.json(); })
      .then(function (d) { if (mine === turn) { out.textContent = String(d.count); } })
      .catch(function () { if (mine === turn) { out.textContent = '–'; } })
      .finally(function () { if (mine === turn) { out.removeAttribute('aria-busy'); } });
  }

  function changed(ev) {
    var form = ev.target && ev.target.closest ? ev.target.closest('[data-seg-form]') : null;
    if (!form) { return; }
    // Listan och knapparna under formuläret gäller det förra urvalet: göm dem tills det nya visats.
    var result = form.parentNode.querySelector('[data-seg-result]');
    if (result) { result.hidden = true; }
    clearTimeout(timer);
    timer = setTimeout(function () { update(form); }, 300);
  }
  document.addEventListener('input', changed);
}());
