(function () {
  function bind() {
    if (window.__flowKontaktSkapaBound) {
      return;
    }
    window.__flowKontaktSkapaBound = 1;

    function target(ev) {
      var t = ev && ev.target;
      if (t && t.nodeType === 3) {
        t = t.parentNode;
      }
      return (t && t.closest) ? t : null;
    }

    function ctxFrom(node) {
      var dialog = node && node.closest ? node.closest('[data-kontakt-skapa]') : null;
      if (!dialog) {
        dialog = document.querySelector('[data-kontakt-skapa]');
      }
      if (!dialog) {
        return null;
      }
      return {
        dialog: dialog,
        form: dialog.querySelector('[data-js="kontakt-skapa-form"]'),
        blob: dialog.querySelector('[data-js="kontakt-blob"]'),
        note: dialog.querySelector('[data-js="kontakt-uncertain"]'),
        err: dialog.querySelector('[data-js="kontakt-error"]'),
        back: dialog.getAttribute('data-return') || 'kontakter'
      };
    }

    function show(el, text) {
      if (!el) {
        return;
      }
      el.hidden = text === '';
      el.textContent = text;
    }

    function fillDialog(ctx, row) {
      if (!row || !ctx || !ctx.form) {
        return;
      }
      var map = {
        owner_name_1: row.name || '',
        owner_name_2: row.name2 || '',
        owner_pnr_1: row.owner_pnr_1 || '',
        owner_pnr_2: row.owner_pnr_2 || '',
        phone: row.phone || '',
        phone2: row.phone2 || '',
        email: row.email || '',
        email2: row.email2 || '',
        email3: row.email3 || '',
        street: row.street || '',
        postal_code: row.postal_code || '',
        city: row.city || '',
        fastighetsbeteckning: row.fastighetsbeteckning || '',
        ovrigt: row.ovrigt || ''
      };
      Object.keys(map).forEach(function (key) {
        // Ifyllda fält rörs inte (program 09 steg 10). Läs av fyller bara tomma.
        var input = ctx.form.querySelector('[name="' + key + '"]');
        if (input && input.value === '') {
          input.value = map[key];
        }
      });
      var lines = Array.isArray(row.uncertain) ? row.uncertain : [];
      show(ctx.note, lines.join(' '));
    }

    function setField(root, name, value) {
      var input = root.querySelector('[name="' + name + '"]');
      if (input && value != null) {
        input.value = value;
      }
    }

    function applyFill(ctx, fill) {
      if (!fill || !ctx) {
        return;
      }
      if (ctx.back === 'booking') {
        var booking = document.getElementById('booking-form');
        if (!booking) {
          return;
        }
        setField(booking, 'contact_id', fill.contact_id || '');
        setField(booking, 'customer', fill.customer || '');
        setField(booking, 'email', fill.email || '');
        setField(booking, 'phone', fill.phone || '');
        setField(booking, 'address', fill.address || '');
        setField(booking, 'city', fill.city || '');
        setField(booking, 'postal_code', fill.postal || '');
        return;
      }
      if (ctx.back === 'reminder') {
        var reminder = document.querySelector('[data-js="reminder-create-form"]');
        if (!reminder) {
          return;
        }
        setField(reminder, 'contact_id', fill.contact_id || '');
        setField(reminder, 'customer', fill.customer || '');
        setField(reminder, 'email', fill.email || '');
        setField(reminder, 'phone', fill.phone || '');
        setField(reminder, 'title', fill.address || '');
        setField(reminder, 'address', fill.address || '');
        setField(reminder, 'ort', fill.city || '');
        setField(reminder, 'postal', fill.postal || '');
      }
    }

    function post(ctx, action, extra) {
      var body = new FormData(ctx.form);
      body.set('action', action);
      if (extra) {
        Object.keys(extra).forEach(function (key) {
          body.set(key, extra[key]);
        });
      }
      if (action !== 'kontakter.paste') {
        body.delete('blob');
      }
      return fetch(ctx.form.action, {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          Accept: 'application/json'
        }
      }).then(function (res) {
        return res.json().then(function (data) {
          data = data || {};
          data._status = res.status;
          return data;
        });
      });
    }

    function readBlob(ctx) {
      if (!ctx || !ctx.form) {
        return;
      }
      show(ctx.err, '');
      post(ctx, 'kontakter.paste', { blob: ctx.blob ? ctx.blob.value : '' }).then(function (data) {
        if (!data.ok) {
          show(ctx.err, (data && data.error) ? String(data.error) : 'Texten kunde inte läsas.');
          return;
        }
        fillDialog(ctx, data.row || {});
      }).catch(function () {
        show(ctx.err, 'Texten kunde inte läsas.');
      });
    }

    // Samma e-post finns redan på en kontakt: länk dit och «Spara ändå» skickar om med bekräftelse.
    function showDubblett(ctx, form, holder) {
      ctx.err.textContent = '';
      ctx.err.hidden = false;
      ctx.err.appendChild(document.createTextNode('Det finns redan en kontakt med samma e-post: '));
      var link = document.createElement('a');
      var url = new URL(form.action, window.location.href);
      url.searchParams.set('p', 'kontakter');
      url.searchParams.set('id', holder.id);
      link.href = url.toString();
      link.target = '_blank';
      link.rel = 'noopener';
      link.textContent = holder.name || 'Öppna kontakten';
      ctx.err.appendChild(link);
      var more = holder.more > 0 ? ' (och ' + holder.more + ' till med någon av adresserna)' : '';
      ctx.err.appendChild(document.createTextNode(more + '. Öppna den så hämtas uppgifterna dit och ändringar sparas på den. «Spara ändå» skapar i stället en egen kontakt. '));
      var again = document.createElement('button');
      again.type = 'button';
      again.className = 'btn';
      again.textContent = 'Spara ändå';
      again.addEventListener('click', function () {
        show(ctx.err, '');
        form.setAttribute('data-dubblett-ok', '1');
        form.requestSubmit();
      });
      ctx.err.appendChild(again);
    }

    function openDialog(ev) {
      if (ev && ev.preventDefault) {
        ev.preventDefault();
      }
      var d = document.querySelector('[data-kontakt-skapa]');
      if (!d || !d.showModal || d.open) {
        return;
      }
      var err = d.querySelector('[data-js="kontakt-error"]');
      if (err) {
        err.hidden = true;
        err.textContent = '';
      }
      d.showModal();
    }

    // Gemensam dirty-guard: klick utanför, Esc och Avbryt frågar när något ändrats.
    if (window.flowDirtyGuard) {
      document.querySelectorAll('[data-kontakt-skapa]').forEach(function (d) {
        var c = ctxFrom(d);
        window.flowDirtyGuard.bind(d, {
          form: c && c.form,
          close: function () {
            if (d.close) {
              d.close();
            }
            if (c && c.form) {
              c.form.reset();
            }
          }
        });
      });
    }

    document.addEventListener('click', function (ev) {
      var t = target(ev);
      if (!t) {
        return;
      }
      if (t.closest('[data-js="kontakt-open"]')) {
        openDialog(ev);
        return;
      }
      var read = t.closest('[data-js="kontakt-read"]');
      if (read) {
        readBlob(ctxFrom(read));
        return;
      }
      var closeBtn = t.closest('[data-js="kontakt-close"]');
      if (closeBtn) {
        var closing = ctxFrom(closeBtn);
        var guard = closing && closing.dialog._flowGuard;
        if (guard) {
          guard.request();
        } else if (closing && closing.dialog.close) {
          closing.dialog.close();
        }
      }
    });

    document.addEventListener('paste', function (ev) {
      var t = target(ev);
      if (!t || t.getAttribute('data-js') !== 'kontakt-blob') {
        return;
      }
      var ctx = ctxFrom(t);
      window.setTimeout(function () {
        readBlob(ctx);
      }, 0);
    });

    document.addEventListener('input', function (ev) {
      var t = target(ev);
      if (!t || t.getAttribute('data-js') !== 'kontakt-blob') {
        return;
      }
      window.clearTimeout(t._flowReadTimer);
      t._flowReadTimer = window.setTimeout(function () {
        readBlob(ctxFrom(t));
      }, 400);
    });

    document.addEventListener('submit', function (ev) {
      var form = ev.target;
      if (!form || !form.getAttribute || form.getAttribute('data-js') !== 'kontakt-skapa-form') {
        return;
      }
      ev.preventDefault();
      if (form.getAttribute('data-flow-busy') === '1') {
        return;
      }
      var ctx = ctxFrom(form);
      if (!ctx) {
        return;
      }
      form.setAttribute('data-flow-busy', '1');
      show(ctx.err, '');
      var confirmed = form.getAttribute('data-dubblett-ok') === '1';
      form.removeAttribute('data-dubblett-ok');
      post(ctx, 'kontakter.checked', { dubblett_ok: confirmed ? '1' : '0' }).then(function (data) {
        form.removeAttribute('data-flow-busy');
        if (!data.ok) {
          show(ctx.err, (data && data.error) ? String(data.error) : 'Kontakten kunde inte sparas.');
          return;
        }
        var row = data.row || {};
        if (row.dubblett) {
          showDubblett(ctx, form, row.dubblett);
          return;
        }
        var fill = row.fill || null;
        if (ctx.back === 'kontakter' && fill && fill.contact_id) {
          var url = new URL(window.location.href);
          url.searchParams.set('p', 'kontakter');
          url.searchParams.set('id', fill.contact_id);
          window.location.assign(url.toString());
          return;
        }
        applyFill(ctx, fill);
        ctx.dialog.close();
      }).catch(function () {
        form.removeAttribute('data-flow-busy');
        show(ctx.err, 'Kontakten kunde inte sparas.');
      });
    });
  }

  window.flowKontaktSkapaBind = bind;
  bind();
})();
