/**
 * @-mention autocomplete for internal notes in the inbox.
 * Reads the staff names from #ix[data-ix-staff] (already on the page).
 * Attaches to the reply textarea [data-ix-reply] when note tab is active.
 */
(function () {
  'use strict';

  var root = document.getElementById('ix');
  if (!root) return;

  var people;
  try {
    people = JSON.parse(root.getAttribute('data-ix-staff') || '{}');
  } catch (e) {
    return;
  }
  var staff = [];
  for (var id in people) {
    if (people.hasOwnProperty(id) && typeof people[id] === 'string') {
      staff.push({ id: id, name: people[id], lower: people[id].toLowerCase() });
    }
  }
  if (!staff.length) return;

  var box = null; // the dropdown element
  var ta = null;  // current textarea
  var items = []; // filtered matches
  var sel = 0;    // selected index

  function findTextarea() {
    return root.querySelector('textarea[data-ix-reply]');
  }

  function isNoteMode() {
    var radio = root.querySelector('input[name="kind"][value="note"]');
    return radio && radio.checked;
  }

  function getQuery(el) {
    var val = el.value;
    var pos = el.selectionStart;
    if (pos == null) return null;
    var before = val.substring(0, pos);
    var at = before.lastIndexOf('@');
    if (at < 0) return null;
    if (at > 0 && /\w/.test(before[at - 1])) return null;
    var q = before.substring(at + 1);
    if (/\s/.test(q) && q.length > 20) return null;
    return { start: at, query: q.toLowerCase() };
  }

  function filter(q) {
    if (q === '') return staff.slice(0, 6);
    var out = [];
    for (var i = 0; i < staff.length; i++) {
      if (staff[i].lower.indexOf(q) === 0) out.push(staff[i]);
    }
    for (var j = 0; j < staff.length; j++) {
      if (staff[j].lower.indexOf(q) > 0 && out.indexOf(staff[j]) < 0) out.push(staff[j]);
    }
    return out.slice(0, 6);
  }

  function show(el, matches) {
    if (!box) {
      box = document.createElement('div');
      box.className = 'ix-mention-ac';
      box.setAttribute('role', 'listbox');
    }
    box.innerHTML = '';
    items = matches;
    sel = 0;
    for (var i = 0; i < matches.length; i++) {
      var opt = document.createElement('div');
      opt.className = 'ix-mention-opt' + (i === 0 ? ' is-sel' : '');
      opt.setAttribute('role', 'option');
      opt.textContent = matches[i].name;
      opt.setAttribute('data-idx', String(i));
      box.appendChild(opt);
    }
    var parent = el.parentElement;
    if (parent && !box.parentElement) {
      parent.style.position = 'relative';
      parent.appendChild(box);
    }
    box.hidden = false;
  }

  function hide() {
    if (box) box.hidden = true;
    items = [];
  }

  function pick(el, m) {
    var info = getQuery(el);
    if (!info) return;
    var before = el.value.substring(0, info.start);
    var after = el.value.substring(el.selectionStart);
    el.value = before + '@' + m.name + ' ' + after;
    var newPos = info.start + 1 + m.name.length + 1;
    el.selectionStart = el.selectionEnd = newPos;
    hide();
    el.focus();
  }

  document.addEventListener('input', function (e) {
    if (e.target !== findTextarea()) return;
    if (!isNoteMode()) { hide(); return; }
    var info = getQuery(e.target);
    if (!info) { hide(); return; }
    var matches = filter(info.query);
    if (!matches.length) { hide(); return; }
    ta = e.target;
    show(e.target, matches);
  });

  document.addEventListener('keydown', function (e) {
    if (!box || box.hidden || !items.length) return;
    if (e.target !== ta) return;
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      sel = (sel + 1) % items.length;
      updateSel();
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      sel = (sel - 1 + items.length) % items.length;
      updateSel();
    } else if (e.key === 'Enter' || e.key === 'Tab') {
      e.preventDefault();
      pick(ta, items[sel]);
    } else if (e.key === 'Escape') {
      hide();
    }
  });

  function updateSel() {
    var opts = box.querySelectorAll('.ix-mention-opt');
    for (var i = 0; i < opts.length; i++) {
      opts[i].classList.toggle('is-sel', i === sel);
    }
  }

  document.addEventListener('click', function (e) {
    if (!box || box.hidden) return;
    var opt = e.target.closest && e.target.closest('.ix-mention-opt');
    if (opt && ta) {
      var idx = parseInt(opt.getAttribute('data-idx'), 10);
      if (items[idx]) pick(ta, items[idx]);
      return;
    }
    if (e.target !== ta) hide();
  });
})();
