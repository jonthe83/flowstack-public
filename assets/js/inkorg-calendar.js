/* Föreslå lediga tider: hämtar kalenderslots och infogar i svarsrutan. */
(function () {
    'use strict';
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-ix-cal-suggest]');
        if (!btn || btn.disabled) return;
        var form = btn.closest('form');
        var ta = form && form.querySelector('[data-ix-reply]');
        if (!ta) return;
        btn.disabled = true;
        var orig = btn.textContent;
        btn.textContent = 'Hämtar…';
        fetch(location.pathname + '?p=inkorg&ix_part=calendar_suggest', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.ok || !d.text) return;
                var pos = ta.selectionStart != null ? ta.selectionStart : ta.value.length;
                var pre = pos > 0 && ta.value[pos - 1] !== '\n' ? '\n\n' : '\n';
                var ins = pre + d.text;
                ta.value = ta.value.substring(0, pos) + ins + ta.value.substring(pos);
                ta.focus();
                ta.selectionStart = ta.selectionEnd = pos + ins.length;
                ta.dispatchEvent(new Event('input', { bubbles: true }));
            })
            .catch(function () {})
            .finally(function () {
                btn.disabled = false;
                btn.textContent = orig;
            });
    });
})();
