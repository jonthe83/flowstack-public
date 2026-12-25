// Kalendern: ny bokning med jobbtypen Batteri kan inte läggas före första tillåtna dag (idag + 5).
// Befintliga bokningar (id satt) får behålla sin dag; servern avgör vid flytt. Servern är alltid sista ordet.
(function () {
  'use strict';
  var form = document.getElementById('booking-form');
  var day = document.getElementById('booking-start-day');
  if (!form || !day) { return; }
  var min = form.getAttribute('data-install-lead-min') || '';
  var text = form.getAttribute('data-install-lead-text') || '';
  if (!min) { return; }
  function sync() {
    var id = document.getElementById('booking-id');
    var bat = form.querySelector('input[name="job_types[]"][value="batteri"]');
    var on = !!(bat && bat.checked) && !(id && id.value);
    if (on) { day.setAttribute('min', min); } else { day.removeAttribute('min'); }
    day.setCustomValidity(on && day.value && day.value < min ? text : '');
  }
  ['change', 'input', 'click', 'focusin'].forEach(function (name) { form.addEventListener(name, sync); });
  form.addEventListener('submit', sync, true);
})();
