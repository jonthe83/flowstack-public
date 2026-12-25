/*
 * Svenska datumuttryck i webbläsaren. Fyller i ett vanligt <input type="date"> med ISO (YYYY-MM-DD).
 * Servern tar bara emot ISO (src/datum_iso.php); utan JS används date-fältet ensamt.
 * Användning: <input type="text" data-datum-sv="fältnamn"> bredvid <input type="date" name="fältnamn">.
 * chrono.en (assets/vendor/chrono) är fallback för engelska uttryck som «in 3 days».
 */
(function (root) {
  'use strict';

  var DAG = 86400000;
  var VECKODAG = { söndag: 0, måndag: 1, tisdag: 2, onsdag: 3, torsdag: 4, fredag: 5, lördag: 6 };
  var VECKODAG_NAMN = ['söndag', 'måndag', 'tisdag', 'onsdag', 'torsdag', 'fredag', 'lördag'];
  var MANADER = ['januari', 'februari', 'mars', 'april', 'maj', 'juni', 'juli', 'augusti', 'september', 'oktober', 'november', 'december'];
  var MANAD_NR = { sept: 9 };
  MANADER.forEach(function (namn, i) {
    MANAD_NR[namn] = i + 1;
    MANAD_NR[namn.slice(0, 3)] = i + 1;
  });

  // Alla datum räknas som UTC-midnatt (ms), så att tidszon och sommartid inte påverkar dagen.
  function dagMs(y, m, d) {
    var t = Date.UTC(y, m - 1, d);
    var dt = new Date(t);
    return dt.getUTCFullYear() === y && dt.getUTCMonth() === m - 1 && dt.getUTCDate() === d ? t : null;
  }

  // Utan år: nästa förekomst på eller efter idag.
  function utanAr(idag, d, m) {
    var y = new Date(idag).getUTCFullYear();
    var ms = dagMs(y, m, d);
    if (ms !== null && ms < idag) {
      ms = dagMs(y + 1, m, d);
    }
    return ms;
  }

  function chronoFallback(s, idag) {
    var c = root.chrono;
    if (!c || !c.en) {
      return null;
    }
    var d = new Date(idag);
    var ref = new Date(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate(), 12);
    var res;
    try {
      res = c.en.parse(s, ref, { forwardDate: true });
    } catch (e) {
      return null;
    }
    // Bara när hela texten är ett datum; «pizza på torsdag» ska inte gissas.
    if (res.length !== 1 || res[0].index !== 0 || res[0].text !== s) {
      return null;
    }
    var dt = res[0].start.date();
    return dagMs(dt.getFullYear(), dt.getMonth() + 1, dt.getDate());
  }

  function ms(idag, text) {
    var m;
    if ((m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text))) {
      return dagMs(+m[1], +m[2], +m[3]);
    }
    if (text === 'idag') {
      return idag;
    }
    if (/^i ?morgon$/.test(text)) {
      return idag + DAG;
    }
    if (/^i ?övermorgon$/.test(text)) {
      return idag + 2 * DAG;
    }
    if ((m = /^om (\d{1,3}) dagar?$/.exec(text))) {
      return idag + (+m[1]) * DAG;
    }
    if ((m = /^(nästa )?(måndag|tisdag|onsdag|torsdag|fredag|lördag|söndag)$/.exec(text))) {
      var steg = (VECKODAG[m[2]] - new Date(idag).getUTCDay() + 7) % 7;
      if (m[1] && steg === 0) {
        steg = 7;
      }
      return idag + steg * DAG;
    }
    if ((m = /^(\d{1,2}) ([a-zåäö]+)(?: (\d{4}))?$/.exec(text)) && MANAD_NR.hasOwnProperty(m[2])) {
      return m[3] ? dagMs(+m[3], MANAD_NR[m[2]], +m[1]) : utanAr(idag, +m[1], MANAD_NR[m[2]]);
    }
    if ((m = /^(\d{1,2})\/(\d{1,2})(?:\/(\d{4}))?$/.exec(text))) {
      return m[3] ? dagMs(+m[3], +m[2], +m[1]) : utanAr(idag, +m[1], +m[2]);
    }
    return chronoFallback(text, idag);
  }

  /**
   * tolka("imorgon") -> { iso: "2026-12-14", tolkning: "måndag 14 december 2026" } eller null.
   * idagIso styr «idag» (standard: lokalt idag). Används av testet med fast datum.
   */
  function tolka(text, idagIso) {
    var s = String(text == null ? '' : text).trim();
    if (!s) {
      return null;
    }
    var idag;
    if (idagIso) {
      var p = /^(\d{4})-(\d{2})-(\d{2})$/.exec(idagIso);
      idag = p ? dagMs(+p[1], +p[2], +p[3]) : null;
    } else {
      var n = new Date();
      idag = Date.UTC(n.getFullYear(), n.getMonth(), n.getDate());
    }
    if (idag === null) {
      return null;
    }
    var t = s.toLowerCase().replace(/\s+/g, ' ');
    var utfall = ms(idag, t);
    if (utfall === null) {
      return null;
    }
    var dt = new Date(utfall);
    var y = dt.getUTCFullYear();
    if (y < 1000 || y > 9999) {
      return null; // date-fältet kräver fyra siffror i året
    }
    var mo = dt.getUTCMonth() + 1;
    var d = dt.getUTCDate();
    var iso = y + '-' + (mo < 10 ? '0' : '') + mo + '-' + (d < 10 ? '0' : '') + d;
    return {
      iso: iso,
      tolkning: VECKODAG_NAMN[dt.getUTCDay()] + ' ' + d + ' ' + MANADER[mo - 1] + ' ' + y
    };
  }

  function koppla(input) {
    var namn = input.getAttribute('data-datum-sv');
    var falt = input.form ? input.form.elements[namn] : document.getElementsByName(namn)[0];
    if (!falt || falt.type !== 'date') {
      return;
    }
    var ut = document.createElement('small');
    ut.className = 'datum-sv-tolkning';
    ut.setAttribute('aria-live', 'polite');
    input.insertAdjacentElement('afterend', ut);

    function uppdatera() {
      var s = input.value.trim();
      if (!s) {
        ut.textContent = '';
        return;
      }
      var r = tolka(s);
      if (!r) {
        ut.textContent = 'Kunde inte tolka datumet. Datumfältet ändras inte.';
        return;
      }
      if (falt.value !== r.iso) {
        falt.value = r.iso;
        falt.dispatchEvent(new Event('change', { bubbles: true }));
      }
      ut.textContent = '→ ' + r.tolkning;
    }

    input.addEventListener('input', uppdatera);
    input.addEventListener('change', uppdatera);
    input.addEventListener('blur', uppdatera);
  }

  function init() {
    var els = document.querySelectorAll('input[data-datum-sv]');
    for (var i = 0; i < els.length; i++) {
      koppla(els[i]);
    }
  }

  root.datumSv = { tolka: tolka };
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', init);
    } else {
      init();
    }
  }
})(this);
