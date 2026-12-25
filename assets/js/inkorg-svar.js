/* Inkorg, färdiga svar: popup i svarsrutan. Lyssnarna ligger på document, eftersom tråden byts ut i sidan.
   Elementen slås upp vid varje händelse, data läses vid öppning. Infogar bara i textrutan, sparar inget. */
(function () {
    'use strict';

    var state = { items: [], vals: [], shown: [], idx: -1, cursorSeen: false, saved: null, pre: null };

    function composer() {
        return document.querySelector('#ix-composer textarea[name=body]');
    }

    function els() {
        var pop = document.getElementById('ix-svar');
        var btn = document.querySelector('[data-ix-svar-open]');
        if (!pop || !btn) {
            return null;
        }
        var o = {
            pop: pop,
            btn: btn,
            q: pop.querySelector('[data-ix-svar-q]'),
            list: pop.querySelector('[data-ix-svar-items]'),
            none: pop.querySelector('[data-ix-svar-none]'),
            pvName: pop.querySelector('[data-ix-svar-name]'),
            pvText: pop.querySelector('[data-ix-svar-text]'),
            insBtn: pop.querySelector('[data-ix-svar-insert]')
        };
        for (var k in o) {
            if (!o[k]) {
                return null;
            }
        }
        return o;
    }

    function renderPreview(x, it) {
        x.pvName.textContent = it ? it.name : '';
        x.pvText.textContent = '';
        if (!it) {
            return;
        }
        // Markerar alla ifyllda värden (längst först vid samma träff). Värdena skrivs som text, aldrig som HTML.
        var txt = it.filled;
        var pos = 0;
        while (pos < txt.length) {
            var hit = -1;
            var val = '';
            for (var k = 0; k < state.vals.length; k++) {
                var at = txt.indexOf(state.vals[k], pos);
                if (at !== -1 && (hit === -1 || at < hit)) {
                    hit = at;
                    val = state.vals[k];
                }
            }
            if (hit === -1) {
                break;
            }
            x.pvText.appendChild(document.createTextNode(txt.slice(pos, hit)));
            var mark = document.createElement('mark');
            mark.className = 'ix-fv';
            mark.textContent = val;
            x.pvText.appendChild(mark);
            pos = hit + val.length;
        }
        x.pvText.appendChild(document.createTextNode(txt.slice(pos)));
    }

    function pick(x, i) {
        var nodes = x.list.querySelectorAll('.ix-svar-item');
        state.idx = i >= 0 && i < state.shown.length ? i : -1;
        for (var j = 0; j < nodes.length; j++) {
            nodes[j].classList.toggle('is-on', j === state.idx);
            nodes[j].setAttribute('aria-selected', j === state.idx ? 'true' : 'false');
        }
        renderPreview(x, state.idx >= 0 ? state.shown[state.idx] : null);
        x.insBtn.disabled = state.idx < 0;
    }

    function renderList(x) {
        var qv = x.q.value.trim().toLowerCase();
        state.shown = state.items.filter(function (it) {
            return qv === '' || (it.name + ' ' + it.raw).toLowerCase().indexOf(qv) !== -1;
        });
        x.list.textContent = '';
        state.shown.forEach(function (it, i) {
            var li = document.createElement('li');
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'ix-svar-item';
            b.setAttribute('role', 'option');
            b.setAttribute('data-idx', String(i));
            var name = document.createElement('span');
            name.className = 'ix-svar-item-name';
            name.textContent = it.name;
            var sub = document.createElement('span');
            sub.className = 'ix-svar-item-sub';
            sub.textContent = it.raw.split('\n')[0];
            b.appendChild(name);
            b.appendChild(sub);
            li.appendChild(b);
            x.list.appendChild(li);
        });
        x.none.hidden = state.shown.length !== 0;
        pick(x, state.shown.length ? 0 : -1);
    }

    function place(x) {
        var f = document.getElementById('ix-composer');
        if (!f) {
            return;
        }
        var r = f.getBoundingClientRect();
        x.pop.style.left = Math.max(8, r.left) + 'px';
        x.pop.style.width = Math.min(r.width, 760) + 'px';
        x.pop.style.bottom = (window.innerHeight - r.top + 8) + 'px';
    }

    function parseItems(raw) {
        try {
            return JSON.parse(raw || '[]');
        } catch (err) {
            return [];
        }
    }

    function parseVals(raw) {
        return parseItems(raw).filter(function (v) {
            return typeof v === 'string' && v !== '';
        });
    }

    function open(x) {
        var ta = composer();
        // Markören sparas före fokusflytt: sann bara om textrutan hade fokus.
        var sel = state.pre;
        state.pre = null;
        if (!sel && ta && document.activeElement === ta) {
            sel = { s: ta.selectionStart, e: ta.selectionEnd };
        }
        state.items = parseItems(x.pop.getAttribute('data-ix-svar-data'));
        state.vals = parseVals(x.pop.getAttribute('data-ix-svar-vals'));
        state.shown = [];
        state.idx = -1;
        state.cursorSeen = sel !== null;
        state.saved = sel;
        place(x);
        x.pop.hidden = false;
        x.btn.setAttribute('aria-expanded', 'true');
        x.q.value = '';
        renderList(x);
        x.q.focus();
    }

    function close(x, refocus) {
        x.pop.hidden = true;
        x.btn.setAttribute('aria-expanded', 'false');
        state.cursorSeen = false;
        state.saved = null;
        var t = composer();
        if (refocus && t) {
            t.focus();
        }
    }

    function insert(x) {
        var it = state.idx >= 0 ? state.shown[state.idx] : null;
        var t = composer();
        if (!it || !t) {
            return;
        }
        var text = it.filled;
        var start = t.value.length;
        var end = start;
        if (state.cursorSeen && state.saved) {
            start = Math.min(state.saved.s, t.value.length);
            end = Math.min(state.saved.e, t.value.length);
        } else if (t.value !== '') {
            text = '\n\n' + text; // sist i texten, med en tom rad före
        }
        t.setRangeText(text, start, end, 'end');
        t.dispatchEvent(new Event('input', { bubbles: true }));
        close(x, false);
        t.focus();
    }

    document.addEventListener('mousedown', function (ev) {
        if (!ev.target.closest || !ev.target.closest('[data-ix-svar-open]')) {
            return;
        }
        // Körs före fokusflytten till knappen, så markören hinner sparas.
        var ta = composer();
        state.pre = ta && document.activeElement === ta ? { s: ta.selectionStart, e: ta.selectionEnd } : null;
    }, true);

    document.addEventListener('click', function (ev) {
        var t = ev.target;
        var x = els();
        if (!x || !t.closest) {
            return;
        }
        if (t.closest('[data-ix-svar-open]')) {
            if (x.pop.hidden) {
                open(x);
            } else {
                close(x, true);
            }
            return;
        }
        if (x.pop.hidden) {
            return;
        }
        var row = t.closest('.ix-svar-item');
        if (row) {
            pick(x, Number(row.getAttribute('data-idx')));
            return;
        }
        if (t.closest('[data-ix-svar-insert]')) {
            insert(x);
            return;
        }
        if (t.closest('[data-ix-svar-cancel]')) {
            close(x, true);
            return;
        }
        if (!x.pop.contains(t)) {
            close(x, false);
        }
    });

    document.addEventListener('input', function (ev) {
        if (!ev.target.matches || !ev.target.matches('[data-ix-svar-q]')) {
            return;
        }
        var x = els();
        if (x && !x.pop.hidden) {
            renderList(x);
        }
    });

    document.addEventListener('keydown', function (ev) {
        var x = els();
        if (!x || x.pop.hidden) {
            return;
        }
        if (ev.key === 'Escape') {
            close(x, true);
            return;
        }
        if (ev.target !== x.q) {
            return;
        }
        if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
            ev.preventDefault();
            var step = state.idx + (ev.key === 'ArrowDown' ? 1 : -1);
            pick(x, Math.max(0, Math.min(state.shown.length - 1, step)));
        } else if (ev.key === 'Enter') {
            ev.preventDefault();
            insert(x);
        }
    });
})();
