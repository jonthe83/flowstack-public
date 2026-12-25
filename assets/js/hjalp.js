/* Flytande hjälpknapp (cirkel) och chattruta med live-sökning i hjälpartiklarna. */
(function () {
    'use strict';

    var self = document.currentScript;
    var CSS_HREF = (self && self.src && self.src.match(/^(.*)\/assets\/js\/hjalp\.js/))
        ? self.src.replace(/\/assets\/js\/hjalp\.js.*$/, '/assets/css/hjalp.css')
        : '/assets/css/hjalp.css';

    function base() {
        return location.pathname.replace(/[^\/]*$/, '');
    }
    function helpUrl(params) {
        return base() + 'index.php?' + new URLSearchParams(params).toString();
    }
    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }

    function ensureCss() {
        if (document.querySelector('link[href*="assets/css/hjalp.css"]')) { return; }
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = CSS_HREF;
        document.head.appendChild(link);
    }

    var fab, popup, input, results, timer;
    var open = false;
    var cache = {};

    function build() {
        ensureCss();

        fab = document.createElement('button');
        fab.className = 'hj-fab';
        fab.setAttribute('aria-label', 'Hjälp');
        fab.innerHTML = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';

        popup = document.createElement('div');
        popup.className = 'hj-chat';
        popup.setAttribute('role', 'dialog');
        popup.setAttribute('aria-label', 'Hjälp');
        popup.innerHTML =
            '<div class="hj-chat-head">' +
                '<span class="hj-chat-title">Hjälp</span>' +
                '<button class="hj-chat-close" aria-label="Stäng">&times;</button>' +
            '</div>' +
            '<div class="hj-chat-body">' +
                '<div class="hj-chat-search">' +
                    '<input type="search" placeholder="Sök i hjälpen…" aria-label="Sök i hjälpen">' +
                '</div>' +
                '<div class="hj-chat-results"></div>' +
            '</div>' +
            '<div class="hj-chat-foot">' +
                '<a href="' + esc(helpUrl({p: 'hjalp'})) + '">Visa alla hjälpartiklar →</a>' +
            '</div>';

        input = popup.querySelector('input');
        results = popup.querySelector('.hj-chat-results');

        fab.addEventListener('click', toggle);
        popup.querySelector('.hj-chat-close').addEventListener('click', close);
        input.addEventListener('input', onInput);

        document.body.appendChild(fab);
        document.body.appendChild(popup);
    }

    function toggle() {
        open ? close() : openPopup();
    }

    function openPopup() {
        open = true;
        popup.classList.add('is-open');
        fab.classList.add('is-open');
        input.value = '';
        search('');
        setTimeout(function () { input.focus(); }, 60);
    }

    function close() {
        open = false;
        popup.classList.remove('is-open');
        fab.classList.remove('is-open');
    }

    function onInput() {
        clearTimeout(timer);
        var q = input.value.trim();
        timer = setTimeout(function () { search(q); }, 200);
    }

    function search(q) {
        var key = q.toLowerCase();
        if (cache[key]) {
            render(cache[key], q);
            return;
        }
        var params = {p: 'hjalp', format: 'json'};
        if (q) { params.q = q; }
        var url = helpUrl(params);
        var xhr = new XMLHttpRequest();
        xhr.open('GET', url);
        xhr.onload = function () {
            if (xhr.status === 200) {
                try {
                    var data = JSON.parse(xhr.responseText);
                    cache[key] = data;
                    if (open && input.value.trim() === q) { render(data, q); }
                } catch (e) {
                    results.innerHTML = '<p class="hj-chat-empty">Kunde inte hämta resultat.</p>';
                }
            } else {
                results.innerHTML = '<p class="hj-chat-empty">Kunde inte hämta resultat.</p>';
            }
        };
        xhr.onerror = function () {
            results.innerHTML = '<p class="hj-chat-empty">Kunde inte hämta resultat.</p>';
        };
        xhr.send();
    }

    function render(data, q) {
        if (!data.length) {
            results.innerHTML = '<p class="hj-chat-empty">Inga träffar' + (q ? ' för «' + esc(q) + '»' : '') + '.</p>';
            return;
        }
        var label = q ? 'Resultat' : 'Populära artiklar';
        var html = '<p class="hj-chat-label">' + esc(label) + '</p>';
        for (var i = 0; i < data.length; i++) {
            var a = data[i];
            html += '<a class="hj-chat-item" href="' + esc(helpUrl({p: 'hjalp', a: a.slug})) + '">' +
                '<span class="hj-chat-item-title">' + esc(a.titel) + '</span>' +
                '<span class="hj-chat-item-desc">' + esc(a.ingress) + '</span>' +
                '<span class="hj-chat-item-sec">' + esc(a.sektion) + '</span>' +
            '</a>';
        }
        results.innerHTML = html;
    }

    // Stäng vid Escape
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && open) { close(); }
    });

    // Stäng vid klick utanför
    document.addEventListener('click', function (e) {
        if (open && !popup.contains(e.target) && e.target !== fab && !fab.contains(e.target)) {
            close();
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', build);
    } else {
        build();
    }
})();
