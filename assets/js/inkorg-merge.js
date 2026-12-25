/* Inkorg: slå ihop ärenden för hand (dialogen #ix-merge) och fliken Vidarebefordra (#ix-forward).
   Förslagen hämtas med POST inkorg.merge_candidates (format=json, csrf från formuläret). Ingen skickar av sig själv:
   Vidarebefordra och Slå ihop skickas bara när användaren klickar på knappen. Serverdata ritas med textContent. */
(function () {
    'use strict';

    var seq = 0;
    var state = { current: null, cands: [] };

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined && text !== null) { n.textContent = String(text); }
        return n;
    }

    function millis(v) {
        var t = Date.parse(String(v || '').replace(' ', 'T'));
        return isNaN(t) ? 0 : t;
    }

    function closeMenu(btn) {
        var m = btn.closest('.ix-menu');
        if (m) { m.hidden = true; }
    }

    function status(dlg, text) {
        var s = dlg.querySelector('[data-ix-merge-status]');
        if (!s) { return; }
        s.textContent = text || '';
        s.hidden = !text;
    }

    function openMerge() {
        var dlg = document.getElementById('ix-merge');
        if (!dlg) { return; }
        var q = dlg.querySelector('[data-ix-merge-q]');
        if (q) { q.value = ''; }
        status(dlg, '');
        if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
        load(dlg, '');
    }

    function load(dlg, q) {
        var form = dlg.querySelector('[data-ix-merge-form]');
        if (!form) { return; }
        var mine = ++seq;
        var fd = new FormData(form);
        fd.set('action', 'inkorg.merge_candidates');
        fd.set('q', q);
        var url = form.getAttribute('action') || '';
        url += (url.indexOf('?') < 0 ? '?' : '&') + 'format=json';
        var fail = 'Kunde inte hämta förslag. Försök igen.';
        fetch(url, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) {
                return r.json().then(function (j) { return { ok: r.ok, j: j || {} }; }, function () { return { ok: false, j: {} }; });
            })
            .then(function (x) {
                if (mine !== seq) { return; }
                if (!x.ok || x.j.ok === false || !x.j.row) {
                    render(dlg, null);
                    status(dlg, x.j.flash || fail);
                    return;
                }
                render(dlg, x.j.row);
            }, function () {
                if (mine === seq) { render(dlg, null); status(dlg, fail); }
            });
    }

    function render(dlg, row) {
        var list = dlg.querySelector('[data-ix-merge-list]');
        var none = dlg.querySelector('[data-ix-merge-none]');
        var go = dlg.querySelector('[data-ix-merge-go]');
        var prev = dlg.querySelector('[data-ix-merge-prev]');
        list.textContent = '';
        state.current = row ? row.current : null;
        state.cands = row && Array.isArray(row.candidates) ? row.candidates : [];
        status(dlg, '');
        state.cands.forEach(function (c) {
            var lab = el('label', 'ix-merge-cand');
            var inp = el('input');
            inp.type = 'radio';
            inp.name = 'other';
            inp.value = String(c.id);
            var b = el('span', 'ix-merge-cb');
            b.appendChild(el('b', '', c.subject || '(ingen rubrik)'));
            b.appendChild(el('span', '', c.who + ' · ' + c.last_label + ' · ' + c.status_label + ' · ' + c.count + ' mejl'));
            b.appendChild(el('em', '', c.snippet));
            lab.appendChild(inp);
            lab.appendChild(b);
            list.appendChild(lab);
        });
        if (none) { none.hidden = state.cands.length > 0; }
        go.disabled = true;
        prev.hidden = true;
        if (state.cands.length > 0 && state.current) {
            var first = list.querySelector('input[name=other]');
            if (first) { first.checked = true; pick(dlg, state.cands[0]); }
        }
    }

    function pick(dlg, c) {
        var go = dlg.querySelector('[data-ix-merge-go]');
        var prev = dlg.querySelector('[data-ix-merge-prev]');
        var tl = dlg.querySelector('[data-ix-merge-timeline]');
        var note = dlg.querySelector('[data-ix-merge-note]');
        var cur = state.current;
        if (!cur) { return; }
        var items = [];
        (cur.timeline || []).forEach(function (x) { items.push({ x: x, i: items.length, t: millis(x.at) }); });
        (c.timeline || []).forEach(function (x) { items.push({ x: x, i: items.length, t: millis(x.at) }); });
        items.sort(function (a, b) { return a.t - b.t || a.i - b.i; });
        tl.textContent = '';
        items.forEach(function (it) {
            var r = el('div', 'ix-merge-pr');
            r.appendChild(el('time', '', it.x.label));
            var s = el('span');
            s.appendChild(el('b', '', it.x.who));
            s.appendChild(document.createTextNode(' · ' + it.x.text));
            r.appendChild(s);
            tl.appendChild(r);
        });
        // Äldst vinner rubriken. Lika tid, eller tom tråd, ger det öppna ärendet (samma regel som servern).
        var cu = cur.first_at || Infinity;
        var ca = c.first_at || Infinity;
        var older = ca < cu ? c : cur;
        note.textContent = 'Rubriken blir «' + (older.subject || '(ingen rubrik)') + '». Ärendet «' + (c.subject || '(ingen rubrik)')
            + '» läggs i papperskorgen och kan återställas därifrån. Nya svar på mejlen i det sammanslagna ärendet hamnar i det öppna ärendet.';
        prev.hidden = false;
        go.disabled = false;
    }

    document.addEventListener('click', function (ev) {
        var t = ev.target;
        if (!t || !t.closest) { return; }
        var fwdOpen = t.closest('[data-ix-fwd-open]');
        if (fwdOpen) {
            var comp = document.getElementById('ix-composer');
            var fwd = document.getElementById('ix-forward');
            if (!fwd) { return; }
            if (comp) { comp.hidden = true; }
            fwd.hidden = false;
            closeMenu(fwdOpen);
            var to = fwd.querySelector('input[name=to]');
            if (to) { to.focus(); }
            return;
        }
        var back = t.closest('[data-ix-fwd-back]');
        if (back) {
            var fw = document.getElementById('ix-forward');
            var cm = document.getElementById('ix-composer');
            if (fw) { fw.hidden = true; }
            if (cm) {
                cm.hidden = false;
                var kind = cm.querySelector('input[name=kind][value="' + back.getAttribute('data-ix-fwd-back') + '"]');
                if (kind) { kind.checked = true; kind.dispatchEvent(new Event('change', { bubbles: true })); }
            }
            return;
        }
        var cc = t.closest('[data-ix-fwd-cc]');
        if (cc) {
            var field = cc.closest('form') && cc.closest('form').querySelector('input[name=cc]');
            if (field) { field.hidden = !field.hidden; if (!field.hidden) { field.focus(); } }
            return;
        }
        if (t.closest('[data-ix-merge-open]')) {
            closeMenu(t.closest('[data-ix-merge-open]'));
            openMerge();
            return;
        }
        var close = t.closest('[data-ix-merge-close]');
        if (close) {
            var d = close.closest('dialog');
            if (d) { d.close(); }
        }
    });

    document.addEventListener('change', function (ev) {
        var t = ev.target;
        if (!t || t.name !== 'other' || !t.closest || !t.closest('[data-ix-merge-list]')) { return; }
        var dlg = t.closest('dialog');
        var c = state.cands.filter(function (x) { return String(x.id) === t.value; })[0];
        if (dlg && c) { pick(dlg, c); }
    });

    var qTimer = null;
    document.addEventListener('input', function (ev) {
        var t = ev.target;
        if (!t || !t.matches || !t.matches('[data-ix-merge-q]')) { return; }
        var dlg = t.closest('dialog');
        if (!dlg) { return; }
        clearTimeout(qTimer);
        qTimer = setTimeout(function () { load(dlg, t.value.trim()); }, 250);
    });

    document.addEventListener('keydown', function (ev) {
        // Enter i sökrutan ska inte skicka formuläret (Slå ihop skickas bara av knappen).
        if (ev.key === 'Enter' && ev.target && ev.target.matches && ev.target.matches('[data-ix-merge-q]')) {
            ev.preventDefault();
        }
    });

    document.addEventListener('submit', function (ev) {
        var f = ev.target;
        if (f && f.matches && f.matches('[data-ix-merge-form]') && !f.querySelector('input[name=other]:checked')) {
            ev.preventDefault();
        }
    });
})();
