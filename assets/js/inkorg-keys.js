/* Tangentbordsgenvägar for Inkorg (Step 3, vision plan).
   j/k navigate, r reply, e status, a assign, / search, ? help. */
(function (root) {
  var doc = root.document;
  if (!doc) { return; }

  function ready(fn) {
    if (doc.readyState !== 'loading') { fn(); }
    else { doc.addEventListener('DOMContentLoaded', fn); }
  }

  ready(function () {
    var ix = doc.getElementById('ix');
    if (!ix) { return; }

    var helpEl = null;

    function isEditing() {
      var el = doc.activeElement;
      if (!el) { return false; }
      var tag = el.tagName;
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') { return true; }
      if (el.isContentEditable) { return true; }
      return false;
    }

    function dialogOpen() {
      var open = doc.querySelector('dialog[open]');
      return !!open;
    }

    function getRows() {
      var wrap = doc.getElementById('ix-items-wrap');
      if (!wrap) { return []; }
      return Array.prototype.slice.call(wrap.querySelectorAll('[data-ix-id]'));
    }

    function currentIndex(rows) {
      for (var i = 0; i < rows.length; i++) {
        if (rows[i].classList.contains('is-on')) { return i; }
      }
      return -1;
    }

    function selectRow(rows, idx) {
      if (idx < 0 || idx >= rows.length) { return; }
      var row = rows[idx];
      var link = row.querySelector('a.item-main, a.ix-face');
      if (link) { link.click(); }
      else { row.click(); }
      row.scrollIntoView({ block: 'nearest' });
    }

    function navigate(delta) {
      var rows = getRows();
      if (!rows.length) { return; }
      var cur = currentIndex(rows);
      var next = cur + delta;
      if (cur === -1) { next = delta > 0 ? 0 : rows.length - 1; }
      if (next < 0) { next = 0; }
      if (next >= rows.length) { next = rows.length - 1; }
      if (next === cur) { return; }
      selectRow(rows, next);
    }

    function clickFirst(sel) {
      var el = ix.querySelector(sel);
      if (el) { el.click(); return true; }
      return false;
    }

    function toggleHelp() {
      if (helpEl) {
        helpEl.remove();
        helpEl = null;
        return;
      }
      helpEl = doc.createElement('div');
      helpEl.className = 'ix-keys-help';
      helpEl.setAttribute('role', 'dialog');
      helpEl.setAttribute('aria-label', 'Tangentbordsgenvägar');
      helpEl.innerHTML =
        '<h3>Tangentbordsgenvägar</h3>' +
        '<dl>' +
        '<div><dt>j / k</dt><dd>Nästa / föregående ärende</dd></div>' +
        '<div><dt>r</dt><dd>Svara</dd></div>' +
        '<div><dt>e</dt><dd>Ändra status</dd></div>' +
        '<div><dt>a</dt><dd>Tilldela</dd></div>' +
        '<div><dt>/</dt><dd>Sök</dd></div>' +
        '<div><dt>?</dt><dd>Visa/dölj genvägar</dd></div>' +
        '</dl>' +
        '<button type="button" class="ix-keys-close" aria-label="Stäng">×</button>';
      ix.appendChild(helpEl);
      helpEl.querySelector('.ix-keys-close').addEventListener('click', function () {
        toggleHelp();
      });
    }

    doc.addEventListener('keydown', function (ev) {
      if (ev.metaKey || ev.ctrlKey || ev.altKey) { return; }
      if (dialogOpen()) {
        if (ev.key === 'Escape' && helpEl) { toggleHelp(); }
        return;
      }
      if (helpEl && ev.key === 'Escape') { toggleHelp(); return; }
      if (isEditing()) { return; }

      switch (ev.key) {
        case 'j': navigate(1); break;
        case 'k': navigate(-1); break;
        case 'r':
          clickFirst('[data-ix-compose="draft"]') || clickFirst('[data-ix-compose="reply"]');
          break;
        case 'e': clickFirst('[data-status-btn]'); break;
        case 'a': clickFirst('[data-assign-btn]'); break;
        case '/':
          ev.preventDefault();
          var search = doc.querySelector('.ix-nd-search input[type="search"]');
          if (search) { search.focus(); }
          break;
        case '?': toggleHelp(); break;
        default: return;
      }
    });
  });
})(typeof window !== 'undefined' ? window : this);
