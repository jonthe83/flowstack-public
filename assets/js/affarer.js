/* Affärer: dialogen och kontaktsök. Ingen affärslogik; servern kontrollerar kontakt, ansvarig och kopplingar. */
(function () {
  var dlg = document.querySelector('[data-deals-dialog]');
  if (!dlg) { return; }
  // Ändra-formuläret renderas av servern (andra=1); JS får aldrig öppna det som «Ny affär». Där navigerar Ändra/Avbryt som vanliga länkar.
  var editing = !!dlg.querySelector('input[name="action"][value="deal.update"]');
  if (!editing) document.querySelectorAll('[data-deals-open="new"]').forEach(function (a) {
    a.addEventListener('click', function (ev) {
      if (typeof dlg.showModal !== 'function') { return; }
      ev.preventDefault();
      if (!dlg.open) { dlg.showModal(); }
    });
  });
  if (!editing) document.querySelectorAll('[data-deals-close]').forEach(function (a) {
    a.addEventListener('click', function (ev) {
      if (typeof dlg.close !== 'function') { return; }
      ev.preventDefault();
      dlg.close();
    });
  });
  var q = dlg.querySelector('[data-deals-contact-q]');
  var hits = dlg.querySelector('[data-deals-hits]');
  var hid = dlg.querySelector('input[name="contact_id"]');
  if (!q || !hits || !hid) { return; }
  var timer = null;
  q.addEventListener('input', function () {
    hid.value = '';
    clearTimeout(timer);
    var term = q.value.trim();
    if (term.length < 2) { hits.textContent = ''; return; }
    timer = setTimeout(function () {
      fetch(q.getAttribute('data-url') + '&q=' + encodeURIComponent(term), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          hits.textContent = '';
          (d.hits || []).forEach(function (h) {
            var li = document.createElement('li');
            var b = document.createElement('button');
            b.type = 'button';
            b.textContent = h.name;
            var s = document.createElement('small');
            s.textContent = h.place;
            b.appendChild(s);
            b.addEventListener('click', function () { hid.value = h.id; q.value = h.name; hits.textContent = ''; });
            li.appendChild(b);
            hits.appendChild(li);
          });
        })
        .catch(function () { hits.textContent = ''; });
    }, 200);
  });
})();
