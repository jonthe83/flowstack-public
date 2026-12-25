<?php

declare(strict_types=1);

/**
 * Bilagor i svarsrutan. Listan bor i skriptet och skrivs till input.files
 * precis innan FormData läses, så borttagna filer inte följer med Skicka
 * eller Spara utkast. Utkast i backend lagrar inte bilagor.
 */
function flow_inkorg_reply_files_script(): string
{
    return <<<'HTML'
<script>
(function () {
  if (window.flowInkorgReplyFiles) { return; }
  function listOf(input) {
    if (!input._flowFiles) { input._flowFiles = []; }
    return input._flowFiles;
  }
  function formOf(node) {
    if (!node) { return null; }
    if (node.form) { return node.form; }
    if (node.closest) { return node.closest('form'); }
    return null;
  }
  function paint(input) {
    var form = formOf(input);
    if (!form || !form.querySelector) { return; }
    var box = form.querySelector('[data-ix-filechips]');
    if (!box) { return; }
    var files = listOf(input);
    box.textContent = '';
    files.forEach(function (file, index) {
      var name = (file && file.name) ? file.name : 'bilaga';
      var chip = document.createElement('span');
      chip.className = 'ix-filechip';
      var label = document.createElement('span');
      label.className = 'ix-filechip-name';
      label.textContent = name;
      var x = document.createElement('button');
      x.type = 'button';
      x.className = 'ix-filechip-x';
      x.setAttribute('data-ix-file-remove', String(index));
      x.setAttribute('aria-label', 'Ta bort ' + name);
      x.textContent = '×';
      chip.appendChild(label);
      chip.appendChild(x);
      box.appendChild(chip);
    });
  }
  function add(input, picked) {
    var files = listOf(input);
    Array.prototype.forEach.call(picked || [], function (file) {
      if (file) { files.push(file); }
    });
    paint(input);
    return files.slice();
  }
  function removeAt(input, index) {
    var files = listOf(input);
    var at = Number(index);
    if (at >= 0 && at < files.length) { files.splice(at, 1); }
    paint(input);
    return files.slice();
  }
  var BLOCK = 'Bilagorna kunde inte följa med. Inget skickades.';
  function sync(input) {
    var files = listOf(input).slice();
    if (typeof DataTransfer !== 'function') {
      return files;
    }
    try {
      var dt = new DataTransfer();
      files.forEach(function (file) { dt.items.add(file); });
      input.files = dt.files;
    } catch (err) {}
    return files;
  }
  function posted(input) {
    var files = listOf(input).slice();
    sync(input);
    var fd = new FormData();
    try {
      files.forEach(function (file) {
        fd.append('files[]', file, (file && file.name) ? file.name : 'bilaga');
      });
    } catch (err) {
      return null;
    }
    if (fd.getAll('files[]').length !== files.length) { return null; }
    return fd;
  }
  function install(fd, input) {
    var packed = posted(input);
    var files = listOf(input);
    if (!packed) { return { ok: false, error: BLOCK }; }
    try {
      if (typeof fd.delete === 'function') { fd.delete('files[]'); }
      packed.getAll('files[]').forEach(function (file) {
        fd.append('files[]', file, (file && file.name) ? file.name : 'bilaga');
      });
    } catch (err) {
      return { ok: false, error: BLOCK };
    }
    if (fd.getAll('files[]').length !== files.length) {
      return { ok: false, error: BLOCK };
    }
    return { ok: true, error: '' };
  }
  window.flowInkorgReplyFiles = { add: add, removeAt: removeAt, sync: sync, posted: posted, install: install, listOf: listOf };
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) { return; }
    var attach = t.closest('[data-ix-attach]');
    if (attach) {
      var form = formOf(attach);
      var input = form && form.querySelector ? form.querySelector('[data-ix-files]') : null;
      if (input && input.click) { input.click(); }
      return;
    }
    var x = t.closest('[data-ix-file-remove]');
    if (!x) { return; }
    var chipForm = formOf(x);
    var chipInput = chipForm && chipForm.querySelector ? chipForm.querySelector('[data-ix-files]') : null;
    if (!chipInput) { return; }
    if (ev.preventDefault) { ev.preventDefault(); }
    removeAt(chipInput, x.getAttribute('data-ix-file-remove'));
  });
  document.addEventListener('change', function (ev) {
    var input = ev.target;
    if (!input || !input.matches || !input.matches('[data-ix-files]')) { return; }
    var picked = Array.prototype.slice.call(input.files || []);
    input.value = '';
    if (picked.length) { add(input, picked); }
  });
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form || !form.querySelector) { return; }
    var input = form.querySelector('[data-ix-files]');
    if (input) { sync(input); }
  }, true);
})();
</script>
HTML;
}
