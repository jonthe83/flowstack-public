/* Gemensam dirty-guard för formulärdialoger (<dialog> + formulär).
   window.flowDirtyGuard.bind(dialog, { form, close, closeButtons })
   - tar en ögonblicksbild av fälten när dialogen öppnas (efter förifyllning)
   - klick utanför, Esc och Avbryt frågar «Kasta ändringarna?» när något ändrats
   - oförändrat formulär stängs direkt, som förut
   Bokningsbladet har egen guard med Spara och rörs inte. */
(function () {
  if (window.flowDirtyGuard) {
    return;
  }

  function serialize(form) {
    var parts = [];
    for (var i = 0; i < form.elements.length; i++) {
      var el = form.elements[i];
      var type = (el.type || '').toLowerCase();
      if (!el.name || type === 'submit' || type === 'button' || type === 'reset' || type === 'file') {
        continue;
      }
      if (type === 'radio' || type === 'checkbox') {
        parts.push(el.name + '=' + el.value + ':' + (el.checked ? '1' : '0'));
      } else {
        parts.push(el.name + '=' + el.value);
      }
    }
    return parts.join('\u0001');
  }

  var seq = 0;

  function bind(dialog, opts) {
    if (!dialog || dialog._flowGuard) {
      return dialog ? dialog._flowGuard : null;
    }
    opts = opts || {};
    var form = opts.form || dialog.querySelector('form');
    if (!form) {
      return null;
    }
    var uid = 'dg' + (++seq);
    var snap = serialize(form);
    var touched = false;
    var overlay = null;
    var shownAt = 0;
    var autofillTimer = 0;

    function close() {
      hide();
      if (typeof opts.close === 'function') {
        opts.close();
      } else if (typeof dialog.close === 'function') {
        dialog.close();
      } else {
        dialog.removeAttribute('open');
      }
    }

    function isDirty() {
      return serialize(form) !== snap;
    }

    function hide() {
      if (!overlay || overlay.hidden) {
        return;
      }
      overlay.hidden = true;
      form.inert = false;
      form.removeAttribute('aria-hidden');
    }

    function keepEditing() {
      hide();
      var first = form.querySelector('input:not([type="hidden"]), textarea, select');
      if (first && typeof first.focus === 'function') {
        try {
          first.focus({ preventScroll: true });
        } catch (e) {
          first.focus();
        }
      }
    }

    function build() {
      overlay = document.createElement('div');
      overlay.className = 'dg-overlay';
      overlay.hidden = true;
      overlay.innerHTML = '<div class="dg-card" role="alertdialog" aria-modal="true" aria-labelledby="' + uid + '-t" aria-describedby="' + uid + '-d">'
        + '<p class="dg-title" id="' + uid + '-t">Kasta ändringarna?</p>'
        + '<p class="dg-text" id="' + uid + '-d">Ändringarna är inte sparade.</p>'
        + '<div class="dg-actions">'
        + '<button type="button" class="btn-save dg-btn" data-dg="stay">Fortsätt redigera</button>'
        + '<button type="button" class="btn-danger dg-btn" data-dg="discard">Kasta ändringar</button>'
        + '</div></div>';
      overlay.addEventListener('click', function (event) {
        var btn = event.target.closest ? event.target.closest('[data-dg]') : null;
        event.stopPropagation();
        if (btn && btn.getAttribute('data-dg') === 'discard') {
          event.preventDefault();
          close();
          return;
        }
        // Knappen «Fortsätt redigera» eller klick utanför kortet. Ett svep som öppnade rutan ska inte stänga den igen.
        if (btn || Date.now() - shownAt > 200) {
          event.preventDefault();
          keepEditing();
        }
      });
      overlay.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
          event.preventDefault();
          event.stopPropagation();
          keepEditing();
        }
      });
      dialog.appendChild(overlay);
    }

    function show() {
      if (!overlay) {
        build();
      }
      overlay.hidden = false;
      shownAt = Date.now();
      form.inert = true;
      form.setAttribute('aria-hidden', 'true');
      var stay = overlay.querySelector('[data-dg="stay"]');
      try {
        stay.focus({ preventScroll: true });
      } catch (e) {
        stay.focus();
      }
    }

    // Stängning som användaren ber om (utanför, Esc, Avbryt, kryss).
    function request() {
      if (overlay && !overlay.hidden) {
        keepEditing();
        return;
      }
      if (form._flowBusy || !isDirty()) {
        close();
        return;
      }
      show();
    }

    // Startvärdet tas när dialogen öppnas. Webbläsarens autofyll som landar strax efter
    // (innan användaren rört något) räknas också som startvärde.
    function takeSnapshot() {
      touched = false;
      snap = serialize(form);
      window.clearTimeout(autofillTimer);
      autofillTimer = window.setTimeout(function () {
        if (!touched) {
          snap = serialize(form);
        }
      }, 400);
    }

    ['keydown', 'pointerdown', 'touchstart'].forEach(function (name) {
      dialog.addEventListener(name, function () {
        touched = true;
      }, true);
    });

    dialog.addEventListener('click', function (event) {
      if (event.target !== dialog) {
        return;
      }
      // <dialog> får klicket även på sin egen padding; bara utanför kortet räknas som backdrop.
      var r = dialog.getBoundingClientRect();
      if (event.clientX < r.left || event.clientX > r.right || event.clientY < r.top || event.clientY > r.bottom) {
        request();
      }
    });
    dialog.addEventListener('cancel', function (event) {
      event.preventDefault();
      request();
    });
    dialog.addEventListener('close', hide);
    if (opts.closeButtons) {
      dialog.querySelectorAll(opts.closeButtons).forEach(function (btn) {
        btn.addEventListener('click', function (event) {
          event.preventDefault();
          event.stopPropagation();
          request();
        });
      });
    }

    var wasOpen = dialog.open;
    new MutationObserver(function () {
      if (dialog.open && !wasOpen) {
        takeSnapshot();
      } else if (!dialog.open) {
        hide();
      }
      wasOpen = dialog.open;
    }).observe(dialog, { attributes: true, attributeFilter: ['open'] });
    if (wasOpen) {
      takeSnapshot();
    }

    var api = { request: request, isDirty: isDirty, snapshot: takeSnapshot };
    dialog._flowGuard = api;
    return api;
  }

  // Kundkortets «Skapa ny»-länkar lämnar sidan: ett öppet formulär med osparade ändringar frågar först
  // (samma ruta som Avbryt). Efter «Kasta ändringar» stängs formuläret och personen klickar länken igen.
  document.addEventListener('click', function (event) {
    var link = event.target && event.target.closest ? event.target.closest('a[data-kk-create]') : null;
    if (!link) {
      return;
    }
    var open = document.querySelectorAll('dialog[open]');
    for (var i = 0; i < open.length; i++) {
      var g = open[i]._flowGuard;
      if (g && g.isDirty()) {
        event.preventDefault();
        event.stopPropagation();
        g.request();
        return;
      }
    }
  }, true);

  // En sida med osparad text sätter window.flowStay och stoppar själv händelsen. Lyssnaren ligger här för att
  // popstate på window körs i den ordning lyssnarna lades till, och den här filen laddas före skalet.
  window.addEventListener('popstate', function (event) {
    if (window.flowStay) {
      window.flowStay(event);
    }
  });

  window.flowDirtyGuard = { bind: bind };
})();
