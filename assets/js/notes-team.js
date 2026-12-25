/* Interna anteckningar för kunder (tenant ≥ 2). Sidan ligger i src/pages/notes_team.php.
   Sparar medan man skriver. Varje sparning skickar versionen som lästes: har någon annan sparat svarar servern 409 och inget skrivs över.
   Skalet kör inte om en redan laddad fil, därför anropar sidan flowNotesMount() vid mjuk navigering. */
(function () {
  'use strict';

  function mount() {
    var root = document.querySelector('[data-js="nt"]');
    if (!root || root.ntOn) { return; }
    root.ntOn = true;

    var $ = function (name) { return root.querySelector('[data-js="nt-' + name + '"]'); };
    var seed = JSON.parse($('seed').textContent || '{}');
    var ACTION = root.dataset.action;
    var notes = seed.notes || [];
    var sections = seed.sections || [];
    var view = 'all';
    var openId = 0;
    var dirty = false;
    var seq = 0;
    var timer = 0;
    var inflight = null;
    var conflict = null;
    var failed = false; // senaste sparningen gick inte, av annat skäl än konflikt
    var toastTimer = 0;
    var undo = null;
    var MARK = '\u2063';
    var BOLD = '\u2064';
    var people = seed.people || [];
    var kinds = seed.kinds || {};
    var at = null; // öppen lista efter @
    var linkOn = '';
    var linkGen = 0;
    var linkTimer = 0;
    var metaJob = Promise.resolve();
    var fetchedAt = Date.now();
    var off = new AbortController();

    function h(tag, props) {
      var el = document.createElement(tag);
      Object.keys(props || {}).forEach(function (k) {
        if (k === 'on') { el.addEventListener('click', props.on); }
        else if (k in el) { el[k] = props[k]; }
        else { el.setAttribute(k, props[k]); }
      });
      [].slice.call(arguments, 2).forEach(function (c) { if (c || c === 0) { el.append(c); } });
      return el;
    }
    function fold(s) { return window.FlowSearch ? window.FlowSearch.fold(s) : String(s || '').toLowerCase(); }
    function row(id) { return notes.find(function (n) { return n.id === id; }) || null; }
    function cur() { return row(openId); }
    function section(id) { return sections.find(function (s) { return s.id === id; }) || null; }
    function plain(s) { return s.replace(/\u2063([☐☑])/g, '$1 ').replace(/\u2063#|\u2064/g, ''); }
    function status(text, bad) { $('status').textContent = text || ''; $('status').classList.toggle('is-bad', !!bad); }
    function put(n) {
      var i = notes.findIndex(function (x) { return x.id === n.id; });
      if (i >= 0) { notes[i] = n; } else { notes.push(n); }
    }
    function photoUrl(n, p) { return ACTION + '?p=notes&id=' + n.id + '&photo=' + encodeURIComponent(p.id); }

    function read(res) {
      return res.json().catch(function () { return null; }).then(function (data) {
        if (res.ok && data && data.ok) { return data; }
        var err = new Error((data && data.error) || 'Kunde inte spara. Försök igen.');
        err.data = data;
        throw err;
      });
    }
    function post(action, fields, keepalive) {
      var fd = new FormData();
      Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
      fd.append('action', action);
      fd.append('_csrf', (document.querySelector('meta[name="csrf"]') || {}).content || '');
      // p=notes: utan den prövas modulspärren mot Påminnelser, som kan vara avstängd.
      return fetch(ACTION + '?p=notes', { method: 'POST', body: fd, credentials: 'same-origin', keepalive: !!keepalive, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(read, function () { throw new Error('Ingen kontakt med servern. Texten är kvar här.'); });
    }
    function get(params) {
      return fetch(ACTION + '?' + new URLSearchParams(Object.assign({ p: 'notes' }, params)), { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }).then(read);
    }

    /* ---- Avsnitt och lista ---- */
    function inView(n, v) {
      if (v === 'trash') { return !!n.deleted_at; }
      if (n.deleted_at) { return false; }
      if (v === 'pinned') { return n.pinned; }
      if (v === 'private') { return !!n.private; }
      if (v === 'mentions') { return !!n.mentions_me; }
      if (v.slice(0, 4) === 'sec:') { return n.section === v.slice(4); }
      if (v.slice(0, 4) === 'tag:') { return n.tags.indexOf(v.slice(4)) !== -1; }
      return true;
    }
    function count(v) { return notes.filter(function (n) { return inView(n, v); }).length; }
    function allTags() {
      var set = {};
      notes.forEach(function (n) { if (!n.deleted_at) { n.tags.forEach(function (t) { set[t] = 1; }); } });
      return Object.keys(set).sort(function (a, b) { return a.localeCompare(b, 'sv'); });
    }
    function setView(v) {
      view = v;
      render();
      $('rows').scrollTop = 0;
    }
    function viewBtn(v, label) {
      return h('button', { type: 'button', className: 'nt-view' + (view === v ? ' is-on' : ''), 'aria-current': view === v ? 'true' : 'false', on: function () { setView(v); } },
        h('span', { textContent: label }), h('i', { textContent: count(v) || '' }));
    }
    function renderRail() {
      var open = sections.filter(function (s) { return !s.archived; });
      var old = sections.filter(function (s) { return s.archived; });
      var tags = allTags();
      $('views').replaceChildren(viewBtn('all', 'Alla'), viewBtn('pinned', 'Fästa'), viewBtn('private', 'Mina privata'), viewBtn('mentions', 'Nämner mig'), viewBtn('trash', 'Papperskorg'));
      $('secs').replaceChildren.apply($('secs'), open.map(function (s) { return viewBtn('sec:' + s.id, s.name); }));
      $('tags').replaceChildren.apply($('tags'), tags.map(function (t) { return viewBtn('tag:' + t, '#' + t); }));
      $('tags-head').hidden = !tags.length;
      $('archived').hidden = !old.length;
      $('archived-list').replaceChildren.apply($('archived-list'), old.map(function (s) {
        return h('div', { className: 'nt-arch-row' }, h('span', { textContent: s.name }), h('button', { type: 'button', className: 'nt-link', textContent: 'Ta tillbaka', on: function () { archive(s.id, false); } }));
      }));
      $('tag-list').replaceChildren.apply($('tag-list'), tags.map(function (t) { return h('option', { value: t }); }));
    }
    function day(offset) {
      var d = new Date();
      d.setDate(d.getDate() + offset);
      return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    function group(n) {
      if (n.pinned && view !== 'trash') { return 'Fästa'; }
      if (n.event_date > day(0)) { return 'Kommande'; }
      if (n.event_date === day(0)) { return 'Idag'; }
      if (n.event_date > day(-7)) { return 'Senaste 7 dagarna'; }
      return n.list_date.replace(/^\d+ /, '').replace(/^./, function (c) { return c.toUpperCase(); });
    }
    function renderRows() {
      var q = fold($('q').value).trim();
      var list = notes.filter(function (n) {
        return inView(n, view) && (!q || fold([n.title, plain(n.body), n.tags.join(' '), n.contact_name, n.thread_name, n.deal_name, n.updated_by_name].join(' ')).indexOf(q) !== -1);
      }).sort(function (a, b) {
        return (view === 'trash' ? 0 : b.pinned - a.pinned) || b.event_at.localeCompare(a.event_at) || b.id - a.id;
      });
      var out = [];
      var last = '';
      list.forEach(function (n) {
        var g = group(n);
        if (g !== last) { out.push(h('h3', { textContent: g })); last = g; }
        var first = plain(n.body).split('\n').find(function (l) { return l.trim(); }) || (n.photos.length ? n.photos.length + (n.photos.length === 1 ? ' bild' : ' bilder') : 'Ingen text');
        out.push(h('button', { type: 'button', className: 'nt-row' + (n.id === openId ? ' is-on' : ''), 'aria-current': n.id === openId ? 'true' : 'false', on: function () { open(n.id, true); } },
          h('b', { textContent: n.title || 'Utan titel' }),
          h('span', { className: 'nt-row-text', textContent: first }),
          h('span', { className: 'nt-row-meta', textContent: [n.private ? 'Privat' : '', n.list_date, n.updated_by_name].filter(Boolean).join(' · ') }),
          n.tags.length ? h('span', { className: 'nt-row-tags', textContent: n.tags.map(function (t) { return '#' + t; }).join(' ') }) : null));
      });
      if (!out.length) {
        out.push(h('p', { className: 'nt-empty', textContent: q ? 'Inga träffar.' : view === 'trash' ? 'Papperskorgen är tom.' : view === 'private' ? 'Bara du ser dina privata anteckningar. Välj Privat på en anteckning så hamnar den här.' : view === 'mentions' ? 'Ingen har nämnt dig.' : view === 'pinned' ? 'Fäst en anteckning med nålen så ligger den alltid här.' : 'Inga anteckningar än. Skapa den första.' }));
      }
      $('rows').replaceChildren.apply($('rows'), out);
      var sec = view.slice(0, 4) === 'sec:' ? section(view.slice(4)) : null;
      $('title').textContent = sec ? sec.name : { all: 'Alla', pinned: 'Fästa', trash: 'Papperskorg', private: 'Mina privata', mentions: 'Nämner mig' }[view] || '#' + view.slice(4);
      $('count').textContent = list.length;
      $('sec-tools').hidden = !sec;
      $('new').hidden = view === 'trash';
    }
    function render() { renderRail(); renderRows(); }

    /* ---- Texten: en punkt per rad ---- */
    /* Raden sparas som text. MARK först på raden följt av ☐, ☑ eller # är kryssruta, avbockad och rubrik, BOLD slår på och av fetstil (NotesTeam.php).
       Allt ritas med textContent, så HTML i texten syns som text och körs aldrig. */
    function lineEl(l) {
      var m = /^\u2063([☐☑#])/.exec(l);
      var li = h('li', { className: !m ? '' : m[1] === '#' ? 'is-head' : m[1] === '☑' ? 'is-check is-done' : 'is-check' });
      (m ? l.slice(2) : l.replace(/^•\s*/, '')).split(BOLD).forEach(function (t, i) { if (t) { li.append(i % 2 ? h('b', { textContent: t }) : t); } });
      return li;
    }
    function lineText(li) {
      var head = li.classList.contains('is-head');
      var out = '';
      var on = false;
      var walk = document.createTreeWalker(li, NodeFilter.SHOW_TEXT);
      while (walk.nextNode()) {
        var t = walk.currentNode.data.replace(/[\u2063\u2064]/g, '').replace(/[\u00a0\n]/g, ' ');
        var bold = !head && !!walk.currentNode.parentElement.closest('b, strong');
        if (t && bold !== on) { out += BOLD; on = bold; }
        out += t;
      }
      out = (out.replace(/\s+$/, '') + (on ? BOLD : '')).split(BOLD + BOLD).join('');
      return (head ? MARK + '#' : !li.classList.contains('is-check') ? '' : MARK + (li.classList.contains('is-done') ? '☑' : '☐')) + out;
    }
    function setBody(text) {
      $('body').replaceChildren.apply($('body'), text.split('\n').map(lineEl));
    }
    function tidyBody() {
      var box = $('body');
      [].slice.call(box.childNodes).forEach(function (n) {
        if (n.nodeName !== 'LI') {
          if (n.textContent.trim()) { n.replaceWith(h('li', { textContent: n.textContent })); } else { n.remove(); }
        }
      });
      if (!box.firstChild) {
        box.append(h('li', {}));
        window.getSelection().collapse(box.firstChild, 0);
      }
      // Webbläsaren lägger egna element med stil när rader slås ihop. Bara fetstil får vara kvar.
      var junk = box.querySelectorAll('li :not(b, strong, br)');
      if (junk.length) {
        var sel = window.getSelection();
        var node = sel.anchorNode;
        var at = sel.anchorOffset;
        junk.forEach(function (x) { x.replaceWith.apply(x, x.childNodes); });
        if (node && node.nodeType === 3 && box.contains(node)) { sel.collapse(node, at); }
      }
    }
    function lineAt() {
      var n = window.getSelection().anchorNode;
      var li = n && (n.nodeType === 1 ? n : n.parentElement).closest('li');
      return li && $('body').contains(li) ? li : null;
    }
    /* Raderna som är markerade, annars den sista. */
    function lines() {
      var sel = window.getSelection();
      var hit = lineAt() ? [].filter.call($('body').children, function (li) { return sel.containsNode(li, true) || li === lineAt(); }) : [];
      return hit.length ? hit : [$('body').lastElementChild];
    }
    function setKind(rows, kind) {
      rows.forEach(function (li) { li.className = kind; });
      changed();
      tools();
    }
    function tick(li) { li.classList.toggle('is-done'); changed(); }
    function tools() {
      var li = lineAt();
      $('tools').querySelectorAll('[data-kind]').forEach(function (b) {
        b.setAttribute('aria-pressed', li && (b.dataset.kind ? li.classList.contains(b.dataset.kind) : !/is-(check|head)/.test(li.className)) ? 'true' : 'false');
      });
      $('bold').disabled = !!li && li.classList.contains('is-head');
      $('bold').setAttribute('aria-pressed', li && !$('bold').disabled && document.queryCommandState('bold') ? 'true' : 'false');
      $('task').hidden = !li || !li.classList.contains('is-check') || !li.textContent.trim();
    }
    function bodyText() {
      return [].map.call($('body').children, lineText).join('\n');
    }
    function insertLines(lines) {
      var sel = window.getSelection();
      if (!sel.rangeCount || !$('body').contains(sel.anchorNode)) { return; }
      sel.deleteFromDocument();
      tidyBody();
      var r = sel.getRangeAt(0);
      var li = lineAt() || $('body').lastElementChild;
      if (!li.contains(r.startContainer)) { r.selectNodeContents(li); r.collapse(false); }
      r.setEnd(li, li.childNodes.length);
      var after = r.extractContents(); // behåller fetstilen i resten av raden
      li.append(lines[0]);
      lines.slice(1).forEach(function (l) {
        var n = h('li', { className: li.classList.contains('is-check') ? 'is-check' : '', textContent: l });
        li.after(n);
        li = n;
      });
      var end = li.lastChild;
      if (after.textContent) { li.append(after); }
      if (end && end.data) { sel.collapse(end, end.data.length); } else { sel.collapse(li, 0); }
      changed();
    }

    /* ---- Anteckningen ---- */
    function times(n) {
      return { date: n.event_date, start: n.event_start === '00:00' && !n.event_end_time ? '' : n.event_start, end: n.event_end_time };
    }
    function fill() {
      var n = cur();
      $('editor').hidden = !n;
      $('none').hidden = !!n;
      if (!n) { return; }
      $('h').value = n.title;
      var t = times(n);
      Object.keys(t).forEach(function (k) { $(k).value = t[k]; });
      setBody(n.body);
      dirty = false;
      failed = false;
      fillMeta();
    }
    function fillMeta() {
      var n = cur();
      if (!n) { return; }
      var gone = !!n.deleted_at;
      ['h', 'date', 'start', 'end', 'section', 'tag-in'].forEach(function (k) { $(k).disabled = gone; });
      $('body').contentEditable = gone ? 'false' : 'true';
      ['pin', 'delete', 'photo-btn', 'history', 'tools'].forEach(function (k) { $(k).hidden = gone; });
      $('trashed').hidden = !gone;
      $('conflict').hidden = !conflict;
      $('pin').setAttribute('aria-pressed', n.pinned ? 'true' : 'false');
      $('pin').title = n.pinned ? 'Lossa' : 'Fäst överst';
      $('section').replaceChildren.apply($('section'), sections.filter(function (s) { return !s.archived || s.id === n.section; }).map(function (s) {
        return h('option', { value: s.id, textContent: s.name + (s.archived ? ' (arkiverat)' : ''), selected: s.id === n.section, disabled: s.archived });
      }));
      $('note-tags').replaceChildren.apply($('note-tags'), n.tags.map(function (t) {
        return h('span', { className: 'nt-tag' }, '#' + t, gone ? null : h('button', { type: 'button', textContent: '×', 'aria-label': 'Ta bort etiketten ' + t, on: function () { meta(function () { return { tag_remove: t }; }); } }));
      }));
      $('share').disabled = gone || !n.mine;
      $('share').setAttribute('aria-pressed', n.private ? 'true' : 'false');
      $('share').title = !n.mine ? 'Bara den som skrev anteckningen kan göra den privat' : n.private ? 'Bara du ser anteckningen. Klicka för att dela den med teamet.' : 'Teamet ser anteckningen. Klicka för att göra den privat.';
      $('share-text').textContent = n.private ? 'Privat' : 'Delad';
      $('links').replaceChildren.apply($('links'), [['contact', 'kontakten', n.contact_name], ['booking', 'bokningen', 'Bokningen'], ['thread', 'ärendet', n.thread_name], ['deal', 'affären', n.deal_name]].filter(function (k) { return n[k[0] + '_href']; }).map(function (k) {
        return h('span', { className: 'nt-chip' }, h('a', { href: n[k[0] + '_href'], title: 'Öppna ' + k[1], textContent: k[2] }),
          gone || !kinds[k[0]] ? null : h('button', { type: 'button', textContent: '×', 'aria-label': 'Ta bort kopplingen till ' + k[1], on: function () { link(k[0], ''); } }));
      }));
      $('link-btn').hidden = gone || !Object.keys(kinds).length;
      $('photos').replaceChildren.apply($('photos'), n.photos.map(function (p) {
        return h('figure', {}, h('a', { href: photoUrl(n, p), target: '_blank', rel: 'noopener' }, h('img', { src: photoUrl(n, p), alt: p.name, loading: 'lazy' })),
          gone ? null : h('button', { type: 'button', textContent: '×', 'aria-label': 'Ta bort bilden ' + p.name, on: function () { dropPhoto(p); } }));
      }));
      $('foot').textContent = (n.created_by_name ? 'Skapad av ' + n.created_by_name + ' ' : 'Skapad ') + n.created_label + ' · ' + n.updated_label;
    }
    function setUrl() {
      if (!root.isConnected) { return; }
      var url = new URL(location.href);
      url.searchParams.set('p', 'notes');
      url.searchParams.delete('flash');
      // På mobilen står listan ensam tills man väljer: med id i adressen skulle en omladdning hoppa in i anteckningen. Samma gräns som notes-team.css.
      var seen = root.classList.contains('is-open') || !window.matchMedia('(max-width: 760px)').matches;
      if (openId && seen) { url.searchParams.set('id', openId); } else { url.searchParams.delete('id'); }
      history.replaceState(history.state, '', url.pathname + url.search);
    }
    /* Den andras version tar över. Rutan fylls om direkt: gammal text med nytt versionsnummer skulle skriva över den andras utan varning. */
    function theirs() {
      put(conflict);
      conflict = null;
      fill();
    }
    /* Lämnar aldrig en osparad text utan att fråga. */
    function leave() {
      return save().then(function (ok) {
        if (ok || !dirty || window.confirm('Dina senaste ändringar är inte sparade. Lämna anteckningen ändå?')) {
          if (conflict) { theirs(); }
          dirty = false;
          clearTimeout(timer);
          return true;
        }
        return false;
      });
    }
    function open(id, show) {
      if (id === openId) { root.classList.toggle('is-open', !!show && !!id); setUrl(); return Promise.resolve(true); }
      return leave().then(function (ok) {
        if (!ok) { return false; }
        openId = row(id) ? id : 0;
        root.classList.toggle('is-open', !!show && !!openId);
        status('');
        fill();
        renderRows();
        setUrl();
        return true;
      });
    }
    function changed() {
      dirty = true;
      seq++;
      if (conflict) { return; }
      status('Skriver…');
      clearTimeout(timer);
      timer = setTimeout(save, 600);
    }
    function fields(n) {
      var out = { id: n.id, version: n.version, title: $('h').value, body: bodyText() };
      var start = $('start').value || '00:00';
      var date = $('date').value || n.event_date;
      if (date !== n.event_date || start !== n.event_start || $('end').value !== n.event_end_time) { // annars står en sluttid på en annan dag kvar
        out.event_at = date + ' ' + start + ':00';
        out.event_end = $('end').value ? date + ' ' + $('end').value + ':00' : '';
      }
      return out;
    }
    /* Ger true när allt är sparat. force = Spara ändå: bygger på den andras version, som läggs i historiken. */
    function save(force) {
      force = force === true;
      clearTimeout(timer);
      if (inflight) { return inflight.then(function () { return save(force); }); }
      var n = cur();
      if (!n || !dirty) { return Promise.resolve(true); }
      if (conflict && !force) { return Promise.resolve(false); }
      var at = seq;
      var data = fields(n);
      if (force) { data.version = conflict.version; data.keep = 1; }
      status('Sparar…');
      inflight = post('notes.update', data, data.body.length < 20000).then(function (res) {
        conflict = null;
        failed = false;
        put(res.row);
        if (!data.event_at && openId === n.id) { // en kollegas nya tid ska synas här, annars skickar nästa sparning tillbaka den gamla
          var was = times(n);
          var now = times(res.row);
          Object.keys(was).forEach(function (k) { if ($(k).value === was[k]) { $(k).value = now[k]; } });
        }
        dirty = seq !== at;
        status('Sparad');
        return true;
      }, function (err) {
        if (err.data && err.data.conflict) {
          conflict = err.data.row;
          status('Inte sparad', true);
          if (conflict.deleted_at) { // slängd av en kollega: texten visas för kopiering, sedan syns Återställ
            lost();
            theirs();
          } else { showConflict(); }
        } else {
          failed = true;
          status(err.message, true);
        }
        if (!root.isConnected && dirty) { lost(); }
        return false;
      }).then(function (ok) {
        inflight = null;
        if (openId === n.id) { fillMeta(); }
        render();
        return ok && dirty ? save() : ok;
      });
      return inflight;
    }

    /* Sidan byttes medan sparningen väntade på svar och den gick inte, eller så har en kollega slängt anteckningen. Ruta i stället för alert: där går texten inte att markera i mobilen. */
    function lost() {
      dirty = false;
      var text = h('textarea', { className: 'nt-lost', readOnly: true, rows: 10, value: $('h').value + '\n\n' + plain(bodyText()), 'aria-label': 'Texten som inte sparades' });
      var box = h('dialog', { className: 'nt-dialog', 'aria-label': 'Anteckningen sparades inte' },
        h('h2', { textContent: 'Anteckningen sparades inte' }),
        h('p', { textContent: conflict && conflict.deleted_at ? 'Någon har flyttat den till papperskorgen. Kopiera din text innan du stänger. Sedan kan du återställa anteckningen och klistra in den.' : conflict ? 'Någon annan hann ändra den. Kopiera din text innan du stänger.' : 'Servern svarade inte som den skulle. Kopiera din text innan du stänger.' }),
        text,
        h('div', { className: 'nt-dialog-foot' }, h('button', { type: 'button', className: 'nt-btn', textContent: 'Stäng', on: function () { box.close(); } })));
      box.addEventListener('close', function () { box.remove(); });
      document.body.append(box);
      box.showModal();
      text.select();
    }

    /* ---- Någon annan hann före ---- */
    function diffLines(a, b) {
      a = a.split('\n');
      b = b.split('\n');
      if (a.length * b.length > 1e6) { // shortcut: mycket långa texter jämförs inte rad för rad, byt till en Myers-diff om det behövs
        return a.map(function (l) { return ['-', l]; }).concat(b.map(function (l) { return ['+', l]; }));
      }
      var t = a.concat('').map(function () { return new Uint32Array(b.length + 1); });
      var i, j;
      for (i = a.length - 1; i >= 0; i--) {
        for (j = b.length - 1; j >= 0; j--) { t[i][j] = a[i] === b[j] ? t[i + 1][j + 1] + 1 : Math.max(t[i + 1][j], t[i][j + 1]); }
      }
      var out = [];
      for (i = 0, j = 0; i < a.length || j < b.length;) {
        if (i < a.length && j < b.length && a[i] === b[j]) { out.push([' ', a[i]]); i++; j++; }
        else if (j >= b.length || (i < a.length && t[i + 1][j] >= t[i][j + 1])) { out.push(['-', a[i++]]); }
        else { out.push(['+', b[j++]]); }
      }
      return out;
    }
    function diffView(from, to, fromName, toName) {
      from = plain(from);
      to = plain(to);
      return [h('p', { className: 'nt-diff-key' }, h('span', { className: 'is-del', textContent: '− ' + fromName }), h('span', { className: 'is-add', textContent: '+ ' + toName }))]
        .concat(diffLines(from, to).map(function (d) {
          return h('div', { className: d[0] === '+' ? 'is-add' : d[0] === '-' ? 'is-del' : '', textContent: (d[0] === '-' ? '−' : d[0]) + ' ' + d[1] });
        }));
    }
    function showConflict() {
      var who = conflict.updated_by_name;
      $('conflict-text').textContent = (!who ? 'Någon ändrade anteckningen' : who === seed.me ? 'Du ändrade anteckningen i ett annat fönster' : who + ' ändrade anteckningen') + ' kl. ' + conflict.updated_time + ' medan du skrev. Din text är inte sparad än.';
      $('diff').hidden = true;
      $('diff-btn').setAttribute('aria-expanded', 'false');
      $('conflict').hidden = false;
      $('conflict').scrollIntoView({ block: 'nearest' });
    }

    /* ---- Åtgärder ---- */
    function fail(err) { status(err.message, true); if (!openId) { toast(err.message); } }
    /* En i taget: change(n) räknas på förra svaret, och svaren kommer i rätt ordning. */
    function meta(change) {
      var id = openId;
      metaJob = metaJob.then(function () { return post('notes.meta', Object.assign({ id: id }, change(row(id)))); }).then(function (res) {
        var n = row(id);
        // Bara fälten som ändrades: versionen ska vara den som texten i rutan bygger på.
        [n, conflict].forEach(function (x) {
          if (x && x.id === id) { x.pinned = res.row.pinned; x.tags = res.row.tags; x.section = res.row.section; x.private = res.row.private; x.mentions_me = res.row.mentions_me; }
        });
        if (openId === id) { fillMeta(); }
        render();
      }).catch(function (err) { fail(err); fillMeta(); });
    }
    function toast(text, fn) {
      undo = fn || null;
      $('toast-text').textContent = text;
      $('toast-undo').hidden = !fn;
      $('toast').hidden = false;
      clearTimeout(toastTimer);
      toastTimer = setTimeout(function () { $('toast').hidden = true; }, 8000);
    }
    function restore(id) {
      return post('notes.restore', { id: id }).then(function (res) {
        put(res.row);
        if (view === 'trash') { view = 'all'; }
        $('toast').hidden = true;
        if (openId === id) { fill(); }
        render();
        return open(id, true);
      }).catch(fail);
    }
    function photoRow(res) {
      var n = row(res.row.id);
      if (n) { n.photos = res.row.photos; n.updated_label = res.row.updated_label; n.updated_by_name = res.row.updated_by_name; }
      if (conflict && conflict.id === res.row.id) { conflict.photos = res.row.photos; }
      status(conflict || failed ? 'Inte sparad' : dirty ? 'Skriver…' : 'Sparad', conflict || failed);
      if (openId === res.row.id) { fillMeta(); }
      renderRows();
    }
    function dropPhoto(p) {
      if (window.confirm('Ta bort bilden?')) { post('notes.photo_delete', { id: openId, photo: p.id }).then(photoRow).catch(fail); }
    }
    function putSection(s) {
      var i = sections.findIndex(function (x) { return x.id === s.id; });
      if (i >= 0) { sections[i] = s; } else { sections.push(s); }
    }
    function archive(id, on) {
      post('notes.section_archive', { section: id, archive: on ? 1 : 0 }).then(function (res) {
        putSection(res.row);
        view = on ? 'all' : 'sec:' + id;
        render();
        fillMeta();
        toast(on ? 'Avsnittet är arkiverat. Anteckningarna finns kvar under Alla.' : 'Avsnittet är tillbaka.', on ? function () { archive(id, false); } : null);
      }).catch(fail);
    }
    function sectionDialog(id) {
      $('sec-dialog').dataset.id = id;
      $('sec-dialog-h').textContent = id ? 'Byt namn på avsnittet' : 'Nytt avsnitt';
      $('sec-name').value = id ? section(id).name : '';
      $('sec-err').textContent = '';
      $('sec-dialog').showModal();
    }
    function historyOpen() {
      leaveClean(function () {
        var id = openId;
        $('hist-list').replaceChildren(h('p', { className: 'nt-empty', textContent: 'Hämtar…' }));
        $('hist-view').replaceChildren();
        $('hist-err').textContent = '';
        $('hist-restore').disabled = true;
        $('hist-dialog').showModal();
        get({ intent: 'history', id: id }).then(function (res) {
          if (!res.versions.length) {
            $('hist-list').replaceChildren(h('p', { className: 'nt-empty', textContent: 'Inga tidigare versioner än. De sparas av sig själva när anteckningen ändras.' }));
            return;
          }
          $('hist-list').replaceChildren.apply($('hist-list'), res.versions.map(function (v) {
            return h('button', { type: 'button', className: 'nt-view', on: function (ev) {
              [].forEach.call($('hist-list').children, function (b) { b.classList.toggle('is-on', b === ev.currentTarget); });
              $('hist-view').replaceChildren.apply($('hist-view'), [h('h3', { textContent: v.title || 'Utan titel' })].concat(diffView(v.body, row(id).body, 'Bara i den här versionen', 'Tillagt sedan dess')));
              $('hist-restore').disabled = false;
              $('hist-restore').dataset.version = v.version;
            } }, h('span', { textContent: v.at || 'Tidigare' }), h('i', { textContent: v.by }));
          }));
          $('hist-list').firstElementChild.click();
        }).catch(function (err) { $('hist-list').replaceChildren(); $('hist-err').textContent = err.message; });
      });
    }
    function leaveClean(fn) { save().then(function (ok) { if (ok) { fn(); } }); }
    function refresh() {
      if (dirty || inflight || conflict || Date.now() - fetchedAt < 15000) { return; }
      fetchedAt = Date.now();
      var at = seq;
      get({ intent: 'list' }).then(function (res) {
        if (dirty || inflight || seq !== at) { return; }
        var before = cur();
        notes = res.notes;
        sections = res.sections;
        var now = cur();
        if (before && (!now || now.version !== before.version || now.deleted_at !== before.deleted_at)) {
          if (!now) { openId = 0; root.classList.remove('is-open'); setUrl(); } // annars står mobilen kvar i en tom anteckning utan «Lista»
          fill();
          if (now) { status((now.updated_by_name || 'Någon') + ' har ändrat. Du ser den senaste versionen.'); }
        } else { fillMeta(); }
        render();
      }).catch(function () { /* nästa gång fliken visas försöker vi igen */ });
    }

    /* ---- Kopplingar ---- */
    function link(kind, target) {
      var id = openId;
      return post('notes.link', { id: id, kind: kind, target: target }).then(function (res) {
        [row(id), conflict].forEach(function (x) {
          if (x && x.id === id) { ['contact', 'booking', 'thread', 'deal'].forEach(function (k) { x[k + '_href'] = res.row[k + '_href']; x[k + '_name'] = res.row[k + '_name']; }); }
        });
        if (openId === id) { fillMeta(); }
        renderRows();
      });
    }
    function linkKind(kind) {
      linkOn = kind;
      $('kinds').replaceChildren.apply($('kinds'), Object.keys(kinds).map(function (k) {
        return h('button', { type: 'button', textContent: kinds[k], 'aria-pressed': k === kind ? 'true' : 'false', on: function () { linkKind(k); } });
      }));
      $('link-q').placeholder = { contact: 'Sök namn, adress eller e-post', booking: 'Sök kund eller adress', thread: 'Sök ämne eller e-post', deal: 'Sök affärens namn' }[kind];
      linkFind();
      $('link-q').focus();
    }
    function linkFind() {
      var gen = ++linkGen;
      var q = $('link-q').value.trim();
      $('link-err').textContent = '';
      clearTimeout(linkTimer);
      if (q.length < 2) { $('hits').replaceChildren(h('p', { className: 'nt-empty', textContent: 'Skriv minst två tecken.' })); return; }
      linkTimer = setTimeout(function () {
        get({ intent: 'targets', kind: linkOn, q: q }).then(function (res) {
          if (gen !== linkGen) { return; }
          $('hits').replaceChildren.apply($('hits'), res.hits.length ? res.hits.map(function (t) {
            return h('button', { type: 'button', className: 'nt-hit', on: function () {
              link(linkOn, t.id).then(function () { $('link-dialog').close(); }, function (err) { $('link-err').textContent = err.message; });
            } }, h('b', { textContent: t.name }), h('span', { textContent: t.sub }));
          }) : [h('p', { className: 'nt-empty', textContent: 'Inga träffar.' })]);
        }, function (err) { if (gen === linkGen) { $('link-err').textContent = err.message; } });
      }, 220);
    }

    /* ---- Nämna en kollega ---- */
    function atQuery() {
      var sel = window.getSelection();
      var n = sel.anchorNode;
      if (!sel.isCollapsed || !n || n.nodeType !== 3 || !lineAt()) { return null; }
      var m = /(?:^|[\s(])@([^@\n]{0,40})$/.exec(n.data.slice(0, sel.anchorOffset));
      return m ? { node: n, from: sel.anchorOffset - m[1].length - 1, to: sel.anchorOffset, q: m[1].replace(/\u00a0/g, ' ').toLowerCase() } : null;
    }
    function atHide() { $('at').hidden = true; at = null; }
    function atShow() {
      var q = atQuery();
      var list = q ? people.filter(function (p) { var name = p.name.toLowerCase(); return name.indexOf(q.q) === 0 || (q.q && name.indexOf(' ' + q.q) !== -1); }).slice(0, 6) : [];
      if (!list.length) {
        // «@Anna Ek » skrivet för hand: namnet är klart, så det räknas som ett val.
        var done = q && /\s$/.test(q.q) ? people.find(function (p) { return p.name.toLowerCase() === q.q.trim(); }) : null;
        atHide();
        if (done && !cur().private) { mention(done); }
        return;
      }
      at = { q: q, list: list, sel: 0 };
      $('at').replaceChildren.apply($('at'), cur().private ? [h('p', { textContent: 'En privat anteckning kan inte nämna någon annan.' })] : list.map(function (p, i) {
        return h('button', { type: 'button', role: 'option', textContent: p.name, 'aria-selected': i ? 'false' : 'true', on: function () { atPick(p); } });
      }));
      if (cur().private) { at = null; }
      var r = window.getSelection().getRangeAt(0).getBoundingClientRect();
      var box = $('at').parentElement.getBoundingClientRect();
      $('at').hidden = false;
      $('at').style.top = r.bottom - box.top + 6 + 'px';
      $('at').style.left = Math.max(0, Math.min(r.left - box.left, box.width - $('at').offsetWidth)) + 'px';
    }
    function atPick(p) {
      var q = at.q;
      q.node.replaceData(q.from, q.to - q.from, '@' + p.name + '\u00a0');
      window.getSelection().collapse(q.node, q.from + p.name.length + 2);
      atHide();
      changed();
      mention(p);
    }
    function mention(p) {
      var id = openId;
      save().then(function (ok) {
        if (!ok) { return null; }
        return post('notes.mention', { id: id, person: p.id }).then(function (res) { if (res.row.notified) { toast(p.name + ' har fått en notis.'); } });
      }).catch(fail);
    }

    /* ---- Händelser ---- */
    $('new').addEventListener('click', function () {
      leave().then(function (ok) {
        if (!ok) { return; }
        post('notes.create', view.slice(0, 4) === 'sec:' ? { section: view.slice(4) } : view === 'private' ? { private: 1 } : {}).then(function (res) {
          put(res.row);
          if (!inView(res.row, view)) { view = 'all'; }
          $('q').value = '';
          return open(res.row.id, true).then(function () { render(); $('h').focus(); });
        }).catch(fail);
      });
    });
    $('back').addEventListener('click', function () { save(); root.classList.remove('is-open'); setUrl(); });
    $('delete').addEventListener('click', function () {
      var id = openId;
      leave().then(function (ok) {
        if (!ok) { return; }
        post('notes.delete', { id: id }).then(function () {
          row(id).deleted_at = day(0);
          open(0);
          render();
          toast('Anteckningen ligger i papperskorgen.', function () { restore(id); });
        }).catch(fail);
      });
    });
    $('restore').addEventListener('click', function () { restore(openId); });
    $('toast-undo').addEventListener('click', function () { $('toast').hidden = true; if (undo) { undo(); } });
    $('pin').addEventListener('click', function () { meta(function (n) { return { pinned: n.pinned ? 0 : 1 }; }); });
    $('section').addEventListener('change', function () { var to = $('section').value; meta(function () { return { section: to }; }); });
    function addTag() {
      var t = $('tag-in').value.trim();
      $('tag-in').value = '';
      if (t) { meta(function () { return { tag_add: t }; }); }
    }
    $('tag-in').addEventListener('keydown', function (ev) {
      if ((ev.key === 'Enter' || ev.key === ',') && !ev.isComposing) { ev.preventDefault(); addTag(); }
    });
    $('tag-in').addEventListener('change', addTag);
    ['h', 'date', 'start', 'end'].forEach(function (k) { $(k).addEventListener('input', changed); });
    $('h').addEventListener('keydown', function (ev) { if (ev.key === 'Enter' && !ev.isComposing) { ev.preventDefault(); $('body').focus(); } });
    $('body').addEventListener('beforeinput', function (ev) { // bara fetstil finns, annat skulle försvinna vid sparning
      if (/^format/.test(ev.inputType) && (ev.inputType !== 'formatBold' || (lineAt() && lineAt().classList.contains('is-head')))) { ev.preventDefault(); }
    });
    $('body').addEventListener('input', function (ev) {
      if (!ev.isComposing) { tidyBody(); }
      if (ev.inputType === 'insertParagraph' && lineAt()) { // den nya raden ärver klassen: en ny rad är aldrig avbockad eller rubrik
        var li = lineAt();
        var prev = li.previousElementSibling;
        (prev && !prev.textContent ? prev : li).classList.remove('is-done', 'is-head');
      }
      changed();
      atShow();
      tools();
    });
    $('body').addEventListener('click', function (ev) {
      var li = ev.target.closest('li.is-check');
      if (li && $('body').isContentEditable && ev.clientX - li.getBoundingClientRect().left < parseFloat(getComputedStyle(li).paddingLeft)) { tick(li); }
    });
    $('body').addEventListener('blur', atHide);
    ['at', 'tools'].forEach(function (k) { $(k).addEventListener('mousedown', function (ev) { ev.preventDefault(); }); }); // markeringen i texten ska stå kvar
    $('tools').querySelectorAll('[data-kind]').forEach(function (b) {
      b.addEventListener('click', function () {
        var rows = lines();
        var kind = b.dataset.kind;
        setKind(rows, kind && rows.every(function (li) { return li.classList.contains(kind); }) ? '' : kind);
      });
    });
    $('bold').addEventListener('click', function () {
      if (!lineAt()) { $('body').focus(); }
      document.execCommand('styleWithCSS', false, false);
      document.execCommand('bold');
      tools();
    });
    $('task').addEventListener('click', function () {
      var li = lineAt();
      if (!li) { return; }
      $('task').disabled = true;
      post('notes.task', { id: openId, text: li.textContent }).then(function () { toast('Uppgiften ligger i Att göra idag.'); }).catch(fail).then(function () { $('task').disabled = false; });
    });
    document.addEventListener('selectionchange', function () {
      if (gone()) { return; }
      if (!$('at').hidden) { // markören har lämnat @-ordet: annars nämner nästa Enter någon av misstag
        var q = atQuery();
        if (!q || (at && (q.node !== at.q.node || q.from !== at.q.from || q.to !== at.q.to))) { atHide(); }
      }
      tools();
    }, { signal: off.signal });
    $('share').addEventListener('click', function () { meta(function (n) { return { private: n.private ? 0 : 1 }; }); });
    $('link-btn').addEventListener('click', function () {
      $('link-q').value = '';
      $('link-dialog').showModal();
      linkKind(Object.keys(kinds)[0]);
    });
    $('link-q').addEventListener('input', linkFind);
    $('link-close').addEventListener('click', function () { $('link-dialog').close(); });
    $('body').addEventListener('keydown', function (ev) {
      if (at && !ev.isComposing) {
        if (ev.key === 'Escape') { atHide(); return; }
        if (ev.key === 'Enter' || ev.key === 'Tab') { ev.preventDefault(); atPick(at.list[at.sel]); return; }
        if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
          ev.preventDefault();
          at.sel = (at.sel + (ev.key === 'ArrowDown' ? 1 : at.list.length - 1)) % at.list.length;
          [].forEach.call($('at').children, function (b, i) { b.setAttribute('aria-selected', i === at.sel ? 'true' : 'false'); });
          return;
        }
      }
      var li = lineAt();
      if (ev.key === 'Backspace' && li && li.className && window.getSelection().isCollapsed) { // först på raden: kryssrutan eller rubriken försvinner före texten
        var r = window.getSelection().getRangeAt(0).cloneRange();
        r.setStart(li, 0);
        if (!r.toString()) { ev.preventDefault(); setKind([li], ''); }
        return;
      }
      if (ev.key !== 'Enter' || ev.isComposing) { return; }
      if ((ev.ctrlKey || ev.metaKey) && li && li.classList.contains('is-check')) { ev.preventDefault(); tick(li); return; }
      if (li && li.className && !li.textContent) { ev.preventDefault(); setKind([li], ''); return; } // Enter på en tom kryssruta avslutar listan
      // Tom rad: annars lämnar webbläsaren listan. Shift+Enter: annars blir det en <br> som bodyText inte ser.
      if (ev.shiftKey || !li || !li.textContent) { ev.preventDefault(); insertLines(['', '']); }
    });
    $('body').addEventListener('paste', function (ev) {
      ev.preventDefault();
      insertLines(ev.clipboardData.getData('text/plain').replace(/\r\n?/g, '\n').replace(/\n$/, '').split('\n'));
    });
    $('body').addEventListener('drop', function (ev) { ev.preventDefault(); }); // bara ren text får komma in, via inklistring
    $('diff-btn').addEventListener('click', function () {
      var on = $('diff').hidden;
      $('diff').hidden = !on;
      $('diff-btn').setAttribute('aria-expanded', on ? 'true' : 'false');
      if (on) {
        var who = conflict.updated_by_name || 'Den sparade';
        $('diff').replaceChildren.apply($('diff'), diffView(conflict.title + '\n' + conflict.body, $('h').value + '\n' + bodyText(), who, 'Din text'));
      }
    });
    $('force').addEventListener('click', function () { dirty = true; save(true); });
    $('theirs').addEventListener('click', function () {
      theirs();
      status('');
      render();
    });
    $('photo-btn').addEventListener('click', function () { $('file').click(); });
    $('file').addEventListener('change', function () {
      var f = $('file').files[0];
      $('file').value = '';
      if (f) { status('Laddar upp bilden…'); post('notes.photo', { id: openId, photo: f }).then(photoRow).catch(fail); }
    });
    $('history').addEventListener('click', historyOpen);
    $('hist-close').addEventListener('click', function () { $('hist-dialog').close(); });
    $('hist-restore').addEventListener('click', function () {
      post('notes.version_restore', { id: openId, version: $('hist-restore').dataset.version }).then(function (res) {
        put(res.row);
        fill();
        render();
        status('Versionen är återställd');
        $('hist-dialog').close();
      }).catch(function (err) { $('hist-err').textContent = err.message; });
    });
    $('sec-new').addEventListener('click', function () { sectionDialog(''); });
    $('sec-rename').addEventListener('click', function () { sectionDialog(view.slice(4)); });
    $('sec-archive').addEventListener('click', function () { archive(view.slice(4), true); });
    $('sec-cancel').addEventListener('click', function () { $('sec-dialog').close(); });
    $('sec-form').addEventListener('submit', function (ev) {
      ev.preventDefault();
      post('notes.section_save', { section: $('sec-dialog').dataset.id, name: $('sec-name').value }).then(function (res) {
        putSection(res.row);
        $('sec-dialog').close();
        fillMeta();
        setView('sec:' + res.row.id);
      }).catch(function (err) { $('sec-err').textContent = err.message; });
    });
    function gone() { if (!root.isConnected) { off.abort(); return true; } return false; }
    document.addEventListener('visibilitychange', function () {
      if (gone()) { return; }
      if (document.hidden) { save(); } else { refresh(); }
    }, { signal: off.signal });
    function stay() { return !gone() && dirty && !!(conflict || failed); }
    function mayLeave() {
      if (!window.confirm('Dina senaste ändringar är inte sparade. Lämna sidan ändå?')) { return false; }
      dirty = false;
      return true;
    }
    // Skalet byter sida utan beforeunload. Fångstfasen på window körs före skalets lyssnare på document.
    window.addEventListener('click', function (ev) {
      if (!stay() || ev.button || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) { return; }
      var a = ev.target.closest && ev.target.closest('a[href]');
      if (!a || (a.target && a.target !== '_self') || a.hasAttribute('download') || /^(#|mailto:|tel:|sms:|javascript:)/i.test(a.getAttribute('href'))) { return; }
      if (mayLeave()) { return; }
      ev.preventDefault();
      ev.stopImmediatePropagation();
    }, { capture: true, signal: off.signal });
    // Tillbaka: anropas av dirty-guard.js och inkorg-page.js. En egen lyssnare här skulle köras efter skalets.
    window.flowStay = function (ev) {
      if (!stay() || mayLeave()) { return false; }
      ev.stopImmediatePropagation();
      history.pushState({ flowShell: 1 }, '', ACTION + '?p=notes&id=' + openId); // adressen har redan bytts
      setUrl();
      return true;
    };
    window.addEventListener('beforeunload', function (ev) {
      if (!gone() && dirty) { save(); ev.preventDefault(); }
    }, { signal: off.signal });

    function search() { window.FlowSearch.attach($('q'), { minLen: 1, debounce: 180, url: false, onLocal: renderRows }); }
    if (window.FlowSearch) { search(); } else { $('q').addEventListener('input', renderRows); }

    render();
    var first = seed.openId && row(seed.openId) ? seed.openId : 0;
    var newest = notes.filter(function (n) { return !n.deleted_at; }).sort(function (a, b) { return b.pinned - a.pinned || b.event_at.localeCompare(a.event_at); })[0];
    if (first && row(first).deleted_at) { view = 'trash'; render(); }
    open(first || (newest ? newest.id : 0), !!first);
    if (seed.openId && !first) { toast('Anteckningen finns inte, eller så är den privat.'); }
  }

  window.flowNotesMount = mount;
  mount();
})();
