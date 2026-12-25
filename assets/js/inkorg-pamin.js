/* Inkorg: «Påminn mig om inget svar». Visar och döljer datumfältet och förklaringen, och döljer panelen för anteckning.
   Gör inget annat: valet skickas med svaret av formuläret, och serverdelen sparar det. */
(function () {
    'use strict';

    var DAYS = ['sön', 'mån', 'tis', 'ons', 'tors', 'fre', 'lör'];
    var MONTHS = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];

    // «tors 17 dec» ur «Y-m-d» (samma form som serverdelen)
    function label(ymd) {
        var p = ymd.split('-');
        var d = new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]), 12);
        return DAYS[d.getDay()] + ' ' + Number(p[2]) + ' ' + MONTHS[Number(p[1]) - 1];
    }

    function refresh(panel) {
        var chosen = panel.querySelector('input[name=pamin]:checked');
        var date = panel.querySelector('[data-ix-pamin-date]');
        var custom = !!chosen && chosen.value === 'custom';
        if (date) {
            date.hidden = !custom;
        }
        var ymd = '';
        if (chosen) {
            ymd = custom ? (date ? date.value : '') : (chosen.getAttribute('data-ymd') || '');
        }
        var text = panel.querySelector('[data-ix-pamin-text]');
        var when = panel.querySelector('[data-ix-pamin-when]');
        if (text && when) {
            when.textContent = ymd !== '' ? label(ymd) : '';
            text.hidden = ymd === '';
        }
    }

    function noteMode() {
        return !!document.querySelector('#ix-composer input[name=kind][value=note]:checked');
    }

    function syncNote() {
        var panel = document.querySelector('#ix-composer [data-ix-pamin="new"]');
        if (panel) {
            panel.hidden = noteMode();
        }
    }

    document.addEventListener('change', function (ev) {
        var t = ev.target;
        if (t && t.name === 'kind') {
            syncNote();
            return;
        }
        var panel = t && t.closest ? t.closest('[data-ix-pamin]') : null;
        if (panel) {
            refresh(panel);
        }
    });

    document.addEventListener('input', function (ev) {
        var panel = ev.target && ev.target.closest ? ev.target.closest('[data-ix-pamin]') : null;
        if (panel) {
            refresh(panel);
        }
    });

    // Tråden byts ut i sidan: när en ny svarsruta kommer in ska panelen börja tom och synas rätt.
    document.addEventListener('reset', function (ev) {
        var form = ev.target;
        var panel = form && form.querySelector ? form.querySelector('[data-ix-pamin]') : null;
        if (panel) {
            setTimeout(function () {
                refresh(panel);
                syncNote();
            }, 0);
        }
    });
})();
