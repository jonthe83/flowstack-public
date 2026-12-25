(() => {
  /* Mörkt/ljust läge sitter i layoutens flow_theme_boot_html(), så att sidor
     utan app.js fortfarande kan byta tema. */
  function formPostUrl(form) {
    const attr = form && typeof form.getAttribute === 'function' ? form.getAttribute('action') : '';
    if (attr) {
      return attr;
    }
    return location.href;
  }

  /* Knuff och kalenderdatum ska posta mot filtren som syns nu, inte mot
     åtgärdsadressen från när kortet ritades. Saknas who/tag i adressen
     får den gamla åtgärden inte behålla dem. */
  function reminderPostUrl(form) {
    const raw = formPostUrl(form);
    let url;
    try {
      url = new URL(raw, location.href);
    } catch (e) {
      return raw;
    }
    const here = new URL(location.href);
    ['who', 'tag', 'ws', 'v', 'co', 'q'].forEach((key) => {
      if (here.searchParams.has(key)) {
        url.searchParams.set(key, here.searchParams.get(key) || '');
      } else {
        url.searchParams.delete(key);
      }
    });
    return url.pathname + url.search;
  }

  let reminderFilterPin = null;

  function reminderFilterSnap() {
    const params = new URLSearchParams(location.search);
    return {
      who: [...document.querySelectorAll('.crm-who a.chip')].map((a) => ({
        scope: a.getAttribute('data-scope') || '',
        on: a.classList.contains('is-on'),
      })),
      tags: [...document.querySelectorAll('.crm-tags .tag-chips-mode > a.tag-chip')].map((a) => ({
        text: String(a.textContent || '').replace(/\s+/g, ' ').trim(),
        on: a.classList.contains('is-on'),
      })),
      whoParam: params.has('who') ? params.get('who') : null,
      tagParam: params.has('tag') ? params.get('tag') : null,
      wsParam: params.has('ws') ? params.get('ws') : null,
      vParam: params.has('v') ? params.get('v') : null,
    };
  }

  function stampReminderFormActions() {
    document.querySelectorAll('[data-js="due"], [data-js="snooze"]').forEach((form) => {
      const next = reminderPostUrl(form);
      if (next) {
        form.setAttribute('action', next);
      }
    });
  }

  function pinReminderFilters() {
    reminderFilterPin = reminderFilterSnap();
    stampReminderFormActions();
  }

  function restoreReminderFilters() {
    const pin = reminderFilterPin;
    if (!pin) {
      return;
    }
    document.querySelectorAll('.crm-who a.chip').forEach((a) => {
      const hit = pin.who.find((one) => one.scope === (a.getAttribute('data-scope') || ''));
      if (!hit) {
        return;
      }
      a.classList.toggle('is-on', hit.on);
      if (hit.on) {
        a.setAttribute('aria-current', 'true');
      } else {
        a.removeAttribute('aria-current');
      }
    });
    document.querySelectorAll('.crm-tags .tag-chips-mode > a.tag-chip').forEach((a) => {
      const text = String(a.textContent || '').replace(/\s+/g, ' ').trim();
      const hit = pin.tags.find((one) => one.text === text);
      if (!hit) {
        return;
      }
      a.classList.toggle('is-on', hit.on);
      if (hit.on) {
        a.setAttribute('aria-current', 'true');
      } else {
        a.removeAttribute('aria-current');
      }
    });
    if (!window.history || typeof history.replaceState !== 'function') {
      return;
    }
    const url = new URL(location.href);
    let changed = false;
    [
      ['who', pin.whoParam],
      ['tag', pin.tagParam],
      ['ws', pin.wsParam],
      ['v', pin.vParam],
    ].forEach((pair) => {
      const has = url.searchParams.has(pair[0]) ? url.searchParams.get(pair[0]) : null;
      const want = pair[1] == null ? null : String(pair[1]);
      if (has === want) {
        return;
      }
      changed = true;
      if (want == null) {
        url.searchParams.delete(pair[0]);
      } else {
        url.searchParams.set(pair[0], want);
      }
    });
    if (!changed) {
      return;
    }
    history.replaceState({ flowReminders: true }, '', url.pathname + url.search);
    reminderHistoryUrl = url.pathname + url.search;
  }

  let dueCatcher = null;

  function removeDueCatcher() {
    if (!dueCatcher) {
      return;
    }
    dueCatcher.remove();
    dueCatcher = null;
  }

  function installDueCatcher(form) {
    removeDueCatcher();
    const catcher = document.createElement('div');
    catcher.className = 'due-catcher';
    catcher.setAttribute('data-js', 'due-catcher');
    catcher.setAttribute('aria-hidden', 'true');
    const dismiss = (event) => {
      event.preventDefault();
      event.stopPropagation();
      if (typeof form._flowRevertDue === 'function') {
        form._flowRevertDue();
      }
      removeDueCatcher();
    };
    catcher.addEventListener('pointerdown', dismiss, true);
    catcher.addEventListener('touchstart', dismiss, { capture: true, passive: false });
    document.body.appendChild(catcher);
    dueCatcher = catcher;
  }

  function bindDueForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    const input = form.querySelector('input[name="due_at"]');
    if (!input) {
      return;
    }
    let snapshot = input.value;
    let ignoreChange = false;
    let picking = false;

    function closeDuePicker() {
      try {
        if (typeof input.hidePicker === 'function') {
          input.hidePicker();
        }
      } catch {
        // Native picker close is best-effort.
      }
      try {
        input.blur();
      } catch {
        // ignore
      }
    }
    function revertDue() {
      ignoreChange = true;
      picking = false;
      form._flowPicking = false;
      input.value = snapshot;
      closeDuePicker();
      removeDueCatcher();
      window.clearTimeout(form._flowIgnoreTimer);
      form._flowIgnoreTimer = window.setTimeout(() => {
        ignoreChange = false;
      }, 400);
    }
    form._flowRevertDue = revertDue;
    form._flowCommitDue = (value) => {
      ignoreChange = true;
      picking = false;
      form._flowPicking = false;
      snapshot = value || '';
      input.value = snapshot;
      removeDueCatcher();
      window.clearTimeout(form._flowIgnoreTimer);
      form._flowIgnoreTimer = window.setTimeout(() => {
        ignoreChange = false;
      }, 400);
    };
    function duePostValue() {
      const day = String(input.value || '');
      const row = form.closest('.apple-list .item');
      const full = row ? String(row.getAttribute('data-due-at') || '') : '';
      const clock = full.length >= 16 ? full.slice(11, 16) : '';
      if (/^\d{4}-\d{2}-\d{2}$/.test(day) && clock !== '' && clock !== '00:00') {
        return day + ' ' + clock + ':00';
      }
      return day;
    }
    function armDuePost() {
      const posted = duePostValue();
      if (posted === input.value) {
        return;
      }
      input.removeAttribute('name');
      let hidden = form.querySelector('input[data-js="due-full"]');
      if (!hidden) {
        hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.setAttribute('data-js', 'due-full');
        form.appendChild(hidden);
      }
      hidden.name = 'due_at';
      hidden.value = posted;
    }
    form._flowPicking = false;

    input.addEventListener('cancel', (event) => {
      event.preventDefault();
      revertDue();
    });
    input.addEventListener('change', (event) => {
      if (ignoreChange || !picking) {
        input.value = snapshot;
        event.stopImmediatePropagation();
        return;
      }
      if (input.value === snapshot || input.value === '') {
        input.value = snapshot;
        picking = false;
        form._flowPicking = false;
        removeDueCatcher();
        return;
      }
      picking = false;
      form._flowPicking = false;
      snapshot = input.value;
      removeDueCatcher();
      armDuePost();
      leaveOnDuePick(form);
    });
    function onDueFocusOut() {
      if (!picking) {
        removeDueCatcher();
        return;
      }
      if (input.value === snapshot || input.value === '') {
        revertDue();
        return;
      }
      picking = false;
      form._flowPicking = false;
      snapshot = input.value;
      removeDueCatcher();
      armDuePost();
      leaveOnDuePick(form);
    }
    input.addEventListener('blur', onDueFocusOut);
    input.addEventListener('focusout', onDueFocusOut);
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      if (ignoreChange) {
        input.value = snapshot;
        return;
      }
      if (input.value === snapshot || input.value === '') {
        input.value = snapshot;
        picking = false;
        form._flowPicking = false;
        return;
      }
      picking = false;
      form._flowPicking = false;
      snapshot = input.value;
      removeDueCatcher();
      armDuePost();
      leaveOnDuePick(form);
    });
    const clock = form.querySelector('.due-clock');
    if (!clock) {
      return;
    }
    clock.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      snapshot = input.value;
      picking = true;
      form._flowPicking = true;
      try {
        input.focus({ preventScroll: true });
      } catch {
        input.focus();
      }
      installDueCatcher(form);
      if (typeof input.showPicker === 'function') {
        try {
          input.showPicker();
        } catch {
          // Native picker open is best-effort after focus.
        }
      }
    });
  }

  /* Valt datum lämnar listan som 2h/2d: kortet ligger kvar 2 s, rullar ihop
     och postar reminder.due med hela stämpeln. by är date, inte 2h, så
     tiden inte flyttas två timmar. Tom kö får inte skicka reminder.snooze. */
  function leaveOnDuePick(form) {
    const row = form && form.closest ? form.closest('.apple-list .item') : null;
    if (!row || row._flowSnoozeLeaving) {
      return;
    }
    const input = form.querySelector('.due-input');
    const day = input ? String(input.value || '') : '';
    if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) {
      return;
    }
    const full = String(row.getAttribute('data-due-at') || '');
    const clock = full.length >= 16 ? full.slice(11, 16) : '';
    const stamp = (clock !== '' && clock !== '00:00')
      ? (day + ' ' + clock + ':00')
      : (day + ' 00:00:00');
    if (row._flowSnoozeHold && row._flowSnoozeBy === 'date' && row._flowSnoozeWant === stamp) {
      return;
    }
    pinReminderFilters();
    const continuing = !!(row._flowSnoozeHold && row._flowSnoozeSnap);
    if (!continuing) {
      row._flowSnoozeSteps = [];
      row._flowSnoozeDueRaw = row.getAttribute('data-due-at') || '';
      row._flowSnoozeGen = (row._flowSnoozeGen || 0) + 1;
      const snap = capturePark(row);
      row._flowSnoozeOrig = {
        dueAt: snap.dueAt,
        completedAt: snap.completedAt,
      };
      row._flowSnoozeSnap = snap;
      row._flowSnoozePosted = false;
      row._flowSnoozeSaveStarted = false;
      row._flowSnoozeOk = false;
      row._flowSnoozeWant = '';
      row._flowSnoozeSentTarget = '';
      row._flowSnoozeRelDone = 0;
      rememberSnoozeUndo(row, true);
    } else {
      rememberSnoozeUndo(row, false);
    }
    row._flowSnoozeHold = true;
    row._flowSnoozeBy = 'date';
    row._flowSnoozeSteps = [];
    row._flowSnoozeDueRaw = stamp;
    row._flowSnoozeWant = stamp;
    row.setAttribute('data-due-at', stamp);
    const today = (typeof flowStockholmToday === 'function') ? flowStockholmToday(new Date()) : '';
    const label = (typeof flowSnoozeDueLabel === 'function') ? flowSnoozeDueLabel(stamp, today) : '';
    if (label) {
      paintSnoozeDue(row, {
        due: label,
        due_contact: label,
        due_late: false,
        due_value: stamp.slice(0, 10),
      });
    }
    showSnoozeStatus(row, 'Knuffad ' + (label || stamp.slice(0, 10)));
    row._flowSnoozeForm = form;
    scheduleSnoozeLeave(row);
    ensureSnoozeHoldRow(row);
    const gen = row._flowSnoozeGen || 0;
    const parkedNow = snoozeUndoStore.get(snoozeRowId(row));
    let sentEpoch = parkedNow && parkedNow.guard ? Number(parkedNow.guard.epoch) : 0;
    if (parkedNow && typeof flowSnoozeGuard === 'function') {
      const decision = flowSnoozeGuard(
        parkedNow.guard || { epoch: 0, phase: 'holding', original: parkedNow.dueAt, due: parkedNow.dueAt },
        { type: 'snooze-send', due: stamp }
      );
      if (decision.ignore || decision.post !== 'snooze') {
        return;
      }
      parkedNow.guard = decision;
      sentEpoch = decision.epoch;
    }
    row._flowSnoozeSaveStarted = true;
    if (parkedNow) {
      parkedNow.saveStarted = true;
    }
    postSnoozeTarget(row, stamp, sentEpoch).then((data) => {
      if (data && data.ignored) {
        return data;
      }
      const painted = paintSnoozeSaved(row, data);
      if (painted === false) {
        throw new Error('post');
      }
      restoreReminderFilters();
      return painted;
    }).catch((err) => {
      if (err && err.name === 'AbortError') {
        return;
      }
      failSnoozeSave(row, gen, err);
    });
    restoreReminderFilters();
  }

  document.querySelectorAll('[data-js="due"]').forEach(bindDueForm);

  document.addEventListener('pointerdown', (event) => {
    const target = event.target;
    document.querySelectorAll('[data-js="due"]').forEach((form) => {
      if (!form._flowPicking || typeof form._flowRevertDue !== 'function') {
        return;
      }
      if (form.contains(target)) {
        return;
      }
      form._flowRevertDue();
      const dueInput = form.querySelector('.due-input');
      if (dueInput) {
        try {
          if (typeof dueInput.hidePicker === 'function') {
            dueInput.hidePicker();
          }
        } catch {
          // Native picker close is best-effort.
        }
        try {
          dueInput.blur();
        } catch {
          // ignore
        }
      }
    });
  }, true);

  function growNote(el) {
    if (!el) {
      return;
    }
    if (getComputedStyle(el).display === 'none') {
      el.style.height = 'auto';
      return;
    }
    // Växer med texten: border räknas in så fältet aldrig scrollar inuti.
    el.style.overflowY = 'hidden';
    el.style.height = 'auto';
    const edge = el.offsetHeight - el.clientHeight;
    el.style.height = `${el.scrollHeight + Math.max(0, edge)}px`;
  }

  window.addEventListener('resize', () => {
    document.querySelectorAll('.item.is-open [data-js="grow-note"], dialog[open] [data-js="grow-note"]').forEach((el) => growNote(el));
  });

  function countContactLink(link) {
    const href = String(link.getAttribute('href') || '');
    const field = href.startsWith('mailto:') ? 'mailat' : (href.startsWith('tel:') ? 'ringt' : '');
    if (!field) {
      return;
    }
    const row = link.closest('.apple-list .item');
    if (!row) {
      return;
    }
    const input = row.querySelector('[data-js="tap"] input[name="field"][value="' + field + '"]');
    const form = input ? input.form : null;
    if (!form) {
      return;
    }
    if (typeof form.requestSubmit === 'function') {
      form.requestSubmit();
    } else {
      form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
    }
  }

  document.querySelectorAll('[data-js="tel"], [data-js="mail"]').forEach((link) => {
    if (link._flowBound) {
      return;
    }
    link._flowBound = true;
    link.addEventListener('click', (event) => {
      event.stopPropagation();
      countContactLink(link);
    });
  });

  const CONTACT_SAVE_ERROR = 'Kunde inte spara.';

  /* Telefon blockerar aldrig. Servern normaliserar vid spara. */
  function normalizeReminderPhone(raw) {
    return String(raw || '').trim();
  }

  /* Ovanligt nummer: svenskt eller utländskt med + och rimligt antal siffror ger ingen varning. */
  function reminderPhoneOdd(raw) {
    const s = String(raw || '').trim().replace(/[\s.\-()\/]+/g, '');
    if (s === '') {
      return false;
    }
    return !(/^(\+46|0046|0)\d{7,10}$/.test(s) || /^46\d{7,10}$/.test(s) || /^\+460\d{7,10}$/.test(s) || /^\+\d{8,15}$/.test(s));
  }

  function updateReminderPhoneWarning(input) {
    if (!input) {
      return;
    }
    let note = input.nextElementSibling;
    if (!note || note.getAttribute('data-js') !== 'phone-warning') {
      note = null;
    }
    if (!reminderPhoneOdd(input.value)) {
      if (note) {
        note.hidden = true;
      }
      return;
    }
    if (!note) {
      note = document.createElement('p');
      note.setAttribute('data-js', 'phone-warning');
      note.className = 'contact-hint';
      input.insertAdjacentElement('afterend', note);
    }
    note.textContent = 'Numret ser ovanligt ut';
    note.hidden = false;
  }

  function bindReminderPhoneWarning(input) {
    if (!input || input._flowPhoneWarn) {
      return;
    }
    input._flowPhoneWarn = true;
    input.addEventListener('input', () => updateReminderPhoneWarning(input));
    input.addEventListener('blur', () => updateReminderPhoneWarning(input));
  }

  function setContactError(box, message) {
    if (!box) {
      return;
    }
    if (!message) {
      box.hidden = true;
      box.textContent = '';
      return;
    }
    box.hidden = false;
    box.textContent = message;
  }

  function formatPhoneDisplay(phone) {
    const raw = String(phone || '').trim();
    if (!raw) {
      return '';
    }
    let digits = raw.replace(/\D+/g, '');
    if (digits.indexOf('46') === 0 && digits.length === 11) {
      digits = '0' + digits.slice(2);
    }
    if (digits.length === 10) {
      return digits.slice(0, 3) + ' ' + digits.slice(3, 6) + ' ' + digits.slice(6, 8) + ' ' + digits.slice(8);
    }
    return raw;
  }

  function telHrefFromPhone(phone) {
    const digits = String(phone || '').trim().replace(/[^\d+]/g, '');
    if (!digits) {
      return '#';
    }
    if (digits.indexOf('0046') === 0) {
      return 'tel:+46' + digits.slice(4);
    }
    return 'tel:' + (digits.charAt(0) === '0' ? '+46' + digits.slice(1) : digits);
  }

  function shortEmailDisplay(email) {
    const value = String(email || '').trim();
    if (!value) {
      return '';
    }
    if (value.length <= 20) {
      return value;
    }
    const at = value.lastIndexOf('@');
    if (at === -1) {
      return value.slice(0, 19) + '…';
    }
    const domain = value.slice(at + 1);
    const keep = Math.max(1, 20 - domain.length - 2);
    let local = value.slice(0, at);
    if (local.length > keep) {
      local = local.slice(0, Math.max(1, keep - 1)) + '…';
    }
    return local + '@' + domain;
  }

  function paintContactLine(line, phone, email) {
    if (!line) {
      return;
    }
    const digits = line.querySelector('a.contact-digits');
    const mail = line.querySelector('a.contact-mail');
    const phoneInput = line.querySelector('input[name="phone"]');
    const emailInput = line.querySelector('input[name="email"]');
    const shown = String(phone || '').trim();
    const mailValue = String(email || '').trim();
    if (digits) {
      digits.textContent = formatPhoneDisplay(shown);
      digits.setAttribute('href', shown ? telHrefFromPhone(shown) : '#');
      digits.hidden = shown === '';
    }
    if (mail) {
      mail.textContent = shortEmailDisplay(mailValue);
      mail.setAttribute('href', mailValue ? ('mailto:' + mailValue) : '#');
      mail.hidden = mailValue === '';
    }
    if (phoneInput) {
      phoneInput.value = shown;
    }
    if (emailInput) {
      emailInput.value = mailValue;
    }
  }

  function closeContactEditor(line) {
    if (!line) {
      return;
    }
    const show = line.querySelector('.contact-show');
    const form = line.querySelector('[data-js="contact-form"]');
    if (show) {
      show.hidden = false;
    }
    if (form) {
      form.hidden = true;
    }
    setContactError(line.querySelector('[data-js="contact-error"]'), '');
  }

  function openContactEditor(line) {
    if (!line) {
      return;
    }
    document.querySelectorAll('.apple-list .contact-line').forEach((other) => {
      if (other !== line) {
        closeContactEditor(other);
      }
    });
    const show = line.querySelector('.contact-show');
    const form = line.querySelector('[data-js="contact-form"]');
    if (show) {
      show.hidden = true;
    }
    if (form) {
      form.hidden = false;
      const phoneInput = form.querySelector('input[name="phone"]');
      bindReminderPhoneWarning(phoneInput);
      if (phoneInput) {
        try {
          phoneInput.focus({ preventScroll: true });
        } catch {
          phoneInput.focus();
        }
      }
    }
  }

  function postContactForm(form) {
    return fetch(formPostUrl(form), {
      method: 'POST',
      body: new FormData(form),
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
        Accept: 'application/json',
      },
    }).then((res) => {
      if (res.status === 419) {
        showReloadNotice();
        throw new Error('csrf');
      }
      return res.json().catch(() => ({})).then((data) => {
        if (!res.ok || data.ok === false) {
          throw new Error((data && data.error) || CONTACT_SAVE_ERROR);
        }
        return data;
      });
    });
  }

  function bindContactEdit(btn) {
    if (!btn || btn._flowBound) {
      return;
    }
    btn._flowBound = true;
    btn.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      const line = btn.closest('.contact-line');
      if (!line) {
        return;
      }
      const form = line.querySelector('[data-js="contact-form"]');
      if (form && !form.hidden) {
        closeContactEditor(line);
        return;
      }
      openContactEditor(line);
    });
    btn.addEventListener('pointerdown', (event) => {
      event.stopPropagation();
    });
  }

  function bindContactForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    form.addEventListener('click', (event) => {
      event.stopPropagation();
    });
    form.addEventListener('pointerdown', (event) => {
      event.stopPropagation();
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      event.stopPropagation();
      const line = form.closest('.contact-line');
      const err = form.querySelector('[data-js="contact-error"]');
      const phoneInput = form.querySelector('input[name="phone"]');
      const emailInput = form.querySelector('input[name="email"]');
      const parsed = normalizeReminderPhone(phoneInput ? phoneInput.value : '');
      if (phoneInput && parsed !== '') {
        phoneInput.value = parsed;
      }
      if (emailInput) {
        emailInput.value = String(emailInput.value || '').trim();
      }
      setContactError(err, '');
      flushInlineNear(form).then(() => postContactForm(form)).then((data) => {
        const row = data && data.row ? data.row : {};
        paintContactLine(line, row.phone || parsed, row.email != null ? row.email : (emailInput ? emailInput.value : ''));
        closeContactEditor(line);
      }).catch((error) => {
        if (error && error.message === 'csrf') {
          return;
        }
        setContactError(err, (error && error.message) || CONTACT_SAVE_ERROR);
      });
    });
  }

  document.querySelectorAll('[data-js="contact-edit"]').forEach(bindContactEdit);
  document.querySelectorAll('[data-js="contact-form"]').forEach(bindContactForm);

  function shutReminderCard(row) {
    if (!row) {
      return;
    }
    row.classList.remove('is-open');
    row.querySelectorAll('[data-js="due"]').forEach((form) => {
      if (typeof form._flowRevertDue === 'function') {
        form._flowRevertDue();
      }
    });
    row.querySelectorAll('.item-head-open, .item-extra, .item-created, .contact-pen').forEach((el) => {
      el.hidden = true;
    });
    const shut = row.querySelector('.item-head-shut');
    if (shut) {
      shut.hidden = false;
    }
  }

  let closeRow = document.querySelector('[data-js="close-row"]');
  let closePad = document.querySelector('[data-js="close-pad"]');

  function refreshCloseRefs() {
    closeRow = document.querySelector('[data-js="close-row"]');
    closePad = document.querySelector('[data-js="close-pad"]');
  }

  function currentOpenRow() {
    return document.querySelector('.apple-list .item.is-open');
  }

  function setClosePad() {
    if (!closePad) {
      return;
    }
    closePad.hidden = true;
  }

  function writeOpenParam(id) {
    if (!window.history || typeof history.replaceState !== 'function') {
      return;
    }
    const url = new URL(location.href);
    const next = id ? String(id) : '';
    if (next) {
      url.searchParams.set('open', next);
    } else {
      url.searchParams.delete('open');
    }
    history.replaceState({ flowReminders: true }, '', url.pathname + url.search);
    reminderHistoryUrl = url.pathname + url.search;
  }

  function reminderOpenUrl(id, href) {
    const url = href ? new URL(href, location.href) : new URL(location.href);
    const next = id ? String(id) : '';
    if (next) {
      url.searchParams.set('open', next);
    } else {
      url.searchParams.delete('open');
    }
    return url.pathname + url.search;
  }

  let reminderHistoryUrl = '';
  let reminderOpenedAt = 0;
  try {
    reminderHistoryUrl = location.pathname + location.search;
  } catch (e) {
    reminderHistoryUrl = '';
  }

  function reminderUrlSameExceptOpen(a, b) {
    try {
      const left = new URL(a, location.origin);
      const right = new URL(b, location.origin);
      if (left.pathname !== right.pathname) {
        return false;
      }
      left.searchParams.delete('open');
      right.searchParams.delete('open');
      const keys = new Set([...left.searchParams.keys(), ...right.searchParams.keys()]);
      for (const key of keys) {
        if (left.searchParams.get(key) !== right.searchParams.get(key)) {
          return false;
        }
      }
      return true;
    } catch (e) {
      return false;
    }
  }

  function pushReminderOpen(id, href) {
    const next = reminderOpenUrl(id, href);
    const plan = (typeof flowReminderOpenPlan === 'function')
      ? flowReminderOpenPlan(true, !!(window.history && typeof history.pushState === 'function'))
      : (window.history && typeof history.pushState === 'function' ? 'push' : 'reload');
    if (plan !== 'push') {
      location.href = next;
      return false;
    }
    try {
      history.pushState({ flowReminders: true, flowOpen: id ? String(id) : '' }, '', next);
      reminderHistoryUrl = next;
      return true;
    } catch (e) {
      location.href = next;
      return false;
    }
  }

  function stripReminderHash() {
    if (location.hash.indexOf('#r-') !== 0) {
      return;
    }
    if (window.history && typeof history.replaceState === 'function') {
      history.replaceState(null, '', location.pathname + location.search);
    }
  }

  function syncShutPreview(row) {
    if (!row) {
      return;
    }
    const form = row.querySelector('[data-js="inline"]');
    const shut = row.querySelector('.item-head-shut');
    if (!form || !shut) {
      return;
    }
    const addrInput = form.querySelector('[name="address"]');
    const nameInput = form.querySelector('input[name="customer"]');
    const noteInput = form.querySelector('textarea[name="notes"]');
    const shutAddr = shut.querySelector('.item-shut-addr');
    if (shutAddr && addrInput) {
      const raw = String(addrInput.value || '').trim();
      const cityEl = shutAddr.querySelector('.item-shut-city');
      const cityText = cityEl ? String(cityEl.textContent || '').replace(/^,\s*/, '').trim() : '';
      let street = raw;
      if (cityText) {
        const suffix = ', ' + cityText;
        if (raw.toLowerCase().endsWith(suffix.toLowerCase())) {
          street = raw.slice(0, raw.length - suffix.length).trim();
        }
      }
      shutAddr.textContent = street;
      if (cityText) {
        const span = document.createElement('span');
        span.className = 'item-shut-city';
        span.textContent = ', ' + cityText;
        shutAddr.appendChild(span);
      }
    }
    const copy = shut.querySelector('.item-shut-copy');
    let shutName = shut.querySelector('.item-shut-name');
    const name = nameInput ? String(nameInput.value || '').trim() : '';
    if (name) {
      if (!shutName && copy) {
        shutName = document.createElement('p');
        shutName.className = 'item-shut-name';
        const addr = copy.querySelector('.item-shut-addr');
        if (addr) {
          copy.insertBefore(shutName, addr.nextSibling);
        } else {
          copy.appendChild(shutName);
        }
      }
      if (shutName) {
        shutName.textContent = name;
      }
    } else if (shutName) {
      shutName.remove();
    }
    const note = noteInput ? String(noteInput.value || '').trim() : '';
    const stackNote = row.querySelector('.item-stack > .item-note');
    const shutNotes = [...shut.querySelectorAll('.item-note')].filter((el) => el.tagName !== 'TEXTAREA');
    const existing = (stackNote ? 1 : 0) + shutNotes.length;
    const plan = (typeof flowShutNotePlan === 'function')
      ? flowShutNotePlan(existing, note)
      : (note ? (existing ? 'keep' : 'append') : (existing ? 'clear' : 'none'));
    if (plan === 'clear') {
      if (stackNote) {
        stackNote.remove();
      }
      shutNotes.forEach((el) => el.remove());
      return;
    }
    if (plan === 'append') {
      const main = shut.querySelector('a.item-main');
      if (main && !stackNote && shutNotes.length === 0) {
        const shutNote = document.createElement('span');
        shutNote.className = 'item-note';
        shutNote.textContent = note;
        const hidden = main.querySelector('.visually-hidden');
        if (hidden) {
          main.insertBefore(shutNote, hidden);
        } else {
          main.appendChild(shutNote);
        }
      }
      return;
    }
    const host = stackNote || shutNotes[0];
    if (host && host.textContent.trim() !== note && !host.querySelector('a, br')) {
      host.textContent = note;
    }
    if (stackNote) {
      shutNotes.forEach((el) => el.remove());
    } else {
      shutNotes.slice(1).forEach((el) => el.remove());
    }
  }

  function reminderMobileList() {
    return !!(window.matchMedia && window.matchMedia('(max-width: 899px)').matches
      && document.body
      && document.body.classList.contains('page-reminders')
      && !document.body.classList.contains('page-kontakter'));
  }

  /* Stäng ett öppet kort utan historiknavigering (ingen history.back, ingen popstate). */
  function closeReminderInPlace(row) {
    if (!row || !row.classList.contains('is-open')) {
      return;
    }
    if (snoozeHoldActive(row)) {
      return;
    }
    closeOpenReminder({ row, history: false });
    if (!row.classList.contains('is-open')) {
      writeOpenParam('');
    }
  }

  function closeOpenReminder(opts) {
    const row = opts?.row || currentOpenRow();
    if (!row) return;
    if (snoozeHoldActive(row)) {
      return;
    }
    syncShutPreview(row);
    const form = row.querySelector('[data-js="inline"]');
    const pending = form && (form._flowDirty || form._flowSavePromise)
      ? saveInlineForm(form)
      : Promise.resolve();
    shutReminderCard(row);
    row.querySelectorAll('.contact-line').forEach((line) => closeContactEditor(line));
    const skipHistory = opts && opts.history === false;
    if (!skipHistory) {
      if (window.history && history.state && history.state.flowOpen && typeof history.back === 'function') {
        history.back();
      } else {
        const href = closeRow && closeRow.getAttribute('href');
        if (href && window.history && typeof history.replaceState === 'function') {
          history.replaceState({ flowReminders: true }, '', href.replace(/#r-\d+$/, ''));
        } else {
          writeOpenParam('');
        }
      }
    }
    setClosePad();
    pamDeskUnmount(row);
    pending.then(() => {
      if (typeof window.__flowSoftSyncReminders === 'function') {
        window.__flowSoftSyncReminders('collapse');
      }
    }).catch(() => {});
  }

  /* Mobil: ett öppet kort. Nästa kort stänger de andra innan det själv öppnas. */
  function collapseOtherReminderCards(except) {
    if (!reminderMobileList()) {
      return;
    }
    document.querySelectorAll('.apple-list .item.is-open').forEach((other) => {
      if (other !== except) {
        closeOpenReminder({ history: false, row: other });
      }
    });
  }

  /* Klick på en rad längre ner: raden stannar där den är och fälls ut på
     plats. Att stänga ett kort ovanför, byta raden mot sin pinne eller rita om
     listan flyttar annars raden, och då ser det ut som att listan hoppar.
     Vi mäter radens läge vid klicket och flyttar tillbaka skrollen med samma
     skillnad efteråt. Skrollar användaren själv under hämtningen släpps det. */
  let reminderPlace = null;
  const REMINDER_PLACE_MS = 6000;
  const REMINDER_PLACE_KEEP_MS = 1500;

  function reminderPlaceBox(el) {
    const box = el && el.closest ? el.closest('.pam-board-list') : null;
    return box && box.scrollHeight > box.clientHeight + 1 ? box : null;
  }

  function reminderPlaceNode(id) {
    if (!id) {
      return null;
    }
    const pin = document.querySelector('.pam-board-list .pam-desk-pin[data-desk-pin="' + id + '"]');
    if (pin) {
      return pin;
    }
    const rows = document.querySelectorAll('.apple-list .item[data-id="' + id + '"]');
    for (let i = 0; i < rows.length; i += 1) {
      if (!rows[i].closest('[data-js="pam-mid-list"]')) {
        return rows[i];
      }
    }
    return null;
  }

  function holdReminderPlace(row) {
    reminderPlace = null;
    const id = row ? String(row.getAttribute('data-id') || '') : '';
    const node = reminderPlaceNode(id);
    if (!node || !node.getClientRects().length) {
      return;
    }
    const box = reminderPlaceBox(node);
    reminderPlace = {
      id,
      top: node.getBoundingClientRect().top,
      box,
      at: Date.now(),
    };
  }

  function keepReminderPlace(done) {
    const place = reminderPlace;
    if (!place) {
      return;
    }
    const now = Date.now();
    if (now - place.at > REMINDER_PLACE_MS || (place.until && now > place.until)) {
      reminderPlace = null;
      return;
    }
    if (done && !place.until) {
      /* Kortet är öppet. Synken som stängningen startar kommer strax efter
         och får inte heller flytta raden. */
      place.until = now + REMINDER_PLACE_KEEP_MS;
    }
    const box = place.box && place.box.isConnected ? place.box : null;
    const node = reminderPlaceNode(place.id);
    if (!node || !node.getClientRects().length) {
      return;
    }
    const delta = node.getBoundingClientRect().top - place.top;
    if (Math.abs(delta) >= 1) {
      if (box) {
        box.scrollTop += delta;
      } else {
        window.scrollBy(0, delta);
      }
    }
  }

  /* Mobil: öppning drar igång en pulssynk. Synken lämnar det öppna kortet
     utanför ombyggnaden, för på skrivbordet ska det stanna i mitten. På
     mobil ligger kortet kvar i listan, så de andra raderna läggs efter det
     och kortet hamnar överst. Skrollkompensationen kan inte dra det tillbaka
     under sidans topp, och vyn hoppar dit. Hållaren minns vilka kort som
     stod före och lägger tillbaka det öppnade kortet där det var. */
  let flowMobileOpenHold = null;

  function flowMobileOpenCardStaysPut(open, list) {
    return !!(open && list && open.parentNode === list && reminderMobileList());
  }

  function flowMobileListItems(list) {
    if (!list || !list.children) {
      return [];
    }
    return [...list.children].filter((el) => el.nodeType === 1 && el.classList.contains('item'));
  }

  function flowMobileReminderOpenHold(row) {
    flowMobileOpenHold = null;
    if (!row || !reminderMobileList()) {
      return;
    }
    const list = row.parentNode;
    if (!list || !list.classList || !list.classList.contains('apple-list')) {
      return;
    }
    const id = String(row.getAttribute('data-id') || '');
    const items = flowMobileListItems(list);
    const index = items.indexOf(row);
    if (!id || index < 0) {
      return;
    }
    flowMobileOpenHold = {
      id,
      list,
      beforeIds: items.slice(0, index).map((el) => String(el.getAttribute('data-id') || '')).filter(Boolean),
      top: row.getBoundingClientRect().top,
      at: Date.now(),
    };
  }

  function flowMobileReminderOpenRestore() {
    const hold = flowMobileOpenHold;
    if (!hold) {
      return;
    }
    if (!reminderMobileList() || Date.now() - hold.at > 4000) {
      flowMobileOpenHold = null;
      return;
    }
    const list = hold.list && hold.list.isConnected ? hold.list : null;
    const node = reminderPlaceNode(hold.id);
    if (!list || !node || node.parentNode !== list) {
      return;
    }
    if (node.classList.contains('is-snooze-leave') || node._flowSnoozeLeft) {
      return;
    }
    const lastId = hold.beforeIds.length ? hold.beforeIds[hold.beforeIds.length - 1] : '';
    if (lastId) {
      const lastBefore = flowMobileListItems(list).find((el) => el.getAttribute('data-id') === lastId);
      if (lastBefore && (lastBefore.compareDocumentPosition(node) & Node.DOCUMENT_POSITION_PRECEDING)) {
        const after = lastBefore.nextSibling;
        if (after !== node) {
          list.insertBefore(node, after);
          paintReminderGroups();
        }
      }
    }
    if (!node.getClientRects().length) {
      return;
    }
    const delta = node.getBoundingClientRect().top - hold.top;
    if (Math.abs(delta) < 1) {
      return;
    }
    const box = reminderPlaceBox(node);
    if (box) {
      box.scrollTop += delta;
    } else {
      window.scrollBy(0, delta);
    }
  }

  function flowMobileReminderOpenRestoreSoon() {
    flowMobileReminderOpenRestore();
    requestAnimationFrame(() => flowMobileReminderOpenRestore());
    window.setTimeout(() => flowMobileReminderOpenRestore(), 50);
  }

  /* Skrollar användaren själv efter klicket gäller det i stället.
     pointerdown är själva trycket som öppnar kortet och får inte släppa
     mobilhållaren, för synken kommer först efter det. */
  ['wheel', 'touchmove', 'keydown', 'pointerdown'].forEach((type) => {
    document.addEventListener(type, () => {
      reminderPlace = null;
      if (type !== 'pointerdown') {
        flowMobileOpenHold = null;
      }
    }, { capture: true, passive: true });
  });

  function reminderCardUrl(row, href) {
    const url = new URL(href || location.href, location.href);
    url.searchParams.set('p', 'reminders');
    url.searchParams.set('open', row.getAttribute('data-id') || '');
    url.searchParams.set('intent', 'card');
    url.searchParams.delete('n');
    url.searchParams.delete('rst');
    return url;
  }

  function paintReminderCard(row, html) {
    const wrap = document.createElement('template');
    wrap.innerHTML = String(html || '').trim();
    const fresh = wrap.content.querySelector('.apple-list .item, .item');
    if (!fresh || !row.parentNode) {
      return null;
    }
    row.replaceWith(fresh);
    if (typeof bindReminderSubtree === 'function') {
      bindReminderSubtree(fresh);
    }
    return fresh;
  }

  let reminderCardTicket = 0;

  function fetchReminderCard(row, opts) {
    const href = opts && opts.href;
    const quiet = opts && opts.history === false;
    const ticket = ++reminderCardTicket;
    /* is-opening bara vid touch: mus och skrivbord ska se ut som förut. */
    if (opts && opts.touch) {
      row.classList.add('is-opening');
    }
    const settle = () => {
      row.classList.remove('is-opening');
    };
    if (!quiet && !pushReminderOpen(row.getAttribute('data-id'), href)) {
      settle();
      return;
    }
    const url = reminderCardUrl(row, href);
    const desk = pamDeskOn();
    const stale = () => ticket !== reminderCardTicket
      || !row.isConnected
      || row.getAttribute('data-open-extra') === '1'
      || row.classList.contains('is-open');
    const previous = currentOpenRow();
    if (previous && previous !== row && !previous.contains(document.activeElement) && !snoozeHoldActive(previous)) {
      /* Användarens senaste val vinner också under första sidladdningen.
         Extra historik ska inte infogas mellan två uttryckliga kortval. */
      if (desk) {
        shutReminderCard(previous);
        pamDeskUnmount(previous);
      } else {
        closeOpenReminder({ history: false });
      }
    }
    if (desk) {
      document.querySelectorAll('.pam-board-list .item.is-selected').forEach((one) => {
        one.classList.remove('is-selected');
      });
      row.classList.add('is-selected');
    }
    keepReminderPlace(false);
    fetch(url.toString(), {
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json, text/html',
      },
    }).then((res) => res.json()).then((data) => {
      settle();
      if (opts && opts.desk && !pamDeskOn()) {
        document.querySelectorAll('[data-js="pam-board"]').forEach((board) => {
          board._flowDeskOpening = '';
        });
        return;
      }
      if (stale()) {
        return;
      }
      if (!data || !data.ok || !data.html) {
        throw new Error('card');
      }
      const fresh = paintReminderCard(row, data.html);
      if (fresh && desk) {
        fresh._flowDeskPin = row._flowDeskPin;
        if (row.hasAttribute('data-open-extra')) {
          /* En direktöppnad rad är fortfarande en extra rad jämfört med
             listans vanliga 50-fragment även efter intent=card. */
          fresh.setAttribute('data-open-extra', row.getAttribute('data-open-extra') || '1');
        } else {
          fresh.removeAttribute('data-open-extra');
        }
      }
      if (!fresh) {
        throw new Error('card');
      }
      openReminderRow(fresh, { history: false, desk: !!(opts && opts.desk), placeHeld: true });
    }).catch(() => {
      settle();
      if (opts && opts.desk && !pamDeskOn()) {
        document.querySelectorAll('[data-js="pam-board"]').forEach((board) => {
          board._flowDeskOpening = '';
        });
        return;
      }
      if (stale()) {
        return;
      }
      location.href = reminderOpenUrl(row.getAttribute('data-id'), href);
    });
  }

  function pamDeskOn() {
    return !!(window.matchMedia && window.matchMedia('(min-width: 900px)').matches
      && document.body && document.body.classList.contains('page-reminders')
      && !document.body.classList.contains('page-kontakter'));
  }

  function pamPreviewText(row) {
    var note = row.querySelector('.item-stack > .item-note, .pam-desk-pin-preview');
    var text = note ? String(note.textContent || '').replace(/\s+/g, ' ').trim() : '';
    if (!text) {
      var area = row.querySelector('textarea[name="notes"]');
      text = area ? String(area.value || '').replace(/\s+/g, ' ').trim() : '';
    }
    if (!text) {
      var name = row.querySelector('.item-shut-name');
      var addr = row.querySelector('.item-shut-addr');
      var n = name ? String(name.textContent || '').trim() : '';
      var a = addr ? String(addr.textContent || '').trim() : '';
      if (n && n !== a) {
        text = n;
      }
    }
    return text.slice(0, 140);
  }

  function pamBuildPin(row) {
    var id = row.getAttribute('data-id') || '';
    var face = row.querySelector('.pam-ix');
    if (face) {
      var liFace = document.createElement('li');
      liFace.className = 'pam-desk-pin is-selected';
      liFace.setAttribute('data-desk-pin', id);
      var markFace = document.createElement('span');
      markFace.className = 'pam-desk-pin-mark';
      markFace.setAttribute('aria-hidden', 'true');
      liFace.appendChild(markFace);
      var link = document.createElement('a');
      link.className = 'pam-desk-pin-main';
      var mainFace = row.querySelector('a.item-main');
      link.href = mainFace ? (mainFace.getAttribute('href') || '#') : '#';
      link.appendChild(face.cloneNode(true));
      liFace.appendChild(link);
      /* Hela meta-kolumnen (räknare + telefon), så att pinnens tredje
         kolumn blir lika bred som radens och texten inte flyttar sig. */
      var metaFace = row.querySelector('.item-shut-meta');
      var phoneFace = row.querySelector('a.item-call');
      if (metaFace && (!phoneFace || metaFace.contains(phoneFace))) {
        liFace.appendChild(metaFace.cloneNode(true));
      } else if (phoneFace) {
        liFace.appendChild(phoneFace.cloneNode(true));
      }
      return liFace;
    }
    var addrEl = row.querySelector('.item-shut-addr');
    var nameEl = row.querySelector('.item-shut-name');
    var dueEl = row.querySelector('.item-due-chip');
    var addr = addrEl ? String(addrEl.textContent || '').replace(/\s+/g, ' ').trim() : '';
    var name = nameEl ? String(nameEl.textContent || '').replace(/\s+/g, ' ').trim() : '';
    var due = dueEl ? String(dueEl.textContent || '').replace(/\s+/g, ' ').trim() : '';
    var li = document.createElement('li');
    li.className = 'pam-desk-pin is-selected';
    li.setAttribute('data-desk-pin', id);
    var mark = document.createElement('span');
    mark.className = 'pam-desk-pin-mark';
    mark.setAttribute('aria-hidden', 'true');
    li.appendChild(mark);
    var a = document.createElement('a');
    a.className = 'pam-desk-pin-main';
    var main = row.querySelector('a.item-main');
    a.href = main ? (main.getAttribute('href') || '#') : '#';
    var head = document.createElement('span');
    head.className = 'pam-desk-pin-addr';
    head.textContent = addr || name || 'Påminnelse';
    a.appendChild(head);
    var preview = pamPreviewText(row);
    if (preview && preview !== head.textContent) {
      var prev = document.createElement('span');
      prev.className = 'pam-desk-pin-preview';
      prev.textContent = preview;
      a.appendChild(prev);
    }
    li.appendChild(a);
    if (due) {
      var dueSpan = document.createElement('span');
      dueSpan.className = 'pam-desk-pin-due';
      dueSpan.textContent = due;
      li.appendChild(dueSpan);
    }
    var phone = row.querySelector('a.item-call');
    if (phone) {
      li.appendChild(phone.cloneNode(true));
    }
    return li;
  }

  function pamDeskMount(row) {
    if (!row || !pamDeskOn()) {
      return;
    }
    var board = (row.closest && row.closest('[data-js="pam-board"]')) || document.querySelector('[data-js="pam-board"]');
    if (!board) {
      return;
    }
    var list = board.querySelector('.pam-board-list .apple-list');
    var slot = board.querySelector('[data-js="pam-mid-list"]');
    if (!list || !slot) {
      return;
    }
    var id = row.getAttribute('data-id') || '';
    if (row.classList.contains('is-open') && row.parentNode === list) {
      const duplicate = list.querySelector('.item:not([data-open-extra])[data-id="' + id + '"]');
      if (duplicate && duplicate !== row) {
        duplicate.replaceWith(row);
      }
    }
    var pin = id ? list.querySelector('.pam-desk-pin[data-desk-pin="' + id + '"]') : null;
    var oldPin = row._flowDeskPin || null;
    if (!pin) {
      pin = pamBuildPin(row);
      if (oldPin && oldPin.parentNode === list) {
        list.insertBefore(pin, oldPin);
        oldPin.remove();
      } else if (row.parentNode === list) {
        list.insertBefore(pin, row);
      } else {
        var lateHead = list.querySelector('.crm-group[data-group="late"]');
        var top = lateHead ? lateHead.nextSibling : list.firstChild;
        list.insertBefore(pin, top);
      }
    }
    row._flowDeskPin = pin;
    list.querySelectorAll('.pam-desk-pin').forEach(function (one) {
      one.classList.toggle('is-selected', one === pin);
    });
    slot.querySelectorAll('.item').forEach(function (other) {
      if (other !== row) {
        /* Återställ den gamla raden till dess pinne INNAN ett nytt kort
           flyttas in. Att bara ta bort den gör att den försvinner från
           listan samtidigt som räknaren förblir oförändrad. */
        shutReminderCard(other);
        pamDeskUnmount(other);
      }
    });
    if (row.parentNode !== slot) {
      slot.appendChild(row);
    }
    board.setAttribute('data-open', '1');
    if (typeof board._flowLoadSide === 'function') {
      board._flowLoadSide();
    }
  }

  function pamDeskUnmount(row) {
    var board = row && row.closest ? row.closest('[data-js="pam-board"]') : null;
    if (!board) {
      board = document.querySelector('[data-js="pam-board"]');
    }
    if (!board || !row) {
      return;
    }
    var list = board.querySelector('.pam-board-list .apple-list');
    var slot = board.querySelector('[data-js="pam-mid-list"]');
    var id = row.getAttribute('data-id') || '';
    var pin = list && row._flowDeskPin && row._flowDeskPin.isConnected
      ? row._flowDeskPin
      : (list && id ? list.querySelector('.pam-desk-pin[data-desk-pin="' + id + '"]') : null);
    if (slot && list && slot.contains(row)) {
      row._flowDeskPin = pin || null;
      if (pin && pin.parentNode === list) {
        list.insertBefore(row, pin);
        pin.remove();
      } else {
        list.appendChild(row);
      }
    }
    if (!board.querySelector('.item.is-open')) {
      board.setAttribute('data-open', '0');
      var body = board.querySelector('[data-js="pam-side-body"]');
      if (body) {
        body.innerHTML = '<p class="pam-side-empty">Öppna en påminnelse.</p>';
        body.removeAttribute('data-side-id');
      }
    }
  }

  function pamDeskTopItem(board) {
    var list = board.querySelector('.pam-board-list .apple-list');
    var el = list ? list.firstElementChild : null;
    while (el) {
      if (el.classList.contains('item')) {
        return el;
      }
      el = el.nextElementSibling;
    }
    return null;
  }

  /* Skrivbord: översta raden är vald direkt, även efter filter. Tom lista behåller tre rutor. */
  function pamDeskEnsureTop(board) {
    if (!board || !pamDeskOn() || board._flowDeskOpening) {
      return;
    }
    if (board.querySelector('.item.is-open')) {
      return;
    }
    var row = pamDeskTopItem(board);
    if (!row) {
      board.setAttribute('data-open', '0');
      return;
    }
    board._flowDeskOpening = '1';
    board.setAttribute('data-open', '1');
    openReminderRow(row, { history: false, desk: true });
  }

  function pamDeskSync() {
    document.querySelectorAll('[data-js="pam-board"]').forEach(function (board) {
      var row = board.querySelector('.item.is-open');
      var list = board.querySelector('.pam-board-list .apple-list');
      var slot = board.querySelector('[data-js="pam-mid-list"]');
      if (!pamDeskOn()) {
        if (row && list && slot && slot.contains(row)) {
          var pin = list.querySelector('.pam-desk-pin[data-desk-pin="' + (row.getAttribute('data-id') || '') + '"]');
          if (pin && pin.parentNode === list) {
            list.insertBefore(row, pin.nextSibling);
          } else {
            list.appendChild(row);
          }
        }
        return;
      }
      if (row) {
        pamDeskMount(row);
      } else {
        pamDeskEnsureTop(board);
      }
    });
  }

  function openReminderRow(row, opts) {
    if (!row || (opts && opts.desk && !pamDeskOn())) {
      return;
    }
    if (!(opts && opts.placeHeld)) {
      holdReminderPlace(row);
      flowMobileReminderOpenHold(row);
    }
    collapseOtherReminderCards(row);
    /* Hämtat kort är redan is-open. Utan den här grenen stannar mitten på
       «Välj en påminnelse» och högerpanelen hämtas aldrig. */
    if (row.classList.contains('is-open')) {
      const board = row.closest('[data-js="pam-board"]');
      if (board) {
        board._flowDeskOpening = '';
      }
      /* Det hämtade skrivbordskortet behåller pinnen direkt. Att bara läsa
         det ändrar inte listan, så det behövs ingen extra pulse/full-synk. */
      if (!pamDeskOn() && typeof pulseReminders === 'function') {
        pulseReminders();
      }
      pamDeskMount(row);
      keepReminderPlace(true);
      flowMobileReminderOpenRestoreSoon();
      return;
    }
    if (!row.querySelector('.item-head-open') && (!opts || opts.card !== false)) {
      fetchReminderCard(row, opts);
      return;
    }
    const openRow = currentOpenRow();
    if (openRow && openRow !== row) {
      closeOpenReminder({ history: false });
    }
    if (!opts || opts.history !== false) {
      if (!pushReminderOpen(row.getAttribute('data-id'), opts && opts.href)) {
        return;
      }
    }
    row.classList.add('is-open');
    const deskBoard = row.closest('[data-js="pam-board"]');
    if (deskBoard) {
      deskBoard._flowDeskOpening = '';
    }
    reminderOpenedAt = Date.now();
    const openHead = row.querySelector('.item-head-open');
    if (openHead) {
      openHead.hidden = false;
    }
    const shut = row.querySelector('.item-head-shut');
    if (shut) {
      shut.hidden = true;
    }
    const extra = row.querySelector('.item-extra');
    if (extra) {
      extra.hidden = false;
    }
    row.querySelectorAll('.contact-pen').forEach((el) => {
      el.hidden = false;
    });
    const created = row.querySelector('.item-created');
    if (created) {
      created.hidden = false;
    }
    row.querySelectorAll('[data-js="grow-note"]').forEach((el) => growNote(el));
    stripReminderHash();
    setClosePad();
    /* Att bara läsa ett kort ändrar inte listan. Pulsen gav ett extra GET
       följt av en full listsynk direkt efter öppningen; vanlig polling och
       de sparande åtgärderna synkar fortfarande när något faktiskt ändras. */
    pamDeskMount(row);
    keepReminderPlace(true);
    flowMobileReminderOpenRestoreSoon();
  }

  window.flowReminderOpenPop = function () {
    if (!document.body.classList.contains('page-reminders') || document.body.classList.contains('page-kontakter')) {
      return false;
    }
    let id = '';
    let here = '';
    try {
      const params = new URLSearchParams(location.search);
      if ((params.get('p') || 'reminders') !== 'reminders') {
        return false;
      }
      id = params.get('open') || '';
      here = location.pathname + location.search;
    } catch (e) {
      return false;
    }
    const previous = reminderHistoryUrl;
    reminderHistoryUrl = here;
    if (!previous || !reminderUrlSameExceptOpen(previous, here)) {
      return false;
    }
    const row = id ? document.querySelector('.apple-list .item[data-id="' + id + '"]') : null;
    if (id && !row) {
      return false;
    }
    const open = currentOpenRow();
    if (open && String(open.getAttribute('data-id') || '') !== id) {
      closeOpenReminder({ history: false });
    }
    if (row) {
      openReminderRow(row, { history: false });
    }
    return true;
  };

  stripReminderHash();
  setClosePad();

  function eventPath(event) {
    if (typeof event.composedPath === 'function') {
      return event.composedPath();
    }
    const path = [];
    let node = event.target;
    if (node && node.nodeType === 3) {
      node = node.parentNode;
    }
    while (node) {
      path.push(node);
      node = node.parentNode;
    }
    return path;
  }

  function eventInside(el, event) {
    if (!el) {
      return false;
    }
    const path = eventPath(event);
    if (path.includes(el)) {
      return true;
    }
    const target = event.target;
    if (target && el.contains(target)) {
      return true;
    }
    return !!(target && target.nodeType === 3 && target.parentNode && el.contains(target.parentNode));
  }

  /* Länk till en kundsida med egen menypost (flow-nav-pages, skrivs av servern). */
  function kundPageHref(href) {
    const el = document.getElementById('flow-nav-pages');
    let pages;
    try {
      pages = JSON.parse((el && el.textContent) || '{}') || {};
    } catch (e) {
      pages = {};
    }
    return Object.keys(pages).some((slug) => {
      /* Gamla /rot/-adresser (mejl, .htaccess) räknas som rot. */
      if (slug === 'rot' && /\/rot(?=[\/?#]|$)/.test(href)) {
        return true;
      }
      return new RegExp('[?&]p=' + slug.replace(/[.*+?^${}()|[\]\\-]/g, '\\$&') + '(&|#|$)').test(href);
    });
  }

  function leavesReminders(event) {
    const path = eventPath(event);
    const link = path.find((node) => node && node.tagName === 'A');
    if (!link || !link.getAttribute) {
      return false;
    }
    const href = link.getAttribute('href') || '';
    if (href.startsWith('tel:') || href.startsWith('mailto:')) {
      return true;
    }
    if (link.closest('.apple-side')) {
      return true;
    }
    if (link.closest('.apple-list .item') && !eventInside(currentOpenRow(), event)) {
      return true;
    }
    if (link.closest && link.closest('nav.tabs')) {
      return true;
    }
    return /p=ordrar|p=inkorg|p=bookings|p=offert|p=kalkyl|p=links|p=zapier/.test(href) || kundPageHref(href);
  }

  const onOutside = (event) => {
    if (event.target && event.target.closest && event.target.closest('.item-snooze-status')) {
      return;
    }
    const openRow = currentOpenRow();
    if (!openRow) {
      return;
    }
    if (!document.body.contains(openRow)) {
      return;
    }
    if (!openRow.classList.contains('is-open') && !openRow.querySelector('.item-extra:not([hidden])')) {
      return;
    }
    /* Klarcirkeln i en annan rad: stängs kortet på pointerdown flyttar listan (#1214). */
    if (event.target && event.target.closest && event.target.closest('[data-js="due-catcher"], .apple-list .check-form .check')) {
      return;
    }
    const field = event.target && event.target.closest
      ? event.target.closest('input, textarea, select')
      : null;
    if (field && openRow.contains(field)) {
      return;
    }
    if (eventInside(openRow, event)) {
      return;
    }
    /* Högerkolumnen är inte inne i kortet. Utan den här grenen stänger
       pointerdown kortet och byter ut panelen innan #vunnen hinner skickas.
       Textnoden i knappen har inget closest, så träffen läses ur sökvägen. */
    const outsidePath = eventPath(event);
    const inSide = outsidePath.some((node) => node && node.classList && (node.classList.contains('pam-side') || node.classList.contains('pam-kcard-tab')));
    if (inSide) {
      const outsidePlan = (typeof flowReminderOutsidePlan === 'function')
        ? flowReminderOutsidePlan('side')
        : 'keep';
      if (outsidePlan === 'keep') {
        return;
      }
    }
    if (snoozeRowBusy(openRow)) {
      return;
    }
    if (leavesReminders(event)) {
      const inline = openRow.querySelector('[data-js="inline"]');
      if (inline && (inline._flowDirty || inline._flowSavePromise)) {
        saveInlineForm(inline);
      }
      return;
    }
    const path = eventPath(event);
    if (path.includes(closeRow) || path.includes(closePad)) {
      if (event.type === 'click' || event.type === 'pointerdown') {
        event.preventDefault();
      }
      closeOpenReminder();
      return;
    }
    const link = path.find((node) => node && node.tagName === 'A');
    const passes = !!(link && link.closest && link.closest('.crm-stats a.smart-tile, .crm-who a.chip'));
    if (link && !passes && /p=reminders/.test(link.getAttribute('href') || '')) {
      event.preventDefault();
    }
    closeOpenReminder();
  };
  document.addEventListener('pointerdown', onOutside, true);
  document.addEventListener('click', onOutside, true);

  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
      return;
    }
    if (!document.body.classList.contains('page-reminders') || document.body.classList.contains('page-kontakter')) {
      return;
    }
    if (document.querySelector('dialog[open]')) {
      return;
    }
    if (!currentOpenRow()) {
      return;
    }
    event.preventDefault();
    closeOpenReminder();
  });

  document.addEventListener('pointerdown', (event) => {
    const field = event.target && event.target.closest
      ? event.target.closest('.apple-list .item.is-open .item-head-open input, .apple-list .item.is-open .item-head-open textarea[name="address"]')
      : null;
    if (field) {
      field._flowWasFocused = document.activeElement === field;
    }
  }, true);

  function reminderHeadTarget(event) {
    const target = event.target;
    if (!target || !target.closest) {
      return 'head';
    }
    const area = target.closest('textarea');
    if (area && area.getAttribute('name') !== 'address') {
      return 'textarea';
    }
    if (target.closest('select')) {
      return 'select';
    }
    if (target.closest('a[href]')) {
      return 'link';
    }
    if (target.closest('button')) {
      return 'button';
    }
    /* Fält klassas före ihopfällningen: adressfältet (textarea[name=address]) och
       namnfältet är fält, inte raden, så ett klick i dem blir aldrig header-row. */
    const field = target.closest('input, textarea[name="address"]');
    if (field) {
      return field._flowWasFocused ? 'input-focused' : 'input';
    }
    /* Mobil: hela adress- och namnraden fäller ihop, inte bara datumet.
       Knapp och länk (telefon) har redan återvänt och behåller sin åtgärd. */
    if (reminderMobileList() && target.closest('.item-addr-row, .item-name-row')) {
      return 'header-row';
    }
    return 'head';
  }

  document.addEventListener('click', (event) => {
    const head = event.target && event.target.closest
      ? event.target.closest('.apple-list .item.is-open .item-head-open')
      : null;
    if (!head) {
      return;
    }
    const kind = reminderHeadTarget(event);
    /* Ett tryck i ett fält stänger aldrig kortet och blurrar det bara i öppningsfönstret. */
    const onField = kind === 'input' || kind === 'input-focused' || kind === 'textarea' || kind === 'select';
    const decision = (typeof flowReminderHeadClick === 'function')
      ? flowReminderHeadClick(reminderOpenedAt, Date.now(), kind)
      : 'close';
    if (decision === 'keep' || onField) {
      const since = Date.now() - reminderOpenedAt;
      if ((kind === 'input' || kind === 'head') && since >= 0 && since < 400) {
        event.preventDefault();
        const field = event.target.closest('input, textarea[name="address"]');
        if (field) {
          field.blur();
        }
      }
      return;
    }
    event.preventDefault();
    const field = event.target.closest('input, textarea[name="address"]');
    if (field) {
      field.blur();
    }
    closeOpenReminder();
  }, true);

  function bindInlineForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      event.stopPropagation();
      saveInlineForm(form);
    });
    form.querySelectorAll('input, textarea, select').forEach((field) => {
      field.addEventListener('input', () => {
        if (field.name === 'address' && field.tagName === 'TEXTAREA') {
          const flat = String(field.value || '').replace(/\r?\n+/g, ' ');
          if (flat !== field.value) {
            const pos = field.selectionStart;
            field.value = flat;
            if (typeof pos === 'number' && typeof field.setSelectionRange === 'function') {
              const next = Math.min(pos, flat.length);
              field.setSelectionRange(next, next);
            }
          }
        }
        form._flowDirty = true;
      });
      field.addEventListener('change', () => {
        form._flowDirty = true;
        saveInlineForm(form);
      });
    });
    form.querySelectorAll('textarea[name="address"]').forEach((field) => {
      field.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') {
          return;
        }
        event.preventDefault();
        if (form._flowDirty) {
          saveInlineForm(form);
        }
      });
    });
  }

  function bindGrowNote(el) {
    if (!el || el._flowBound) {
      return;
    }
    el._flowBound = true;
    growNote(el);
    el.addEventListener('input', () => growNote(el));
  }

  document.querySelectorAll('[data-js="inline"]').forEach(bindInlineForm);
  document.querySelectorAll('[data-js="grow-note"]').forEach(bindGrowNote);
  requestAnimationFrame(() => {
    document.querySelectorAll('[data-js="grow-note"]').forEach((el) => growNote(el));
  });

  function bindReminderCreate() {
    const createDialog = document.getElementById('reminder-create');
    const createOpen = document.querySelector('[data-js="reminder-create"]');
    if (!createDialog || !createOpen || createOpen._flowBound) {
      return;
    }
    createOpen._flowBound = true;
    const createForm = createDialog.querySelector('[data-js="reminder-create-form"]');
    const titleInput = createDialog.querySelector('[data-js="reminder-create-title"]');
    const addressInput = createDialog.querySelector('[data-js="reminder-create-address"]');

    function syncCreateWho() {
      if (!createForm) {
        return;
      }
      const picked = createForm.querySelector('input[name="company"]:checked');
      const company = picked ? picked.value : '';
      createForm.querySelectorAll('[data-company-who]').forEach((box) => {
        const on = box.getAttribute('data-company-who') === company;
        box.hidden = !on;
        box.querySelectorAll('input[name="who"]').forEach((radio) => {
          radio.disabled = !on;
          if (!on) {
            radio.checked = false;
          }
        });
        if (on && !box.querySelector('input[name="who"]:checked')) {
          const first = box.querySelector('input[name="who"]');
          if (first) {
            first.checked = true;
          }
        }
      });
    }

    function openCreateDialog() {
      syncCreateWho();
      if (typeof createDialog.showModal === 'function') {
        // ?ny=1 ritas med open (icke-modal); showModal() kastar då InvalidStateError.
        if (createDialog.open) {
          createDialog.removeAttribute('open');
        }
        createDialog.showModal();
      } else {
        createDialog.setAttribute('open', '');
      }
      if (titleInput) {
        try {
          titleInput.focus({ preventScroll: true });
        } catch {
          titleInput.focus();
        }
      }
    }

    function closeCreateDialog() {
      if (typeof createDialog.close === 'function') {
        createDialog.close();
      } else {
        createDialog.removeAttribute('open');
      }
    }

    createOpen.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      openCreateDialog();
    });
    // Gemensam dirty-guard (assets/js/dirty-guard.js): Avbryt, klick utanför och Esc frågar när något ändrats.
    const createGuard = window.flowDirtyGuard ? window.flowDirtyGuard.bind(createDialog, { form: createForm, close: closeCreateDialog, closeButtons: '[data-js="reminder-create-close"]' }) : null;
    createDialog.addEventListener('close', () => {
      if (createForm) {
        createForm.reset();
        syncCreateWho();
      }
      setContactError(createDialog.querySelector('[data-js="reminder-create-error"]'), '');
    });
    if (new URLSearchParams(window.location.search).get('ny') === '1') {
      openCreateDialog();
      if (createGuard) {
        createGuard.snapshot(); // ?ny=1: startvärdet efter syncCreateWho
      }
    }
    if (createForm) {
      createForm.querySelectorAll('input[name="company"]').forEach((input) => {
        input.addEventListener('change', syncCreateWho);
      });
      createForm.addEventListener('submit', (event) => {
        event.preventDefault();
        if (createForm._flowBusy) {
          return;
        }
        if (addressInput && titleInput) {
          addressInput.value = String(titleInput.value || '').trim();
        }
        const phoneInput = createForm.querySelector('input[name="phone"]');
        const emailInput = createForm.querySelector('input[name="email"]');
        const createErr = createDialog.querySelector('[data-js="reminder-create-error"]');
        const parsed = normalizeReminderPhone(phoneInput ? phoneInput.value : '');
        bindReminderPhoneWarning(phoneInput);
        if (phoneInput && parsed !== '') {
          phoneInput.value = parsed;
        }
        if (emailInput) {
          emailInput.value = String(emailInput.value || '').trim();
        }
        setContactError(createErr, '');
        const saveBtn = createForm.querySelector('.reminder-create-save');
        const saveLabel = saveBtn ? saveBtn.textContent : '';
        createForm._flowBusy = true;
        if (saveBtn) {
          saveBtn.disabled = true;
          saveBtn.setAttribute('aria-busy', 'true');
          saveBtn.textContent = 'Sparar…';
        }
        postInPlace(createForm).then((data) => {
          closeCreateDialog();
          const flashText = (data && data.flash) ? String(data.flash) : ((data && data.reused) ? 'Befintlig påminnelse.' : 'Sparad.');
          const closedTid = data && data.closed_thread ? String(data.closed_thread) : '';
          const showCreateFlash = () => {
            if (closedTid) {
              showReminderBar(flashText, 6000);
              return;
            }
            showReminderBar(flashText, data && data.reused ? 2800 : 1600);
          };
          if (data && data.reused && !closedTid) {
            showReminderBar('Befintlig påminnelse.', 2800);
          }
          if (data && data.counts) {
            paintReminderCounts(data.counts);
          }
          const createdId = data && (data.id || (data.row && data.row.id));
          if (data && data.shown && data.html && createdId) {
            insertReminderCard(data);
            reminderSoftStamp = '';
            showCreateFlash();
            return;
          }
          if (data && data.next) {
            softNavigateReminders(data.next);
            return;
          }
          showCreateFlash();
        }).catch((error) => {
          if (error && error.message === 'csrf') {
            return;
          }
          setContactError(createErr, (error && error.message) || 'Kunde inte spara.');
        }).finally(() => {
          createForm._flowBusy = false;
          if (saveBtn) {
            saveBtn.disabled = false;
            saveBtn.removeAttribute('aria-busy');
            saveBtn.textContent = saveLabel || 'Spara';
          }
        });
      });
    }
  }
  bindReminderCreate();

  let searchForm = null;
  let searchInput = null;
  let searchClear = null;

  function activeSearchQuery() {
    return String(new URLSearchParams(location.search).get('q') || '').trim();
  }

  function idagLeaveHref() {
    if (searchClear && searchClear.getAttribute('href')) {
      return searchClear.getAttribute('href');
    }
    const today = document.querySelector('.smart-tile.is-today');
    if (today && today.getAttribute('href')) {
      return today.getAttribute('href');
    }
    return location.pathname + '?p=reminders&v=today';
  }

  function syncSearchClear() {
    if (!searchClear || !searchInput) {
      return;
    }
    searchClear.hidden = String(searchInput.value || '').trim() === '';
  }

  function leaveReminderSearch() {
    if (searchInput) {
      searchInput.value = '';
    }
    syncSearchClear();
    if (activeSearchQuery() === '') {
      return;
    }
    softNavigateReminders(idagLeaveHref(), { replace: true, keepFocus: true });
  }

  function reminderSearchHref() {
    const url = new URL(location.href);
    const action = searchForm.getAttribute('action') || '';
    if (action) {
      url.pathname = new URL(action, location.href).pathname;
    }
    // Adressens personval vinner över ett formulär som fortfarande har den inloggade.
    const keepWho = url.searchParams.has('who');
    new FormData(searchForm).forEach((value, key) => {
      if (keepWho && (key === 'who' || key === 'ws')) {
        return;
      }
      url.searchParams.set(key, String(value));
    });
    url.searchParams.set('q', String(searchInput.value || '').trim());
    url.searchParams.delete('intent');
    return url.pathname + url.search;
  }

  const SEARCH_DEBOUNCE_MS = 300;
  let searchTimer = 0;
  let searchComposing = false;

  function runReminderSearch() {
    window.clearTimeout(searchTimer);
    searchTimer = 0;
    const q = String(searchInput.value || '').trim();
    if (q === '') {
      leaveReminderSearch();
      return;
    }
    if (q === activeSearchQuery()) {
      return;
    }
    // Första tecknet blir ett historiksteg, resten ersätter det (bakåt = före sök).
    softNavigateReminders(reminderSearchHref(), { replace: activeSearchQuery() !== '', keepFocus: true });
  }

  function bindReminderSearch() {
    const form = document.querySelector('[data-js="apple-search"]');
    const input = form ? form.querySelector('[data-js="apple-search-q"]') : null;
    if (!form || !input || form._flowSearchBound) {
      return;
    }
    form._flowSearchBound = true;
    searchForm = form;
    searchInput = input;
    searchClear = form.querySelector('[data-js="search-clear"]');
    syncSearchClear();
    searchForm.addEventListener('submit', (event) => {
      event.preventDefault();
      runReminderSearch();
    });
    searchInput.addEventListener('compositionstart', () => {
      searchComposing = true;
      window.clearTimeout(searchTimer);
    });
    searchInput.addEventListener('compositionend', () => {
      searchComposing = false;
      syncSearchClear();
      window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(runReminderSearch, SEARCH_DEBOUNCE_MS);
    });
    searchInput.addEventListener('input', (event) => {
      syncSearchClear();
      if (searchComposing || (event && event.isComposing)) {
        window.clearTimeout(searchTimer);
        return;
      }
      window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(runReminderSearch, SEARCH_DEBOUNCE_MS);
    });
    if (searchClear) {
      searchClear.addEventListener('click', (event) => {
        event.preventDefault();
        window.clearTimeout(searchTimer);
        leaveReminderSearch();
        try {
          searchInput.focus({ preventScroll: true });
        } catch {
          searchInput.focus();
        }
      });
    }
  }
  bindReminderSearch();

  function bindCollapseRow(btn) {
    if (!btn || btn._flowBound) {
      return;
    }
    btn._flowBound = true;
    btn.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      closeOpenReminder();
    });
  }

  function isKontaktRow(link) {
    return !!(link && ((link.closest && link.closest('[data-kt-root]')) || document.body.classList.contains('page-kontakter')));
  }

  /* Inkorgens kort är också a.item-main. Påminnelseklicket får inte svälja dem. */
  function isInkorgRow(link) {
    if (!link) {
      return false;
    }
    if (document.body && document.body.classList.contains('page-inkorg')) {
      return true;
    }
    return !!(link.closest && link.closest('.ix-it, #ix-list'));
  }

  function bindReminderItemMains(scope) {
    const root = scope && scope.querySelectorAll ? scope : document;
    root.querySelectorAll('a.item-main').forEach((link) => {
      if (isKontaktRow(link) || isInkorgRow(link)) {
        return;
      }
      bindItemMain(link);
    });
  }

  function bindItemMain(link) {
    if (!link || link._flowBound) {
      return;
    }
    /* Kontaktlistan och inkorgen använder samma a.item-main. Klicket ska följa href, inte öppna en påminnelserad. */
    if (link.closest('[data-kt-root]') || document.body.classList.contains('page-kontakter') || isInkorgRow(link)) {
      return;
    }
    link._flowBound = true;
    link.addEventListener('click', (event) => {
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      event.preventDefault();
      /* Touch öppnade redan på pointerup; det syntetiska klicket får inte öppna igen. */
      if (link._flowTouchHandled && Date.now() - link._flowTouchHandled < 800) {
        link._flowTouchHandled = 0;
        return;
      }
      openFromLink();
    });
    link.addEventListener('pointerdown', (event) => {
      link._flowFromTouch = event.pointerType === 'touch';
      link._flowDownX = event.clientX;
      link._flowDownY = event.clientY;
    });
    link.addEventListener('mousedown', (event) => {
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      if (event.button !== 0) {
        return;
      }
      if (link._flowFromTouch) {
        return;
      }
      if (event.target && event.target.closest && event.target.closest('input, textarea, select')) {
        return;
      }
      event.preventDefault();
    });
    function openFromLink(extra) {
      const row = link.closest('.apple-list .item');
      if (!row) {
        location.href = link.href;
        return;
      }
      const opts = { href: link.getAttribute('href') || link.href };
      if (extra && extra.touch) {
        opts.touch = true;
      }
      openReminderRow(row, opts);
    }
    link.addEventListener('pointerup', (event) => {
      if (event.pointerType === 'mouse' || (event.button != null && event.button !== 0)) {
        return;
      }
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      const dx = (event.clientX || 0) - (link._flowDownX || 0);
      const dy = (event.clientY || 0) - (link._flowDownY || 0);
      if (link._flowDownX != null && dx * dx + dy * dy > 100) {
        /* Scroll eller drag, inte tryck. Ingen flagga: annars sväljs ett senare klick. */
        return;
      }
      event.preventDefault();
      link._flowTouchHandled = Date.now();
      openFromLink({ touch: true });
    });
  }

  document.querySelectorAll('[data-js="collapse-row"]').forEach(bindCollapseRow);
  bindReminderItemMains(document);

  document.addEventListener('click', function (event) {
    if (!pamDeskOn()) {
      return;
    }
    var t = event.target && event.target.closest ? event.target : null;
    if (t && t.nodeType === 3) {
      t = t.parentNode;
    }
    if (!t || !t.closest) {
      return;
    }
    if (t.closest('a.item-call, a[href^="tel:"], a[href^="mailto:"], button, input, textarea, select, .check-form')) {
      return;
    }
    if (t.closest('.pam-desk-pin')) {
      event.preventDefault();
      event.stopImmediatePropagation();
      return;
    }
    if (t.closest('.pam-mid, .pam-side, .pam-kcard-tab')) {
      return;
    }
    var row = t.closest('.pam-board-list .item');
    if (!row || row.classList.contains('is-open') || t.closest('a.item-main')) {
      return;
    }
    event.preventDefault();
    openReminderRow(row);
  }, true);

  document.addEventListener('pointerdown', (event) => {
    if (!window.matchMedia || !window.matchMedia('(max-width: 480px)').matches) {
      return;
    }
    if (document.body.classList.contains('page-kontakter')) {
      return;
    }
    const target = event.target;
    if (!target || !target.closest) {
      return;
    }
    const field = target.closest('.apple-list .item input, .apple-list .item textarea');
    if (field && !field.closest('.check-form, [data-js="snooze"], [data-js="due"], .item-extra')) {
      const row = field.closest('.apple-list .item');
      if (row && !row.classList.contains('is-open')) {
        openReminderRow(row);
        queueMicrotask(() => {
          if (document.activeElement !== field) {
            try {
              field.focus({ preventScroll: true });
            } catch (e) {
              field.focus();
            }
          }
        });
      }
      return;
    }
    const note = target.closest('.apple-list .item:not(.is-open) .item-stack > .item-note');
    if (!note || target.closest('a, button, input, textarea, select')) {
      return;
    }
    const noteRow = note.closest('.apple-list .item');
    if (!noteRow || noteRow.classList.contains('is-open')) {
      return;
    }
    openReminderRow(noteRow);
    const area = noteRow.querySelector('textarea.item-note');
    if (!area) {
      return;
    }
    queueMicrotask(() => {
      try {
        area.focus({ preventScroll: true });
      } catch (e) {
        area.focus();
      }
    });
  }, true);

  function showReloadNotice() {
    if (document.querySelector('[data-js="session-reload"]')) {
      return;
    }
    const bar = document.createElement('p');
    bar.className = 'flash flash-session';
    bar.setAttribute('data-js', 'session-reload');
    bar.setAttribute('role', 'alert');
    bar.appendChild(document.createTextNode('Ogiltig session. '));
    const link = document.createElement('a');
    link.href = location.pathname + location.search;
    link.textContent = 'Ladda om sidan';
    link.addEventListener('click', (event) => {
      event.preventDefault();
      location.reload();
    });
    bar.appendChild(link);
    const host = document.querySelector('.apple-app') || document.querySelector('main') || document.body;
    host.insertBefore(bar, host.firstChild);
  }

  function postInPlace(form) {
    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    const timer = controller ? window.setTimeout(() => controller.abort(), 15000) : 0;
    return fetch(formPostUrl(form), {
      method: 'POST',
      body: new FormData(form),
      credentials: 'same-origin',
      signal: controller ? controller.signal : undefined,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
        Accept: 'application/json',
      },
    }).then((res) => {
      if (res.status === 419) {
        showReloadNotice();
        throw new Error('csrf');
      }
      if (res.status === 401) {
        throw Object.assign(new Error('Du är utloggad – ladda om sidan.'), { user: true });
      }
      return res.text().then((text) => {
        const raw = String(text || '').replace(/^\uFEFF/, '').trim();
        let data = null;
        if (raw !== '') {
          try {
            data = JSON.parse(raw);
          } catch (parseError) {
            data = null;
          }
        }
        if (!data || typeof data !== 'object' || Array.isArray(data)) {
          throw new Error('Servern svarade inte med ett läsbart svar. Kontrollera listan innan du sparar igen.');
        }
        if (!res.ok || data.ok === false) {
          throw Object.assign(new Error((data && data.error) || 'Kunde inte spara.'), { user: true });
        }
        return data;
      });
    }).catch((error) => {
      if (error && (error.name === 'AbortError' || error.message === 'The user aborted a request.')) {
        throw new Error('Servern svarade inte, kontrollera listan innan du sparar igen.');
      }
      throw error;
    }).finally(() => {
      if (timer) {
        window.clearTimeout(timer);
      }
    });
  }

  function rowInlineForm(from) {
    const row = from && from.closest ? from.closest('.apple-list .item') : null;
    return row ? row.querySelector('[data-js="inline"]') : null;
  }

  function saveInlineForm(form) {
    if (!form) {
      return Promise.resolve();
    }
    const pendingRow = form.closest('.apple-list .item');
    if (pendingRow && pendingRow._flowDonePending) {
      return Promise.resolve();
    }
    if (form._flowSavePromise) {
      return form._flowSavePromise;
    }
    if (!form._flowDirty) {
      return Promise.resolve();
    }
    form._flowDirty = false;
    form._flowSavePromise = postInPlace(form).then(() => {
      showReminderBar('Sparad.', 1600);
    }).catch((error) => {
      form._flowDirty = true;
      if (!error || error.message !== 'csrf') {
        showReminderBar((error && error.message) || 'Kunde inte spara.', 2800);
      }
      throw error;
    }).finally(() => {
      form._flowSavePromise = null;
    });
    return form._flowSavePromise;
  }

  function flushInlineNear(el) {
    return saveInlineForm(rowInlineForm(el)).catch(() => {});
  }

  function bindInPlace(form, onOk, options) {
    const opts = options || {};
    const btn = form.querySelector('button[type="submit"], .tag-chip');
    if (btn) {
      btn.addEventListener('mousedown', (event) => {
        event.preventDefault();
        event.stopPropagation();
      });
    }
    form.addEventListener('click', (event) => {
      event.stopPropagation();
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      event.stopPropagation();
      const rollback = (typeof opts.optimistic === 'function') ? opts.optimistic(form, btn) : null;
      const sent = opts.skipFlush
        ? postInPlace(form)
        : flushInlineNear(form).then(() => postInPlace(form));
      sent.then((data) => {
        onOk(data, btn);
      }).catch((error) => {
        if (typeof rollback === 'function') {
          rollback();
        }
        if (error && error.message === 'csrf') {
          return;
        }
        showReminderBar('Kunde inte spara.', 2800);
      });
    });
  }

  function isTodayView() {
    const params = new URLSearchParams(location.search);
    const v = params.get('v');
    if (String(params.get('q') || '').trim() !== '') {
      return false;
    }
    return v === 'today' || v === null || v === '';
  }

  function leaveTodayRow(row) {
    if (!row) {
      return;
    }
    if (row._flowSnoozeHold && !row._flowSnoozeLeft) {
      return;
    }
    closeReminderInPlace(row);
    row.hidden = true;
    row.style.setProperty('display', 'none', 'important');
  }

  function restoreTodayRow(row) {
    if (!row) {
      return;
    }
    row.hidden = false;
    row.style.removeProperty('display');
  }

  const SNOOZE_LEAVE_MS = (typeof flowSnoozeLeaveMs === 'function') ? flowSnoozeLeaveMs() : 3000;
  const SNOOZE_UNDO_MS = (typeof flowSnoozeUndoMs === 'function') ? flowSnoozeUndoMs() : 6000;
  const SNOOZE_COLLAPSE_MS = 500;
  const snoozeHidden = new Set();
  const snoozeLive = new Map();
  const snoozeUndoStore = new Map();
  let snoozeToast = null;
  let snoozeShiftTimer = 0;

  function snoozeRowId(row) {
    return String((row && row.getAttribute('data-id')) || '');
  }

  /* Listans plats är pinnen på skrivbordet, inte mittenkortet, även efter att pinnen rullat ihop. */
  function snoozeListAnchor(row) {
    const id = snoozeRowId(row);
    const pin = id ? document.querySelector('.pam-board-list .pam-desk-pin[data-desk-pin="' + id + '"]') : null;
    if (pin && pin.parentElement) {
      return pin;
    }
    if (row && row.parentElement && row.closest('.pam-board-list')) {
      return row;
    }
    return null;
  }

  function rememberSnoozePlace(session, anchor) {
    if (!anchor || !anchor.parentElement) {
      return;
    }
    const list = anchor.parentElement;
    session.list = list;
    session.next = anchor.nextSibling;
    const items = [...list.querySelectorAll('.item')];
    session.index = anchor.classList.contains('pam-desk-pin')
      ? items.filter((el) => anchor.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_PRECEDING).length
      : items.indexOf(anchor);
  }

  function rememberSnoozeRow(row) {
    const id = snoozeRowId(row);
    if (!id) {
      return;
    }
    const session = snoozeLive.get(id) || {};
    session.row = row;
    const anchor = snoozeListAnchor(row);
    if (anchor) {
      rememberSnoozePlace(session, anchor);
    } else if (row.parentElement) {
      rememberSnoozePlace(session, row);
    }
    snoozeLive.set(id, session);
  }

  function snoozeHoldActive(row) {
    return !!(row && row._flowSnoozeHold && !row._flowSnoozeLeft);
  }

  /* En sparning som väntar på servern ska inte försvinna i en omritning. */
  function snoozeRowPinned(row) {
    return snoozeHoldActive(row);
  }

  /* Omritning, poll och «förfaller nu» får inte ta bort kortet under de 2 sekunderna. */
  function ensureSnoozeHoldRow(row) {
    if (!snoozeHoldActive(row)) {
      return;
    }
    row.classList.add('is-snooze-hold');
    row.hidden = false;
    if (row.style.display === 'none') {
      row.style.removeProperty('display');
    }
    const id = snoozeRowId(row);
    const session = id ? snoozeLive.get(id) : null;
    const list = (session && session.list && session.list.isConnected)
      ? session.list
      : document.querySelector('.apple-list');
    if (!list || row.isConnected) {
      return;
    }
    const items = [...list.querySelectorAll('.item')];
    const at = session && session.index != null ? session.index : items.length;
    const next = session && session.next && session.next.parentNode === list
      ? session.next
      : (items[at] || null);
    list.insertBefore(row, next);
  }

  function dropSnoozeRow(row) {
    if (!row || (row._flowSnoozeLeft && !row.isConnected)) {
      return;
    }
    const id = snoozeRowId(row);
    let anchor = row.isConnected ? row : null;
    if (id) {
      document.querySelectorAll('.apple-list .item[data-id="' + id + '"]').forEach((node) => {
        if (!anchor && node.isConnected) {
          anchor = node;
        }
      });
    }
    if (row._flowSnoozeLeft && !anchor) {
      return;
    }
    row._flowSnoozeLeaving = true;
    row._flowSnoozeLeft = true;
    row._flowSnoozeHold = false;
    row.classList.remove('is-snooze-hold');
    const placed = anchor || row;
    const wasOpen = row.classList.contains('is-open') || placed.classList.contains('is-open');
    if (id) {
      snoozeHidden.add(id);
      const session = snoozeLive.get(id) || {};
      session.row = row;
      /* Pinnen är listans plats. Mittenkortets förälder får inte skriva över den. */
      const pin = document.querySelector('.pam-board-list .pam-desk-pin[data-desk-pin="' + id + '"]');
      if (pin && pin.parentElement) {
        rememberSnoozePlace(session, pin);
        pin.remove();
      } else if (placed.parentElement && placed.closest('.pam-board-list')) {
        rememberSnoozePlace(session, placed);
      }
      snoozeLive.set(id, session);
      document.querySelectorAll('.apple-list .item[data-id="' + id + '"]').forEach((node) => {
        if (node !== row) {
          node._flowSnoozeLeft = true;
          node.remove();
        }
      });
    }
    if (row.isConnected) {
      row.remove();
    }
    const board = document.querySelector('[data-js="pam-board"]');
    if (board && !board.querySelector('.item.is-open')) {
      board.setAttribute('data-open', '0');
    }
    if (wasOpen) {
      writeOpenParam('');
    }
    if (typeof flowSnoozePointerBlock !== 'function' || flowSnoozePointerBlock('leave')) {
      armSnoozeShift();
    }
    paintReminderGroups();
    restoreReminderFilters();
  }

  function armSnoozeShift() {
    const ms = (typeof flowSnoozeShiftMs === 'function') ? flowSnoozeShiftMs() : 400;
    document.documentElement.classList.add('is-snooze-shift');
    window.clearTimeout(snoozeShiftTimer);
    snoozeShiftTimer = window.setTimeout(() => {
      document.documentElement.classList.remove('is-snooze-shift');
    }, ms);
  }

  function rememberSnoozeUndo(row, fresh) {
    const id = snoozeRowId(row);
    if (!id) {
      return;
    }
    const existing = snoozeUndoStore.get(id);
    if (!fresh && existing) {
      existing.until = Date.now() + SNOOZE_UNDO_MS;
      return;
    }
    const orig = row._flowSnoozeOrig || {};
    const dueRaw = orig.dueAt != null ? String(orig.dueAt) : '';
    const dueAt = (typeof flowSnoozeDueStamp === 'function') ? (flowSnoozeDueStamp(dueRaw) || dueRaw) : dueRaw;
    const completedAt = orig.completedAt != null ? String(orig.completedAt) : '';
    const base = (typeof flowSnoozeUndoRecord === 'function')
      ? flowSnoozeUndoRecord(id, dueAt, completedAt, Date.now())
      : { id, dueAt, completedAt, until: Date.now() + SNOOZE_UNDO_MS };
    snoozeUndoStore.set(id, {
      id: base.id,
      dueAt: base.dueAt,
      completedAt: base.completedAt,
      until: base.until,
      guard: (typeof flowSnoozeGuard === 'function')
        ? flowSnoozeGuard({ epoch: 0, phase: 'idle', original: '', due: '' }, { type: 'hold', due: base.dueAt })
        : { epoch: 0, phase: 'holding', original: base.dueAt, due: base.dueAt, post: '', ignore: false },
    });
  }

  function returnSnoozeRow(row) {
    if (!row) {
      return;
    }
    const id = snoozeRowId(row);
    if (id) {
      snoozeHidden.delete(id);
    }
    row._flowSnoozeLeaving = false;
    row._flowSnoozeLeft = false;
    if (!row.isConnected) {
      const session = id ? snoozeLive.get(id) : null;
      const list = session && session.list && session.list.isConnected
        ? session.list
        : document.querySelector('.apple-list');
      if (list) {
        const next = session && session.next && session.next.parentNode === list ? session.next : null;
        list.insertBefore(row, next);
      }
    }
    if (id) {
      snoozeLive.delete(id);
    }
    paintReminderGroups();
  }

  function snoozeRowBusy(row) {
    return !!(row && (row._flowSnoozeTimer || row._flowSnoozeLeaving || row._flowSnoozeHold));
  }

  function collapseTodayRow(row) {
    if (!row || row._flowSnoozeLeaving) {
      return;
    }
    row._flowSnoozeLeaving = true;
    const parkGen = row._flowParkGen || 0;
    const height = Math.round(row.getBoundingClientRect().height);
    if (height <= 0) {
      if ((row._flowParkGen || 0) === parkGen) {
        leaveTodayRow(row);
      }
      return;
    }
    row.style.boxSizing = 'border-box';
    row.style.overflow = 'hidden';
    row.style.maxHeight = height + 'px';
    void row.offsetHeight;
    row.classList.add('is-snooze-leave');
    row.style.maxHeight = '0';
    const finish = () => {
      if ((row._flowParkGen || 0) !== parkGen || row._flowSnoozeLeft) {
        return;
      }
      row._flowSnoozeLeft = true;
      leaveTodayRow(row);
    };
    row.addEventListener('transitionend', (event) => {
      if (event.target !== row) {
        return;
      }
      if (event.propertyName !== 'max-height' && event.propertyName !== 'opacity') {
        return;
      }
      finish();
    });
    setTimeout(finish, SNOOZE_COLLAPSE_MS + 60);
  }

  /* Kortet rullar ihop (höjden går mot noll) och lämnar sedan listan. */
  function rollUpSnoozeRow(row) {
    if (!row || row._flowSnoozeLeaving) {
      return;
    }
    const id = snoozeRowId(row);
    const session = id ? snoozeLive.get(id) : null;
    const current = (session && session.row && session.row.isConnected) ? session.row : row;
    const gen = current._flowSnoozeGen || 0;
    const height = current.isConnected ? Math.round(current.getBoundingClientRect().height) : 0;
    const done = () => {
      if ((current._flowSnoozeGen || 0) !== gen || current._flowSnoozeLeft) {
        return;
      }
      dropSnoozeRow(current);
    };
    current._flowSnoozeLeaving = true;
    if (height <= 0) {
      done();
      return;
    }
    current.style.boxSizing = 'border-box';
    current.style.overflow = 'hidden';
    current.style.maxHeight = height + 'px';
    void current.offsetHeight;
    current.classList.add('is-snooze-leave');
    current.style.maxHeight = '0';
    rollUpSnoozePin(current);
    let finished = false;
    const finish = () => {
      if (finished) {
        return;
      }
      finished = true;
      done();
    };
    current.addEventListener('transitionend', (event) => {
      if (event.target === current && event.propertyName === 'max-height') {
        finish();
      }
    });
    setTimeout(finish, SNOOZE_COLLAPSE_MS + 60);
  }

  /* Skrivbordets listrad är en pinne. Den rullar ihop samtidigt som kortet,
     så nästa rad glider upp i stället för att hoppa när mitten töms. */
  function rollUpSnoozePin(row) {
    const id = snoozeRowId(row);
    const pin = id ? document.querySelector('.pam-board-list .pam-desk-pin[data-desk-pin="' + id + '"]') : null;
    if (!pin || pin.classList.contains('is-snooze-leave')) {
      return;
    }
    const height = Math.round(pin.getBoundingClientRect().height);
    if (height <= 0) {
      return;
    }
    pin.style.boxSizing = 'border-box';
    pin.style.overflow = 'hidden';
    pin.style.transition = 'max-height 0.5s ease, padding 0.5s ease, opacity 0.5s ease';
    pin.style.maxHeight = height + 'px';
    void pin.offsetHeight;
    pin.classList.add('is-snooze-leave');
    pin.style.maxHeight = '0';
  }

  function failSnoozeSave(row, gen, err) {
    if (!row || (row._flowSnoozeGen || 0) !== gen) {
      return;
    }
    const id = snoozeRowId(row);
    const session = id ? snoozeLive.get(id) : null;
    if (session && session.leaveTimer) {
      clearTimeout(session.leaveTimer);
      session.leaveTimer = 0;
    }
    if (row._flowSnoozeTimer) {
      clearTimeout(row._flowSnoozeTimer);
      row._flowSnoozeTimer = 0;
    }
    const form = row._flowSnoozeForm;
    row._flowSnoozeHold = false;
    row._flowSnoozeOk = false;
    row._flowSnoozeCommitted = false;
    row._flowSnoozeSaveStarted = false;
    row._flowSnoozeSteps = [];
    row._flowSnoozeWant = '';
    if (form) {
      form._flowParkBusy = false;
    }
    returnSnoozeRow(row);
    if (row._flowSnoozeSnap) {
      restorePark(row, row._flowSnoozeSnap);
    }
    const orig = row._flowSnoozeOrig || {};
    if (row._flowSnoozePosted) {
      postDueRaw(row, orig.dueAt != null ? orig.dueAt : '').catch(() => {});
    }
    hideSnoozeStatus(row, true);
    showReminderBar((err && err.user && err.message) || 'Kunde inte spara.', 2800);
  }

  /* Varje tryck sparar den sammanlagda tiden direkt (två 2h = +4 h från tiden
     före första trycket). Kortet ligger ändå kvar 2 s så att 2h går att trycka
     igen; nästa tryck sparar den nya summan. Kön kör ett anrop i taget. */
  function saveSnoozeNow(row, form) {
    const id = snoozeRowId(row);
    const gen = row._flowSnoozeGen || 0;
    row._flowSnoozeSaveStarted = true;
    const parked = id ? snoozeUndoStore.get(id) : null;
    if (parked) {
      parked.saveStarted = true;
    }
    queueSnoozeSave(form, row).catch((err) => {
      failSnoozeSave(row, gen, err);
    });
  }

  /* Lämnar man sidan innan svaret kommit skickas den senaste summan med
     keepalive, så att knuffen inte tappas. */
  function flushSnoozeSaves() {
    snoozeLive.forEach((session) => {
      const row = session && session.row;
      if (!row || !row._flowSnoozeWant || row._flowSnoozeWant === row._flowSnoozeSentTarget) {
        return;
      }
      const form = row.querySelector('[data-js="due"]');
      if (!form || typeof fetch !== 'function') {
        return;
      }
      const body = new FormData(form);
      body.delete('due_at');
      body.delete('completed_at');
      body.set('due_at', row._flowSnoozeWant);
      body.set('keep_clock', '0');
      row._flowSnoozeSentTarget = row._flowSnoozeWant;
      try {
        fetch(reminderPostUrl(form), {
          method: 'POST',
          body,
          credentials: 'same-origin',
          keepalive: true,
          headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
            Accept: 'application/json',
          },
        }).catch(() => {});
      } catch (e) {
        /* Sidan stängs ändå. */
      }
    });
  }

  window.addEventListener('pagehide', flushSnoozeSaves);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
      flushSnoozeSaves();
    }
  });

  function scheduleSnoozeLeave(row) {
    if (!row || row._flowSnoozeLeaving) {
      return;
    }
    const id = snoozeRowId(row);
    const session = snoozeLive.get(id) || {};
    if (session.leaveTimer) {
      clearTimeout(session.leaveTimer);
      session.leaveTimer = 0;
    }
    if (row._flowSnoozeTimer) {
      clearTimeout(row._flowSnoozeTimer);
      row._flowSnoozeTimer = 0;
    }
    if (row._flowSnoozeUndoTimer) {
      clearTimeout(row._flowSnoozeUndoTimer);
      row._flowSnoozeUndoTimer = 0;
    }
    const started = Date.now();
    const by = String(row._flowSnoozeBy || '');
    const wait = SNOOZE_LEAVE_MS;
    const toastMs = SNOOZE_UNDO_MS;
    rememberSnoozeRow(row);
    const armed = snoozeLive.get(id) || session;
    armed.leaveAt = (typeof flowSnoozeLeaveDeadline === 'function')
      ? flowSnoozeLeaveDeadline(started)
      : started + wait;
    armed.row = row;
    snoozeLive.set(id, armed);
    row._flowSnoozeUntil = started + toastMs;
    const toastGen = row._flowSnoozeGen || 0;
    row._flowSnoozeUndoTimer = setTimeout(() => {
      row._flowSnoozeUndoTimer = 0;
      if ((row._flowSnoozeGen || 0) !== toastGen) {
        return;
      }
      hideSnoozeToast();
      const id = snoozeRowId(row);
      const entry = snoozeUndoStore.get(id);
      if (entry && Date.now() >= entry.until) {
        snoozeUndoStore.delete(id);
      }
      const session = snoozeLive.get(id);
      if (session && session.row === row && !row._flowSnoozeTimer) {
        snoozeLive.delete(id);
      }
    }, toastMs);
    const tick = () => {
      row._flowSnoozeTimer = 0;
      const live = snoozeLive.get(id);
      if (live) {
        live.leaveTimer = 0;
      }
      const deadline = live && live.leaveAt ? live.leaveAt : armed.leaveAt;
      const left = deadline - Date.now();
      if (left > 40) {
        const again = setTimeout(tick, left);
        row._flowSnoozeTimer = again;
        if (live) {
          live.leaveTimer = again;
        }
        return;
      }
      const elapsed = Date.now() - started;
      const ready = (typeof flowSnoozeHides === 'function')
        ? flowSnoozeHides(by, elapsed)
        : elapsed >= wait;
      if (!ready) {
        row._flowSnoozeTimer = setTimeout(tick, Math.max(50, wait - elapsed));
        return;
      }
      if (!row._flowSnoozeHold) {
        return;
      }
      /* Sparat redan vid trycket. Här rullar kortet bara ihop och lämnar listan. */
      row._flowSnoozeOk = true;
      restoreReminderFilters();
      rollUpSnoozeRow(row);
    };
    const leaveTimer = setTimeout(tick, wait);
    row._flowSnoozeTimer = leaveTimer;
    armed.leaveTimer = leaveTimer;
  }

  function snoozeFormFor(row, step, fallback) {
    const stepInput = row.querySelector('[data-js="snooze"] input[name="by"][value="' + step + '"]');
    return (stepInput && stepInput.closest('form')) || fallback || null;
  }

  function paintSnoozeSaved(row, data) {
    if (data == null) {
      return false;
    }
    row._flowSnoozePosted = true;
    row._flowSnoozeOk = true;
    if (data.due) {
      paintSnoozeDue(row, data);
    }
    const dueAt = data.row && data.row.due_at ? String(data.row.due_at) : '';
    if (dueAt) {
      row.setAttribute('data-due-at', dueAt);
    }
    paintSnoozeToastFromRow(row, data);
    return data;
  }

  /* Ett anrop med den sammanlagda tiden. Flera snooze-anrop läser samma due_at
     och sista skrivningen vinner med bara +2 h. */
  function postSnoozeTarget(row, dueAt, epoch) {
    const form = row.querySelector('[data-js="due"]');
    if (!form) {
      return Promise.reject(new Error('post'));
    }
    const stamped = (typeof flowSnoozeDueStamp === 'function') ? flowSnoozeDueStamp(dueAt) : String(dueAt || '');
    if (!stamped) {
      return Promise.reject(new Error('post'));
    }
    const sentEpoch = Number(epoch) || 0;
    const parked = snoozeUndoStore.get(snoozeRowId(row));
    const controller = (parked && parked.abort) || row._flowSnoozeAbort || (typeof AbortController === 'function' ? new AbortController() : null);
    if (parked) {
      parked.abort = controller;
      parked.saveSent = true;
    }
    row._flowSnoozeAbort = controller;
    row._flowSnoozeSaveSent = true;
    row._flowSnoozeSentTarget = stamped;
    const body = new FormData(form);
    body.delete('due_at');
    body.set('due_at', stamped);
    body.set('keep_clock', '0');
    /* keepalive: svaret kan komma efter att sidan lämnats; sparningen ska ändå gå fram. */
    return fetch(reminderPostUrl(form), {
      method: 'POST',
      body,
      credentials: 'same-origin',
      keepalive: true,
      signal: controller ? controller.signal : undefined,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
        Accept: 'application/json',
      },
    }).then((res) => res.json().then((data) => {
      if (res.status === 401 || res.status === 419) {
        throw Object.assign(new Error('Du är utloggad – ladda om sidan.'), { user: true });
      }
      if (!res.ok || !data || data.ok === false) {
        throw Object.assign(new Error((data && data.error) || 'Kunde inte spara.'), { user: true });
      }
      const saved = data.row && data.row.due_at != null ? String(data.row.due_at) : '';
      const savedStamp = (typeof flowSnoozeDueStamp === 'function') ? flowSnoozeDueStamp(saved) : saved;
      if (!savedStamp) {
        throw Object.assign(new Error('Tiden ändrades inte.'), { user: true });
      }
      const entry = snoozeUndoStore.get(snoozeRowId(row));
      const liveEpoch = entry && entry.guard ? Number(entry.guard.epoch) : Number(row._flowSnoozeEpoch || 0);
      const decision = (entry && typeof flowSnoozeGuard === 'function')
        ? flowSnoozeGuard(entry.guard || { epoch: liveEpoch, phase: 'inflight', original: entry.dueAt, due: savedStamp }, { type: 'snooze-response', epoch: sentEpoch, due: savedStamp })
        : null;
      if ((decision && decision.ignore) || (typeof flowSnoozeEpochAllows === 'function' && !flowSnoozeEpochAllows(sentEpoch, liveEpoch))) {
        return { ignored: true };
      }
      if (entry && decision) {
        entry.guard = decision;
      }
      return data;
    }));
  }

  function queueSnoozeSave(form, row) {
    const run = () => {
      const controller = typeof AbortController === 'function' ? new AbortController() : null;
      const early = snoozeUndoStore.get(snoozeRowId(row));
      if (early) {
        early.abort = controller;
      }
      row._flowSnoozeAbort = controller;
      if (controller && controller.signal && controller.signal.aborted) {
        return Promise.resolve(null);
      }
      /* Alltid hela summan sedan första trycket, aldrig bara det senaste. */
      const steps = (row._flowSnoozeSteps || []).slice();
      row._flowSnoozeBatch = [];
      const entry = snoozeUndoStore.get(snoozeRowId(row));
      const baseDue = (entry && entry.dueAt) || (row._flowSnoozeOrig && row._flowSnoozeOrig.dueAt) || '';
      const target = (steps.length && typeof flowSnoozeStack === 'function')
        ? flowSnoozeStack(baseDue, steps, new Date())
        : '';
      const anchor = row.querySelector('[data-js="due"]') || form;
      if (!anchor) {
        return Promise.resolve(null);
      }
      return flushInlineNear(anchor).then(() => {
        if (target && target === row._flowSnoozeSentTarget) {
          /* Samma summa är redan skickad (t.ex. med keepalive). */
          return null;
        }
        if (target) {
          const parkedNow = snoozeUndoStore.get(snoozeRowId(row));
          let sentEpoch = parkedNow && parkedNow.guard ? Number(parkedNow.guard.epoch) : 0;
          if (parkedNow && typeof flowSnoozeGuard === 'function') {
            const decision = flowSnoozeGuard(parkedNow.guard || { epoch: 0, phase: 'holding', original: parkedNow.dueAt, due: parkedNow.dueAt }, { type: 'snooze-send', due: target });
            if (decision.ignore || decision.post !== 'snooze') {
              return null;
            }
            parkedNow.guard = decision;
            sentEpoch = decision.epoch;
          }
          return postSnoozeTarget(row, target, sentEpoch).then((data) => {
            if (data && data.ignored) {
              return data;
            }
            const painted = paintSnoozeSaved(row, data);
            if (painted === false) {
              throw new Error('post');
            }
            return painted;
          }).catch((err) => {
            if (err && err.name === 'AbortError') {
              return { ignored: true };
            }
            throw err;
          });
        }
        const forms = [];
        /* Utan sammanlagd tid: skicka bara de steg som inte redan skickats. */
        const relDone = row._flowSnoozeRelDone || 0;
        row._flowSnoozeRelDone = steps.length;
        if (steps.length) {
          steps.slice(relDone).forEach((step) => {
            const stepForm = snoozeFormFor(row, step, form);
            if (stepForm) {
              forms.push(stepForm);
            }
          });
        } else if (form) {
          forms.push(form);
        }
        let chain = Promise.resolve(null);
        forms.forEach((stepForm) => {
          chain = chain.then((prev) => {
            if (prev === false) {
              return false;
            }
            return postInPlace(stepForm).then((data) => paintSnoozeSaved(row, data));
          });
        });
        return chain.then((data) => {
          if (data === false) {
            throw new Error('post');
          }
          return data;
        });
      });
    };
    row._flowSnoozeQueue = Promise.resolve(row._flowSnoozeQueue)
      .catch(() => {})
      .then(run);
    return row._flowSnoozeQueue;
  }

  function paintSnoozeToastFromRow(row, data) {
    const dueAt = data && data.row && data.row.due_at ? String(data.row.due_at) : '';
    const today = data && data.today ? String(data.today) : '';
    if (!dueAt || typeof flowSnoozeDueLabel !== 'function') {
      return;
    }
    const label = flowSnoozeDueLabel(dueAt, today);
    if (!label || !snoozeToast || snoozeToast.hidden) {
      return;
    }
    const id = snoozeRowId(row);
    if (snoozeToast._flowSnoozeId && id && snoozeToast._flowSnoozeId !== id) {
      return;
    }
    const pretty = String((row && row._flowSnoozePretty) || '');
    const text = pretty ? ('Knuffad ' + pretty + ' · ' + label) : label;
    const boxLabel = snoozeToast.querySelector('.item-snooze-status-text');
    if (boxLabel) {
      boxLabel.textContent = text;
    }
  }

  function hideSnoozeToast() {
    if (snoozeToast) {
      snoozeToast.hidden = true;
    }
    document.documentElement.classList.remove('is-snooze-toast-on');
  }

  function hideSnoozeStatus(row, force) {
    if (!force && row && row._flowSnoozeUntil && Date.now() < row._flowSnoozeUntil) {
      return;
    }
    hideSnoozeToast();
    const box = row && row._flowSnoozeStatus;
    if (box && box !== snoozeToast) {
      box.hidden = true;
    }
  }

  function snoozeToastBox() {
    if (snoozeToast && snoozeToast.isConnected) {
      return snoozeToast;
    }
    const box = document.createElement('div');
    box.className = 'item-snooze-status crm-bar is-floating';
    box.setAttribute('role', 'status');
    const label = document.createElement('span');
    label.className = 'item-snooze-status-text crm-bar-text';
    box.addEventListener('pointerdown', (event) => {
      event.stopPropagation();
    });
    box.appendChild(label);
    (document.body || document.documentElement).appendChild(box);
    snoozeToast = box;
    return box;
  }

  function showSnoozeStatus(row, text) {
    const box = snoozeToastBox();
    const id = snoozeRowId(row);
    box._flowSnoozeId = id;
    row._flowSnoozeStatus = box;
    box.style.zIndex = '80';
    box.style.pointerEvents = 'auto';
    box.style.touchAction = 'manipulation';
    const label = box.querySelector('.item-snooze-status-text');
    if (label) {
      label.textContent = text;
    }
    box.hidden = false;
    document.documentElement.classList.add('is-snooze-toast-on');
  }

  function postDueRaw(row, dueAt) {
    const form = row.querySelector('[data-js="due"]');
    if (!form) {
      return Promise.resolve();
    }
    const body = new FormData(form);
    const stamped = (typeof flowSnoozeDueStamp === 'function') ? flowSnoozeDueStamp(dueAt) : String(dueAt || '');
    body.delete('due_at');
    body.delete('completed_at');
    body.set('due_at', stamped !== '' ? stamped : (dueAt == null ? '' : String(dueAt)));
    body.set('keep_clock', '0');
    return fetch(formPostUrl(form), {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
        Accept: 'application/json',
      },
    }).then((res) => {
      if (!res.ok) {
        throw new Error('post');
      }
    });
  }

  let flowTagPointerAt = 0;

  function bindTagForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    const btn = form.querySelector('button[type="submit"], .tag-chip');
    if (btn) {
      btn.addEventListener('mousedown', (event) => {
        flowTagPointerAt = Date.now();
        event.stopPropagation();
      });
    }
    form.addEventListener('click', (event) => {
      event.stopPropagation();
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      event.stopPropagation();
      if (!btn || form._flowTagBusy) {
        return;
      }
      const wasOn = btn.classList.contains('is-on');
      const row = form.closest('.apple-list .item');
      const rowWasHidden = !!(row && row.hidden);
      const tagInput = form.querySelector('input[name="tag"]');
      const tagName = tagInput ? String(tagInput.value || '') : '';
      const tagMode = new URLSearchParams(location.search).get('tag') || 'none';
      const turningOn = !wasOn;
      const wouldHide = turningOn && isTodayView() && (tagMode === 'none' || tagMode === '' || (tagMode !== 'all' && tagMode !== tagName));
      btn.classList.toggle('is-on');
      form._flowTagBusy = true;
      flushInlineNear(form).then(() => postInPlace(form)).then((data) => {
        form._flowTagBusy = false;
        if (data && data.warn) {
          showReminderBar(String(data.warn), 6000);
        }
        if (wouldHide && tagName && row) {
          closeReminderInPlace(row);
          collapseTodayRow(row);
          window.setTimeout(paintReminderGroups, SNOOZE_COLLAPSE_MS + 120);
          if (typeof window.__flowSoftSyncReminders === 'function') {
            window.setTimeout(() => window.__flowSoftSyncReminders('force'), SNOOZE_COLLAPSE_MS + 200);
          }
        }
      }).catch((error) => {
        form._flowTagBusy = false;
        btn.classList.toggle('is-on', wasOn);
        if (row && !rowWasHidden) {
          restoreTodayRow(row);
        }
        if (error && error.message === 'csrf') {
          return;
        }
        showReminderBar((error && error.message) || 'Kunde inte spara.', 2800);
      });
    });
  }

  document.querySelectorAll('[data-js="tag"]').forEach(bindTagForm);

  function writeDueChip(el, label) {
    const text = String(label || '');
    if (!el.closest('.item-shut-meta')) {
      el.textContent = text;
      return;
    }
    const match = text.match(/^(.*?)(\s\d{2}:\d{2})$/);
    if (!match) {
      el.textContent = text;
      return;
    }
    el.textContent = '';
    el.appendChild(document.createTextNode(match[1]));
    const clock = document.createElement('span');
    clock.className = 'item-due-clock';
    clock.textContent = match[2];
    el.appendChild(clock);
  }

  function shutDueText(data, chipLabel) {
    const raw = data && data.due_value ? String(data.due_value).slice(0, 10) : '';
    const parts = raw.match(/^(\d{4})-(\d{2})-(\d{2})$/);
    const clock = String(chipLabel || '').match(/(\d{2}:\d{2})$/);
    const date = parts
      ? String(Number(parts[3])) + '/' + String(Number(parts[2]))
      : String(chipLabel || '').replace(/\s\d{2}:\d{2}$/, '');
    return clock ? date + ' ' + clock[1] : date;
  }

  function paintSnoozeDue(row, data) {
    const chipLabel = data && data.due;
    const footLabel = (data && data.due_contact) || chipLabel;
    if (!row || !chipLabel) {
      return;
    }
    const due = row.querySelector('.due');
    if (due) {
      due.textContent = chipLabel;
      due.classList.toggle('is-empty', !chipLabel);
    }
    row.querySelectorAll('.item-due-chip').forEach((el) => {
      writeDueChip(el, el.closest('.item-shut-meta') ? shutDueText(data, chipLabel) : chipLabel);
    });
    const dueBox = row.querySelector('.item-due');
    if (dueBox) {
      dueBox.classList.toggle('is-late', !!data.due_late);
    }
    const pinId = snoozeRowId(row);
    const pin = pinId ? document.querySelector('.pam-board-list .pam-desk-pin[data-desk-pin="' + pinId + '"]') : null;
    if (pin && chipLabel) {
      pin.querySelectorAll('.pam-ix-dt, .pam-desk-pin-due, .item-due-chip').forEach((el) => {
        el.textContent = chipLabel;
      });
    }
    const input = row.querySelector('.due-input');
    if (input && data.due_value) {
      if (input.type !== 'date') {
        input.type = 'date';
      }
      const dateValue = String(data.due_value).slice(0, 10);
      const dueForm = input.closest('[data-js="due"]');
      if (dueForm && typeof dueForm._flowCommitDue === 'function') {
        dueForm._flowCommitDue(dateValue);
      } else {
        input.value = dateValue;
      }
    }
    if (!footLabel) {
      return;
    }
    const extra = row.querySelector('.item-extra') || row;
    let box = extra.querySelector('.item-created');
    if (!box) {
      const foot = extra.querySelector('.item-foot') || extra;
      box = document.createElement('p');
      box.className = 'item-created';
      foot.appendChild(box);
    }
    box.hidden = false;
    let dueLabel = box.querySelector('.item-due-label');
    if (!dueLabel) {
      dueLabel = document.createElement('span');
      dueLabel.className = 'item-due-label';
      dueLabel.setAttribute('aria-label', 'Kontaktas');
      box.appendChild(dueLabel);
    }
    dueLabel.textContent = footLabel;
  }

  function capturePark(row) {
    return {
      dues: [...row.querySelectorAll('.due')].map((el) => ({
        text: el.textContent,
        empty: el.classList.contains('is-empty'),
      })),
      chips: [...row.querySelectorAll('.item-due-chip')].map((el) => el.textContent),
      late: !!(row.querySelector('.item-due') && row.querySelector('.item-due').classList.contains('is-late')),
      input: row.querySelector('.due-input') ? row.querySelector('.due-input').value : '',
      dueAt: row.getAttribute('data-due-at') || '',
      completedAt: row.getAttribute('data-completed-at') || '',
      hidden: row.hidden,
      display: row.style.display,
      maxHeight: row.style.maxHeight,
      overflow: row.style.overflow,
      boxSizing: row.style.boxSizing,
      className: row.className,
    };
  }

  function restorePark(row, snap) {
    row._flowParkGen = (row._flowParkGen || 0) + 1;
    row.querySelectorAll('.due').forEach((el, index) => {
      const one = snap.dues[index];
      if (!one) {
        return;
      }
      el.textContent = one.text;
      el.classList.toggle('is-empty', one.empty);
    });
    row.querySelectorAll('.item-due-chip').forEach((el, index) => {
      if (snap.chips[index] != null) {
        writeDueChip(el, snap.chips[index]);
      }
    });
    const dueBox = row.querySelector('.item-due');
    if (dueBox) {
      dueBox.classList.toggle('is-late', snap.late);
    }
    const input = row.querySelector('.due-input');
    if (input) {
      input.value = snap.input;
    }
    if (snap.dueAt) {
      row.setAttribute('data-due-at', snap.dueAt);
    } else {
      row.removeAttribute('data-due-at');
    }
    if (snap.completedAt) {
      row.setAttribute('data-completed-at', snap.completedAt);
    } else {
      row.setAttribute('data-completed-at', '');
    }
    row.className = snap.className;
    row.hidden = snap.hidden;
    row.style.display = snap.display;
    row.style.maxHeight = snap.maxHeight;
    row.style.overflow = snap.overflow;
    row.style.boxSizing = snap.boxSizing;
    row._flowSnoozeLeaving = false;
    row._flowSnoozeLeft = false;
    row._flowSnoozeOk = false;
    if (row._flowSnoozeTimer) {
      clearTimeout(row._flowSnoozeTimer);
      row._flowSnoozeTimer = 0;
    }
  }

  /* «4h» efter två 2h, «2h + 2d» blandat. Samma ord som knapparna. */
  function snoozeStepsText(steps) {
    const count = { '2h': 0, '2d': 0, '1w': 0 };
    (steps || []).forEach((step) => {
      if (Object.prototype.hasOwnProperty.call(count, step)) {
        count[step] += 1;
      }
    });
    const parts = [];
    if (count['2h']) {
      parts.push((count['2h'] * 2) + 'h');
    }
    if (count['2d']) {
      parts.push((count['2d'] * 2) + 'd');
    }
    if (count['1w']) {
      parts.push(count['1w'] + 'v');
    }
    return parts.join(' + ');
  }

  function bindSnoozeForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    const btn = form.querySelector('button[type="submit"]');
    if (btn) {
      btn.addEventListener('mousedown', (event) => {
        event.stopPropagation();
      });
      btn.addEventListener('pointerdown', (event) => {
        if (event.pointerType === 'mouse' && event.button !== 0) {
          return;
        }
        event.stopPropagation();
        btn._flowSnoozePtr = event.pointerId;
      });
      btn.addEventListener('pointercancel', () => {
        btn._flowSnoozePtr = null;
      });
      btn.addEventListener('pointerup', (event) => {
        if (btn._flowSnoozePtr !== event.pointerId) {
          return;
        }
        btn._flowSnoozePtr = null;
        if (event.pointerType === 'mouse' && event.button !== 0) {
          return;
        }
        event.preventDefault();
        event.stopPropagation();
        if (!acceptSnoozeGesture('pointerup')) {
          return;
        }
        applySnoozeTap();
      });
    }
    function acceptSnoozeGesture(eventName) {
      if (typeof flowSnoozeTapCounts !== 'function') {
        return eventName === 'submit';
      }
      const verdict = flowSnoozeTapCounts(form._flowSnoozeTap, eventName, Date.now());
      form._flowSnoozeTap = verdict.state;
      return !!verdict.count;
    }
    function applySnoozeTap() {
      const row = form.closest('.apple-list .item');
      if (!row || row._flowSnoozeLeaving) {
        return;
      }
      const byInput = form.querySelector('input[name="by"]');
      const by = byInput ? String(byInput.value || '') : '';
      if (by !== '2h' && by !== '2d' && by !== '1w') {
        return;
      }
      pinReminderFilters();
      const continuing = !!(row._flowSnoozeHold && row._flowSnoozeSnap);
      if (!continuing) {
        row._flowSnoozeSteps = [];
        row._flowSnoozeDueRaw = row.getAttribute('data-due-at') || '';
        row._flowSnoozeGen = (row._flowSnoozeGen || 0) + 1;
        const snap = capturePark(row);
        row._flowSnoozeOrig = {
          dueAt: snap.dueAt,
          completedAt: snap.completedAt,
        };
        row._flowSnoozeSnap = snap;
        row._flowSnoozePosted = false;
        row._flowSnoozeSaveStarted = false;
        row._flowSnoozeOk = false;
        row._flowSnoozeWant = '';
        row._flowSnoozeSentTarget = '';
        row._flowSnoozeRelDone = 0;
        rememberSnoozeUndo(row, true);
      } else {
        rememberSnoozeUndo(row, false);
      }
      row._flowSnoozeHold = true;
      row._flowSnoozeBy = by;
      row._flowSnoozeSteps = row._flowSnoozeSteps || [];
      row._flowSnoozeSteps.push(by);
      const baseDue = (row._flowSnoozeOrig && row._flowSnoozeOrig.dueAt) || row._flowSnoozeDueRaw || '';
      const stacked = (typeof flowSnoozeStack === 'function')
        ? flowSnoozeStack(baseDue, row._flowSnoozeSteps, new Date())
        : '';
      const advanced = (typeof flowSnoozeAdvance === 'function')
        ? flowSnoozeAdvance(by, new Date(), row._flowSnoozeDueRaw || baseDue)
        : null;
      const stamp = stacked || (advanced && advanced.stamp) || '';
      let label = advanced && advanced.label ? advanced.label : '';
      if (stamp && (by === '2d' || by === '1w')) {
        label = Number(stamp.slice(8, 10)) + '/' + Number(stamp.slice(5, 7));
      } else if (by === '2h' && stamp && typeof flowSnoozeDueLabel === 'function') {
        const today = (typeof flowStockholmToday === 'function') ? flowStockholmToday(new Date()) : '';
        const fromStack = flowSnoozeDueLabel(stamp, today);
        if (fromStack) {
          label = fromStack;
        }
      }
      if (!label && typeof flowParkDueLabel === 'function') {
        label = flowParkDueLabel(by, new Date(), row._flowSnoozeDueRaw || '');
      }
      if (stamp) {
        row._flowSnoozeDueRaw = stamp;
        row._flowSnoozeWant = stacked || '';
        row.setAttribute('data-due-at', stamp);
      }
      if (label) {
        paintSnoozeDue(row, {
          due: label,
          due_contact: label,
          due_late: false,
          due_value: stamp ? stamp.slice(0, 10) : (advanced && advanced.date ? advanced.date : ''),
        });
      }
      const pretty = snoozeStepsText(row._flowSnoozeSteps) || (btn ? String(btn.textContent || '').trim() : by);
      row._flowSnoozePretty = pretty;
      showSnoozeStatus(row, 'Knuffad ' + pretty);
      row._flowSnoozeForm = form;
      scheduleSnoozeLeave(row);
      ensureSnoozeHoldRow(row);
      saveSnoozeNow(row, form);
      restoreReminderFilters();
    }
    form.addEventListener('click', (event) => {
      event.stopPropagation();
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      event.stopPropagation();
      if (!acceptSnoozeGesture('submit')) {
        return;
      }
      applySnoozeTap();
    });
  }

  document.querySelectorAll('[data-js="snooze"]').forEach(bindSnoozeForm);

  function paintWho(row, btn) {
    const wanted = btn ? String(btn.textContent || '').replace(/\s+/g, ' ').trim() : '';
    const roots = [];
    const push = (node) => {
      if (node && roots.indexOf(node) === -1) {
        roots.push(node);
      }
    };
    push(row);
    push(currentOpenRow());
    document.querySelectorAll('[data-js="pam-side-body"]').forEach(push);
    roots.forEach((root) => {
      root.querySelectorAll('.item-who-chip').forEach((chip) => {
        const label = String(chip.textContent || '').replace(/\s+/g, ' ').trim();
        const on = !!btn && (chip === btn || (wanted !== '' && label === wanted));
        chip.classList.toggle('is-on', on);
        chip.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    });
  }

  function bindWhoForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    const btn = form.querySelector('button[type="submit"], .item-who-chip');
    function postWho() {
      const row = form.closest('.apple-list .item') || currentOpenRow() || form.closest('.pam-side');
      if (!row || !btn || form._flowWhoBusy || btn.classList.contains('is-on')) {
        return;
      }
      const prev = row.querySelector('.item-who-chip.is-on');
      paintWho(row, btn);
      form._flowWhoBusy = true;
      flushInlineNear(form).then(() => postInPlace(form)).then(() => {
        form._flowWhoBusy = false;
      }).catch(() => {
        form._flowWhoBusy = false;
        paintWho(row, prev);
        showReminderBar('Kunde inte spara.', 2800);
      });
    }
    if (btn) {
      btn.addEventListener('mousedown', (event) => {
        event.stopPropagation();
      });
      btn.addEventListener('pointerdown', (event) => {
        if (event.pointerType === 'mouse' && event.button !== 0) {
          return;
        }
        event.stopPropagation();
        btn._flowWhoPtr = event.pointerId;
      });
      btn.addEventListener('pointercancel', () => {
        btn._flowWhoPtr = null;
      });
      // Touch avbryter klicket om mousedown stoppas. Samma väg som knuffen: skicka på pointerup.
      btn.addEventListener('pointerup', (event) => {
        if (btn._flowWhoPtr !== event.pointerId) {
          return;
        }
        btn._flowWhoPtr = null;
        if (event.pointerType === 'mouse' && event.button !== 0) {
          return;
        }
        event.preventDefault();
        event.stopPropagation();
        postWho();
      });
    }
    form.addEventListener('click', (event) => {
      event.stopPropagation();
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      event.stopPropagation();
      postWho();
    });
  }

  function pamListNextItem(list, id) {
    if (!list || !id) {
      return null;
    }
    const nodes = Array.prototype.slice.call(list.children || []);
    let at = -1;
    for (let i = 0; i < nodes.length; i++) {
      const el = nodes[i];
      if (!el || !el.getAttribute) {
        continue;
      }
      const pin = el.getAttribute('data-desk-pin') || '';
      const rowId = el.getAttribute('data-id') || '';
      if (pin === id || (el.classList && el.classList.contains('item') && rowId === id)) {
        at = i;
        break;
      }
    }
    function itemFrom(el) {
      if (!el || !el.classList) {
        return null;
      }
      if (el.classList.contains('item') && (el.getAttribute('data-id') || '') !== id) {
        return el;
      }
      if (!el.classList.contains('pam-desk-pin')) {
        return null;
      }
      const nid = el.getAttribute('data-desk-pin') || '';
      if (nid === '' || nid === id) {
        return null;
      }
      return document.querySelector('.apple-list .item[data-id="' + nid + '"]');
    }
    if (at < 0) {
      return null;
    }
    for (let i = at + 1; i < nodes.length; i++) {
      const hit = itemFrom(nodes[i]);
      if (hit) {
        return hit;
      }
    }
    for (let i = at - 1; i >= 0; i--) {
      const hit = itemFrom(nodes[i]);
      if (hit) {
        return hit;
      }
    }
    return null;
  }

  function bindTrashForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    form.addEventListener('submit', (event) => {
      if (event.defaultPrevented) {
        return;
      }
      event.preventDefault();
      event.stopPropagation();
      const row = form.closest('.apple-list .item');
      if (!row || form._flowTrashBusy) {
        return;
      }
      const id = row.getAttribute('data-id') || '';
      const board = (row.closest && row.closest('[data-js="pam-board"]')) || document.querySelector('[data-js="pam-board"]');
      const list = board ? board.querySelector('.pam-board-list .apple-list') : row.parentNode;
      const next = pamListNextItem(list, id);
      const head = document.querySelector('.crm-section-head strong');
      const headBefore = head ? parseInt(head.textContent, 10) : NaN;
      form._flowTrashBusy = true;
      postInPlace(form).then((data) => {
        const pin = list && id ? list.querySelector('.pam-desk-pin[data-desk-pin="' + id + '"]') : null;
        if (pin) {
          let group = pin.previousElementSibling;
          while (group && !(group.classList && group.classList.contains('crm-group'))) {
            group = group.previousElementSibling;
          }
          const strong = group ? group.querySelector('strong') : null;
          if (strong) {
            const n = parseInt(strong.textContent, 10);
            if (n > 0) {
              strong.textContent = String(n - 1);
            }
          }
          pin.remove();
        }
        if (row.parentNode) {
          row.remove();
        }
        if (list) {
          const total = parseInt(list.getAttribute('data-total') || '0', 10);
          if (total > 0) {
            list.setAttribute('data-total', String(total - 1));
          }
        }
        if (data && data.counts) {
          paintReminderCounts(data.counts);
        }
        if (head && headBefore > 0) {
          head.textContent = String(headBefore - 1);
        }
        if (next && document.body.contains(next)) {
          openReminderRow(next, { history: false });
          return;
        }
        if (board) {
          board.setAttribute('data-open', '0');
          const slot = board.querySelector('[data-js="pam-mid-list"]');
          if (slot) {
            slot.textContent = '';
          }
          pamDeskEnsureTop(board);
        }
      }).catch((err) => {
        form._flowTrashBusy = false;
        showReminderBar((err && err.message) || 'Kunde inte radera.', 2800);
      });
    });
  }

  function bindToggleTags(btn) {
    if (!btn || btn._flowBound) {
      return;
    }
    btn._flowBound = true;
    btn.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      const foot = btn.closest('.item-foot');
      const panel = foot ? foot.querySelector('.item-more-panel') : null;
      if (!panel) {
        return;
      }
      const open = panel.hasAttribute('hidden');
      if (open) {
        panel.removeAttribute('hidden');
      } else {
        panel.setAttribute('hidden', '');
      }
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      const label = btn.querySelector('span');
      if (label) {
        label.textContent = open ? 'Visa mindre' : 'Visa mer';
      }
      /* ≤ 600 px laddas kundkortet först när man trycker på «Visa kontaktkort» (bindShowKk). 601–919 px som förut. */
      if (open && !window.matchMedia('(max-width: 600px)').matches) {
        loadItemKk(foot.querySelector('[data-js="item-kk"]'));
      }
    });
  }

  /* Mobil ≤ 600 px: «Visa kontaktkort» fäller ut och läser samma kundkort som loadItemKk. Inget anrop före trycket. */
  function bindShowKk(btn) {
    if (!btn || btn._flowBound) {
      return;
    }
    btn._flowBound = true;
    btn.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      const foot = btn.closest('.item-foot');
      const slot = foot ? foot.querySelector('[data-js="item-kk"]') : null;
      if (!slot) {
        return;
      }
      const show = !slot.classList.contains('is-kk-open');
      slot.classList.toggle('is-kk-open', show);
      btn.setAttribute('aria-expanded', show ? 'true' : 'false');
      const label = btn.querySelector('span');
      if (label) {
        label.textContent = show ? 'Dölj kontaktkort' : 'Visa kontaktkort';
      }
      if (show) {
        loadItemKk(slot);
      }
    });
  }

  /* Mobil (under 920 px): kundkortet ligger under Visa mer i den öppna påminnelsen. Samma block som lagret på dator (intent=side). */
  function loadItemKk(slot) {
    var body = slot ? slot.querySelector('[data-js="item-kk-body"]') : null;
    var id = slot ? (slot.getAttribute('data-id') || '') : '';
    if (!body || !id || !window.matchMedia('(max-width: 919px)').matches) {
      return;
    }
    if (body.getAttribute('data-loaded') === '1' || body.getAttribute('data-loading') === '1') {
      return;
    }
    var u;
    try {
      u = new URL(location.href);
    } catch (err) {
      return;
    }
    u.searchParams.set('intent', 'side');
    u.searchParams.set('open', id);
    u.searchParams.delete('_t');
    body.setAttribute('data-loading', '1');
    body.innerHTML = '<p class="pam-side-muted">Läser…</p>';
    fetch(u.pathname + u.search, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (res) {
      return res.json();
    }).then(function (data) {
      if (!data || data.ok !== true) {
        throw new Error('side');
      }
      body.innerHTML = data.html || '';
      body.setAttribute('data-loaded', '1');
    }).catch(function () {
      body.innerHTML = '<p class="pam-side-muted">Kunde inte läsa kundkortet.</p>';
    }).then(function () {
      body.removeAttribute('data-loading');
    });
  }

  function bindFlagForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    bindInPlace(form, (data) => {
      const row = form.closest('.apple-list .item');
      const on = !!(data && data.row && (data.row.flagged === true || data.row.flagged === 1 || data.row.flagged === '1'));
      if (row) {
        row.classList.toggle('is-flagged', on);
        row.querySelectorAll('.flag-btn').forEach((btn) => {
          btn.classList.toggle('is-on', on);
          btn.setAttribute('aria-label', on ? 'Ta bort flagga' : 'Flagga');
        });
      }
    }, { skipFlush: true });
  }

  document.querySelectorAll('[data-js="who"]').forEach(bindWhoForm);
  document.querySelectorAll('[data-js="toggle-tags"]').forEach(bindToggleTags);
  document.querySelectorAll('[data-js="show-kk"]').forEach(bindShowKk);
  document.querySelectorAll('[data-js="reminder-trash"]').forEach(bindTrashForm);
  document.querySelectorAll('[data-js="flag"]').forEach(bindFlagForm);

  function hideFlowNavSpinner() {
    const overlay = document.getElementById('flow-nav-spinner');
    if (overlay) {
      window.clearTimeout(overlay._flowTimer);
      overlay.hidden = true;
    }
    document.documentElement.classList.remove('is-nav-loading');
  }

  function showFlowNavSpinner(label, onCancel) {
    let overlay = document.getElementById('flow-nav-spinner');
    if (!overlay) {
      overlay = document.createElement('div');
      overlay.id = 'flow-nav-spinner';
      overlay.className = 'flow-nav-spinner';
      overlay.setAttribute('role', 'status');
      overlay.innerHTML = '<div class="flow-nav-spinner-card"><span class="flow-nav-spinner-ring" aria-hidden="true"></span><span class="flow-nav-spinner-label"></span><button type="button" class="flow-nav-spinner-cancel tap44">Avbryt</button></div>';
      document.body.appendChild(overlay);
    }
    const text = overlay.querySelector('.flow-nav-spinner-label');
    if (text) {
      text.textContent = label || 'Laddar…';
    }
    let cancel = overlay.querySelector('.flow-nav-spinner-cancel');
    if (!cancel) {
      const card = overlay.querySelector('.flow-nav-spinner-card') || overlay;
      cancel = document.createElement('button');
      cancel.type = 'button';
      cancel.className = 'flow-nav-spinner-cancel tap44';
      cancel.textContent = 'Avbryt';
      card.appendChild(cancel);
    }
    if (cancel) {
      cancel.onclick = (event) => {
        event.preventDefault();
        event.stopPropagation();
        hideFlowNavSpinner();
        if (typeof onCancel === 'function') {
          onCancel();
        }
      };
    }
    overlay.hidden = false;
    document.documentElement.classList.add('is-nav-loading');
    window.clearTimeout(overlay._flowTimer);
    overlay._flowTimer = window.setTimeout(() => {
      hideFlowNavSpinner();
      if (typeof onCancel === 'function') {
        onCancel();
      }
      showReminderBar('Det tog för lång tid. Försök igen.', 3200);
    }, 20000);
  }

  function bindReminderBook(link) {
    if (!link || link._flowBound) {
      return;
    }
    link._flowBound = true;
    link.addEventListener('click', () => {
      showFlowNavSpinner('Öppnar kalender…');
    });
  }

  function askVunnenDrop() {
    return new Promise((resolve) => {
      const overlay = document.createElement('div');
      overlay.className = 'flow-vunnen-ask';
      overlay.setAttribute('role', 'dialog');
      overlay.setAttribute('aria-modal', 'true');
      overlay.setAttribute('aria-labelledby', 'flow-vunnen-ask-title');
      overlay.innerHTML = '<div class="flow-vunnen-ask-card"><p id="flow-vunnen-ask-title">#vunnen tas bort. Order, Lantmäteriet-uppgifter och bokning står kvar om du behåller dem.</p><div class="flow-vunnen-ask-actions"><button type="button" class="flow-vunnen-ask-keep">Behåll</button><button type="button" class="flow-vunnen-ask-drop">Ta bort</button></div></div>';
      const finish = (choice) => {
        document.removeEventListener('keydown', onKey);
        overlay.remove();
        resolve(choice);
      };
      const onKey = (event) => {
        if (event.key === 'Escape') {
          event.preventDefault();
          finish('abort');
        }
      };
      overlay.addEventListener('click', (event) => {
        if (event.target === overlay) {
          finish('abort');
        }
      });
      overlay.querySelector('.flow-vunnen-ask-keep').addEventListener('click', () => finish('keep'));
      overlay.querySelector('.flow-vunnen-ask-drop').addEventListener('click', () => finish('drop'));
      document.body.appendChild(overlay);
      document.addEventListener('keydown', onKey);
      const keep = overlay.querySelector('.flow-vunnen-ask-keep');
      if (keep) {
        keep.focus();
      }
    });
  }

  function paintVunnenRefusal(form, message) {
    const text = String(message || '').trim();
    if (!form || text === '') {
      return;
    }
    let note = form.querySelector('.vunnen-need');
    if (!note) {
      note = document.createElement('p');
      note.className = 'vunnen-need';
      form.appendChild(note);
    }
    note.hidden = false;
    note.removeAttribute('hidden');
    note.setAttribute('role', 'alert');
    note.textContent = '';
    note.textContent = text;
    form.setAttribute('data-vunnen-need', text);
  }

  function bindVunnenForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      event.stopPropagation();
      if (form.getAttribute('data-busy') === '1' || form.getAttribute('data-ask') === '1') {
        return;
      }
      const btn = form.querySelector('.tag-chip');
      const turningOff = !!(btn && btn.classList.contains('is-on'));
      const needText = form.getAttribute('data-vunnen-need')
        || ((form.querySelector('.vunnen-need') || {}).textContent || '');
      const vunnenPlan = (typeof flowVunnenClickPlan === 'function')
        ? flowVunnenClickPlan(needText, turningOff)
        : { action: turningOff ? 'ask' : 'purchase' };
      if (vunnenPlan.action === 'message') {
        const refusal = String(vunnenPlan.message || 'Ordern skapades inte.');
        paintVunnenRefusal(form, refusal);
        showReminderBar(refusal, 6000);
        return;
      }
      const startSend = (dropRelated) => {
      form.setAttribute('data-busy', '1');
      if (btn) {
        btn.setAttribute('aria-busy', 'true');
        btn.disabled = true;
      }
      let ctrl = null;
      const release = () => {
        form.removeAttribute('data-busy');
        if (btn) {
          btn.removeAttribute('aria-busy');
          btn.disabled = false;
        }
        hideFlowNavSpinner();
      };
      if (!turningOff && typeof AbortController === 'function') {
        ctrl = new AbortController();
        showFlowNavSpinner('Hämtar fastighet och ägare från Lantmäteriet…', () => {
          if (ctrl) {
            ctrl.abort();
          }
          release();
        });
      }
      const body = new FormData(form);
      if (turningOff) {
        body.set('drop_related', dropRelated ? '1' : '0');
      }
      const sent = fetch(formPostUrl(form), {
        method: 'POST',
        body,
        credentials: 'same-origin',
        signal: ctrl ? ctrl.signal : undefined,
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
          Accept: 'application/json',
        },
      }).then((res) => {
        if (res.status === 419) {
          showReloadNotice();
          throw new Error('csrf');
        }
        return res.json().catch(() => ({})).then((data) => {
          if (!res.ok || data.ok === false) {
            throw new Error((data && data.error) || 'Kunde inte spara.');
          }
          return data;
        });
      });
      sent.then((data) => {
        release();
        if (btn) {
          btn.classList.toggle('is-on', !turningOff);
        }
        if (data && data.warn) {
          showReminderBar(String(data.warn), 6000);
        }
        if (data && data.next) {
          location.href = String(data.next);
        }
      }).catch((error) => {
        if (error && error.name === 'AbortError') {
          return;
        }
        release();
        if (error && error.message === 'csrf') {
          return;
        }
        const refusal = (error && error.message) || 'Kunde inte spara.';
        paintVunnenRefusal(form, refusal);
        showReminderBar(refusal, 6000);
      });
      };
      if (!turningOff) {
        startSend(false);
        return;
      }
      form.setAttribute('data-ask', '1');
      askVunnenDrop().then((choice) => {
        form.removeAttribute('data-ask');
        if (choice === 'abort') {
          return;
        }
        startSend(choice === 'drop');
      });
    });
  }

  function tapTotalLabel(rec, total) {
    const mail = parseInt(rec.mailat, 10) || 0;
    if (mail === total) {
      return total + ' mail';
    }
    const names = [['ringt', 'ringda'], ['pratat', 'samtal'], ['mailat', 'mail'], ['smsat', 'sms']];
    const parts = [];
    names.forEach((pair) => {
      const n = parseInt(rec[pair[0]], 10) || 0;
      if (n > 0) {
        parts.push(n + ' ' + pair[1]);
      }
    });
    return parts.join(', ') || (total + ' kontakter');
  }

  function paintTapResponse(form, data) {
      const row = form.closest('.apple-list .item');
      const rec = data && data.row ? data.row : null;
      if (!row || !rec) {
        return;
      }
      ['ringt', 'pratat', 'mailat', 'smsat'].forEach((key) => {
        const n = row.querySelector('[data-tap="' + key + '"]');
        if (!n) {
          return;
        }
        const count = parseInt(rec[key], 10) || 0;
        n.textContent = count > 0 ? String(count) : '';
        n.hidden = count <= 0;
      });
      const total = data && typeof data.tap_total === 'number'
        ? data.tap_total
        : ['ringt', 'pratat', 'mailat', 'smsat'].reduce((sum, key) => {
          return sum + (parseInt(rec[key], 10) || 0);
        }, 0);
      const heading = data && data.heading ? String(data.heading) : '';
      if (heading) {
        row.querySelectorAll('a.item-main .item-title').forEach((el) => {
          el.textContent = heading;
        });
      }
      const paintTapTotal = (el, inShutMeta) => {
        el.textContent = total > 0 ? String(total) : '';
        el.hidden = total <= 0;
        if (!inShutMeta) {
          return;
        }
        const label = (data && data.tap_label) ? String(data.tap_label) : tapTotalLabel(rec, total);
        el.setAttribute('title', label);
        el.setAttribute('aria-label', label);
      };
      row.querySelectorAll('.item-tap-total').forEach((el) => {
        paintTapTotal(el, !!el.closest('.item-shut-meta'));
      });
      if (total > 0) {
        row.querySelectorAll('.item-title-row, .item-name-row').forEach((wrap) => {
          if (wrap.querySelector('.item-tap-total')) {
            return;
          }
          const totalEl = document.createElement('span');
          totalEl.className = 'item-tap-total';
          totalEl.textContent = String(total);
          wrap.appendChild(totalEl);
        });
        row.querySelectorAll('.item-shut-meta').forEach((wrap) => {
          if (wrap.querySelector('.item-tap-total')) {
            return;
          }
          const totalEl = document.createElement('span');
          totalEl.className = 'item-tap-total';
          paintTapTotal(totalEl, true);
          const call = wrap.querySelector('.item-call');
          if (call) {
            wrap.insertBefore(totalEl, call);
          } else {
            wrap.appendChild(totalEl);
          }
        });
      }
  }

  const TAP_DEBOUNCE_MS = 450;

  function bindTapForm(form) {
    if (!form || form._flowBound) {
      return;
    }
    form._flowBound = true;
    form.addEventListener('click', (event) => {
      event.stopPropagation();
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      event.stopPropagation();
      const now = Date.now();
      if (form._flowTapLock && now < form._flowTapLock) {
        return;
      }
      if (form._flowTapPending && !form._flowTapPending.sent) {
        return;
      }
      form._flowTapLock = now + TAP_DEBOUNCE_MS;
      const row = form.closest('.apple-list .item');
      const field = form.querySelector('input[name="field"]');
      const key = field ? String(field.value || '') : '';
      const badge = row ? row.querySelector('[data-tap="' + key + '"]') : null;
      const before = badge ? { text: badge.textContent, hidden: badge.hidden } : null;
      const totals = row ? [...row.querySelectorAll('.item-tap-total')].map((el) => ({
        el,
        text: el.textContent,
        hidden: el.hidden,
        title: el.getAttribute('title'),
        label: el.getAttribute('aria-label'),
      })) : [];
      if (badge) {
        const count = (parseInt(badge.textContent, 10) || 0) + 1;
        badge.textContent = String(count);
        badge.hidden = false;
      }
      if (row) {
        const nextTotal = (totals.length ? totals.reduce((sum, one) => Math.max(sum, parseInt(one.text, 10) || 0), 0) : 0) + 1;
        const paint = (el) => {
          el.textContent = String(nextTotal);
          el.hidden = false;
        };
        if (totals.length) {
          totals.forEach((one) => paint(one.el));
        }
      }
      const rollback = () => {
        if (badge && before) {
          badge.textContent = before.text;
          badge.hidden = before.hidden;
        }
        totals.forEach((one) => {
          one.el.textContent = one.text;
          one.el.hidden = one.hidden;
          if (one.title != null) {
            one.el.setAttribute('title', one.title);
          }
          if (one.label != null) {
            one.el.setAttribute('aria-label', one.label);
          }
        });
      };
      /* N-1: stämpeln sparas direkt. */
      const pending = { form, sent: false, timer: 0, req: null };
      form._flowTapPending = pending;
      pending.sent = true;
      pending.req = postInPlace(form).then((data) => {
        paintTapResponse(form, data);
        return true;
      }).catch((error) => {
        rollback();
        if (error && error.message === 'csrf') {
          return false;
        }
        showReminderBar('Kunde inte spara.', 2800);
        return false;
      });
    });
  }

  document.querySelectorAll('[data-js="reminder-book"]').forEach(bindReminderBook);
  document.querySelectorAll('[data-js="vunnen"]').forEach(bindVunnenForm);
  document.querySelectorAll('[data-js="tap"]').forEach(bindTapForm);

  var pamSideCtrl = null;
  function bindPamDesk(root) {
    var board = root && root.querySelector ? root.querySelector('[data-js="pam-board"]') : null;
    if (!board || board._flowPamDesk) {
      return;
    }
    board._flowPamDesk = true;
    var btn = board.querySelector('[data-js="pam-side-toggle"]');
    var body = board.querySelector('[data-js="pam-side-body"]');
    function loadSide() {
      if (!body) {
        return;
      }
      // Från 1280 px som förut; kundkortet är nu ett lager som också kan öppnas från 920 px.
      var wide = window.matchMedia('(min-width: 1280px)').matches || window.matchMedia('(min-width: 920px)').matches;
      if (!wide || board.classList.contains('is-side-collapsed')) {
        return;
      }
      var open = board.querySelector('[data-js="pam-mid-list"] .item.is-open')
        || board.querySelector('.apple-list .item.is-open');
      var id = open ? (open.getAttribute('data-id') || '') : '';
      if (!id) {
        body.innerHTML = '<p class="pam-side-empty">Öppna en påminnelse.</p>';
        body.removeAttribute('data-side-id');
        return;
      }
      if (body.getAttribute('data-side-id') === id) {
        return;
      }
      if (pamSideCtrl) {
        try { pamSideCtrl.abort(); } catch (err) {}
      }
      pamSideCtrl = typeof AbortController === 'function' ? new AbortController() : null;
      var u;
      try {
        u = new URL(location.href);
      } catch (err) {
        return;
      }
      u.searchParams.set('intent', 'side');
      u.searchParams.set('open', id);
      u.searchParams.delete('_t');
      body.innerHTML = '<p class="pam-side-muted">Läser…</p>';
      fetch(u.pathname + u.search, {
        credentials: 'same-origin',
        signal: pamSideCtrl ? pamSideCtrl.signal : undefined,
        headers: { Accept: 'application/json' }
      }).then(function (res) {
        return res.json();
      }).then(function (data) {
        if (!data || data.ok !== true) {
          throw new Error('side');
        }
        body.innerHTML = data.html || '';
        body.setAttribute('data-side-id', id);
        bindReminderSubtree(body);
      }).catch(function (err) {
        if (err && err.name === 'AbortError') {
          return;
        }
        body.innerHTML = '<p class="pam-side-muted">Kunde inte läsa panelen.</p>';
      });
    }
    function applyCollapsed(on) {
      board.classList.toggle('is-side-collapsed', on);
      if (btn) {
        var core = !!document.querySelector('[data-copy-core="1"]');
        btn.setAttribute('aria-expanded', on ? 'false' : 'true');
        btn.setAttribute('aria-label', core ? (on ? 'Visa kontaktkortet' : 'Dölj kontaktkortet') : (on ? 'Visa sidopanelen' : 'Dölj sidopanelen'));
      }
      try { localStorage.setItem('flow.pam.side', on ? '0' : '1'); } catch (err) {}
      if (!on) {
        if (body) {
          body.removeAttribute('data-side-id');
        }
        loadSide();
      }
    }
    try {
      if (localStorage.getItem('flow.pam.side') === '0') {
        applyCollapsed(true);
      }
    } catch (err) {}
    if (btn && !btn._flowPam) {
      btn._flowPam = true;
      btn.addEventListener('click', function () {
        applyCollapsed(!board.classList.contains('is-side-collapsed'));
      });
    }
    board._flowLoadSide = loadSide;
    if (!window._flowPamResize) {
      window._flowPamResize = true;
      window.addEventListener('resize', function () {
        pamDeskSync();
        document.querySelectorAll('[data-js="pam-board"]').forEach(function (node) {
          if (node._flowLoadSide) {
            node._flowLoadSide();
          }
        });
      });
    }
    loadSide();
    pamDeskSync();
  }

  function bindReminderSubtree(root) {
    if (!root || !root.querySelectorAll) {
      return;
    }
    root.querySelectorAll('[data-js="due"]').forEach(bindDueForm);
    root.querySelectorAll('[data-js="contact-edit"]').forEach(bindContactEdit);
    root.querySelectorAll('[data-js="contact-form"]').forEach(bindContactForm);
    root.querySelectorAll('[data-js="inline"]').forEach(bindInlineForm);
    root.querySelectorAll('[data-js="grow-note"]').forEach(bindGrowNote);
    root.querySelectorAll('[data-js="collapse-row"]').forEach(bindCollapseRow);
    bindReminderItemMains(root);
    root.querySelectorAll('[data-js="tag"]').forEach(bindTagForm);
    root.querySelectorAll('[data-js="snooze"]').forEach(bindSnoozeForm);
    root.querySelectorAll('[data-js="who"]').forEach(bindWhoForm);
    root.querySelectorAll('[data-js="toggle-tags"]').forEach(bindToggleTags);
    root.querySelectorAll('[data-js="show-kk"]').forEach(bindShowKk);
    root.querySelectorAll('[data-js="reminder-trash"]').forEach(bindTrashForm);
    root.querySelectorAll('[data-js="reminder-book"]').forEach(bindReminderBook);
    root.querySelectorAll('[data-js="vunnen"]').forEach(bindVunnenForm);
    root.querySelectorAll('[data-js="tap"]').forEach(bindTapForm);
    root.querySelectorAll('[data-js="flag"]').forEach(bindFlagForm);
    root.querySelectorAll('[data-js="tel"], [data-js="mail"]').forEach((link) => {
      if (link._flowBound) {
        return;
      }
      link._flowBound = true;
      link.addEventListener('click', (event) => {
        event.stopPropagation();
        countContactLink(link);
      });
    });
    bindReminderSearch();
    bindReminderCreate();
    bindPamDesk(root);
  }
  window.flowBindReminders = bindReminderSubtree;
  bindPamDesk(document);

  function reminderRowBusy(row) {
    if (!row) {
      return false;
    }
    if (row.classList.contains('is-open')) {
      return true;
    }
    if (snoozeRowBusy(row)) {
      return true;
    }
    if (row._flowDonePending || row._flowSwiping) {
      return true;
    }
    if (row.querySelector('[data-js="inline"]')?._flowDirty) {
      return true;
    }
    if (row.querySelector('[data-js="inline"]')?._flowSavePromise) {
      return true;
    }
    if (row.querySelector('[data-js="due"]')?._flowPicking) {
      return true;
    }
    const active = document.activeElement;
    if (active && row.contains(active) && /^(INPUT|TEXTAREA|SELECT)$/.test(active.tagName)) {
      return true;
    }
    return false;
  }

  function insertReminderCard(data) {
    const list = document.querySelector('.apple-list');
    if (!list || !data || !data.html) {
      return;
    }
    const id = String(data.id || (data.row && data.row.id) || '');
    if (id === '' || id === '0') {
      return;
    }
    if (list.querySelector('.item[data-id="' + id + '"]')) {
      return;
    }
    const wrap = document.createElement('ul');
    wrap.innerHTML = data.html;
    const row = wrap.querySelector('.item');
    if (!row) {
      return;
    }
    bindReminderSubtree(row);
    const todayHead = list.querySelector('.crm-group[data-group="today"]');
    if (todayHead && todayHead.nextSibling) {
      list.insertBefore(row, todayHead.nextSibling);
    } else if (todayHead) {
      list.appendChild(row);
    } else {
      list.insertBefore(row, list.firstChild);
    }
    const empty = document.querySelector('.crm-main .empty, .apple-main .empty');
    if (empty) {
      empty.hidden = true;
    }
    paintReminderGroups();
  }

  function paintReminderCounts(counts) {
    if (!counts) {
      return;
    }
    const map = {
      today: '.smart-tile.is-today b',
      done: '.smart-tile.is-done b',
      all: '.smart-tile.is-all b',
      waiting: '.smart-tile.is-waiting b',
    };
    Object.keys(map).forEach((key) => {
      if (counts[key] == null) {
        return;
      }
      document.querySelectorAll(map[key]).forEach((el) => {
        el.textContent = String(counts[key]);
      });
    });
    const headStrong = document.querySelector('.crm-section-head strong, .apple-head strong');
    const list = document.querySelector('.apple-list');
    if (list && list.getAttribute('data-groups')) {
      paintReminderGroups();
    } else if (headStrong && list) {
      const shown = list.querySelectorAll('.item:not([hidden])').length;
      const total = parseInt(list.getAttribute('data-total') || '', 10);
      const paged = !!document.querySelector('[data-js="reminder-more"]');
      headStrong.textContent = String(paged && total > shown ? total : shown);
    }
  }

  function paintReminderMore(payload) {
    const list = document.querySelector('.apple-list');
    if (!list || !payload) {
      return;
    }
    if (payload.total != null) {
      list.setAttribute('data-total', String(payload.total));
    }
    const more = document.querySelector('[data-js="reminder-more"]');
    if (!more || !('next' in payload)) {
      return;
    }
    if (payload.next == null) {
      more.remove();
      return;
    }
    more.setAttribute('data-offset', String(payload.next));
  }

  function bindReminderMore(btn) {
    if (!btn || btn._flowBound) {
      return;
    }
    btn._flowBound = true;
    btn.addEventListener('click', (event) => {
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      event.preventDefault();
      if (btn.getAttribute('aria-busy') === 'true') {
        return;
      }
      const list = document.querySelector('.apple-list');
      if (!list) {
        return;
      }
      const label = btn.textContent;
      btn.setAttribute('aria-busy', 'true');
      btn.textContent = 'Laddar …';
      const url = new URL(location.href);
      url.searchParams.set('p', 'reminders');
      url.searchParams.set('intent', 'more');
      const storedOffset = btn.getAttribute('data-offset');
      const offset = (typeof flowReminderMoreOffset === 'function')
        ? flowReminderMoreOffset(storedOffset)
        : '0';
      url.searchParams.set('offset', offset);
      url.searchParams.delete('open');
      url.searchParams.delete('n');
      fetch(url.toString(), {
        credentials: 'same-origin',
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          Accept: 'application/json',
        },
      }).then((res) => {
        if (!res.ok) {
          throw new Error('more');
        }
        return res.json();
      }).then((data) => {
        if (!data || !data.ok || !Array.isArray(data.items)) {
          throw new Error('more');
        }
        const frag = document.createDocumentFragment();
        data.items.forEach((item) => {
          if (snoozeHidden.has(String(item.id))) {
            return;
          }
          if (list.querySelector('.item[data-id="' + item.id + '"]')) {
            return;
          }
          const wrap = document.createElement('ul');
          wrap.innerHTML = item.html;
          const row = wrap.querySelector('.item');
          if (!row) {
            return;
          }
          row.setAttribute('data-sync-stamp', item.stamp);
          bindReminderSubtree(row);
          frag.appendChild(row);
        });
        list.appendChild(frag);
        btn.textContent = label;
        btn.removeAttribute('aria-busy');
        paintReminderMore(data);
        paintReminderCounts(data.counts);
        reminderSoftStamp = '';
      }).catch((err) => {
        if (err && err.name === 'AbortError') {
          return;
        }
        if (window.flowNav && window.flowNav.hasOrder && window.flowNav.hasOrder()) {
          return;
        }
        location.href = btn.getAttribute('href') || location.href;
      });
    });
  }

  document.querySelectorAll('[data-js="reminder-more"]').forEach(bindReminderMore);

  function reminderDeskPin(list) {
    const open = document.querySelector('[data-js="pam-board"] [data-js="pam-mid-list"] .item.is-open');
    const id = open ? String(open.getAttribute('data-id') || '') : '';
    return open && pamDeskOn() && !snoozeRowPinned(open) && id
      ? list.querySelector('.pam-desk-pin[data-desk-pin="' + id + '"]')
      : null;
  }

  function applyReminderSoftSync(payload) {
    const list = document.querySelector('.apple-list');
    if (!list || !payload || !Array.isArray(payload.items)) {
      return false;
    }
    const scrollY = window.pageYOffset || document.documentElement.scrollTop || document.body.scrollTop || 0;
    const listBox = list.closest('.pam-board-list');
    const listTop = listBox ? listBox.scrollTop : 0;
    const byId = new Map();
    payload.items.forEach((item) => {
      byId.set(String(item.id), item);
    });
    const before = [...list.querySelectorAll('.item')];
    const open = currentOpenRow();
    const openId = open ? snoozeRowId(open) : '';
    const pin = reminderDeskPin(list);
    const pinNext = pin ? pin.nextSibling : null;
    const placeAt = new Map();
    before.forEach((row, index) => {
      placeAt.set(row, index);
    });
    before.forEach((row) => {
      const id = snoozeRowId(row);
      const holding = snoozeRowPinned(row) || (snoozeLive.has(id) && !row._flowSnoozeLeft && !snoozeHidden.has(id))
        || pin && id === openId;
      const left = snoozeHidden.has(id) || !!row._flowSnoozeLeft;
      const survives = (typeof flowSnoozeHoldSurvives === 'function')
        ? flowSnoozeHoldSurvives(byId.has(id), holding, left)
        : (byId.has(id) || holding);
      if (!survives && !reminderRowBusy(row)) {
        row.remove();
      }
    });

    const ordered = [];
    payload.items.forEach((item, index) => {
      const id = String(item.id);
      let row = list.querySelector('.item[data-id="' + id + '"]');
      /* Den enda riktiga listraden kan vara flyttad till mittpanelen. */
      if (open && openId === id) {
        row = open;
      }
      const selected = row && (row.classList.contains('is-open') || row.classList.contains('is-selected'));
      if (row && row !== open && row.getAttribute('data-open-extra') && index < payload.items.length - 1) {
        row.remove();
        row = null;
      }
      const syncPlan = (typeof flowSnoozeSyncKeeps === 'function')
        ? flowSnoozeSyncKeeps(id, snoozeHidden, snoozeLive)
        : (snoozeHidden.has(id) ? 'drop' : (snoozeLive.has(id) ? 'keep' : 'replace'));
      if (syncPlan === 'drop') {
        if (row && snoozeRowPinned(row)) {
          ordered.push(row);
          return;
        }
        if (row) {
          row.remove();
        }
        return;
      }
      if (row && (syncPlan === 'keep' || reminderRowBusy(row) || selected)) {
        const session = snoozeLive.get(id);
        if (session) {
          session.row = row;
        }
        if (item.stamp || row === open) {
          row.setAttribute('data-sync-stamp', item.stamp || row.getAttribute('data-sync-stamp') || '');
        }
        ordered.push(row);
        return;
      }
      if (row && row.getAttribute('data-sync-stamp') === item.stamp) {
        ordered.push(row);
        return;
      }
      if (!item.html) {
        if (row) {
          if (item.stamp) {
            row.setAttribute('data-sync-stamp', item.stamp);
          }
          ordered.push(row);
        }
        return;
      }
      const wrap = document.createElement('ul');
      wrap.innerHTML = item.html;
      const next = wrap.querySelector('.item');
      if (!next) {
        return;
      }
      next.setAttribute('data-sync-stamp', item.stamp);
      if (row) {
        row.replaceWith(next);
      }
      bindReminderSubtree(next);
      ordered.push(next);
    });

    const orphans = [...list.querySelectorAll('.item')].filter((row) => ordered.indexOf(row) === -1);
    const heldOrphans = [];
    const restOrphans = [];
    orphans.forEach((row) => {
      const id = snoozeRowId(row);
      const keep = snoozeRowPinned(row) || (snoozeLive.has(id) && !row._flowSnoozeLeft && !snoozeHidden.has(id));
      if (keep) {
        heldOrphans.push(row);
      } else {
        restOrphans.push(row);
      }
    });
    heldOrphans.forEach((row) => {
      const at = placeAt.has(row) ? placeAt.get(row) : ordered.length;
      ordered.splice(Math.max(0, Math.min(at, ordered.length)), 0, row);
    });
    if (pin) {
      pin.remove();
    }
    const frag = document.createDocumentFragment();
    const mobileOpenStays = flowMobileOpenCardStaysPut(open, list);
    ordered.forEach((row) => {
      if (open && row === open && !mobileOpenStays) {
        /* Skrivbord: synkning ska aldrig flytta tillbaka det öppna kortet
           från mitten till listan. På mobil stannar kortet i listan, i sin
           ordning, annars hamnar det överst. */
        return;
      }
      frag.appendChild(row);
    });
    restOrphans.forEach((row) => frag.appendChild(row));
    list.appendChild(frag);
    if (pin) {
      list.insertBefore(pin, pinNext && pinNext.parentNode === list ? pinNext : null);
    }
    ordered.forEach((row) => ensureSnoozeHoldRow(row));
    snoozeLive.forEach((session) => {
      if (session && session.row) {
        ensureSnoozeHoldRow(session.row);
      }
    });
    const empty = document.querySelector('.crm-main .empty, .apple-main .empty');
    if (empty) {
      empty.hidden = ordered.length + orphans.length > 0;
    }
    paintReminderMore(payload);
    paintReminderCounts(payload.counts);
    paintReminderGroups();
    document.documentElement.scrollTop = scrollY;
    document.body.scrollTop = scrollY;
    if (listBox && listBox.scrollTop !== listTop) {
      listBox.scrollTop = listTop;
    }
    keepReminderPlace(false);
    flowMobileReminderOpenRestoreSoon();
    return true;
  }

  const REMINDER_SOFT_POLL_MS = 150000;
  const REMINDER_SOFT_IDLE_MS = 300000;
  let reminderSoftStamp = '';
  let reminderSoftTimer = 0;
  let reminderSoftInflight = null;
  let reminderSoftLastRun = 0;
  let reminderSoftNavGen = 0;
  let reminderSoftIdleAt = Date.now();
  let reminderSoftPaused = false;

  function reminderSoftBlocked() {
    try {
      var here = new URL(location.href);
      var orderId = here.searchParams.get('id') || '';
      if ((here.searchParams.get('p') || '') === 'ordrar' && /^[1-9]\d*$/.test(orderId)) {
        return true;
      }
    } catch (e) {
      /* adressen går inte att läsa */
    }
    if (!document.querySelector('.apple-list')) {
      return true;
    }
    if (document.visibilityState === 'hidden') {
      return true;
    }
    const create = document.getElementById('reminder-create');
    if (create && create.open) {
      return true;
    }
    if (currentOpenRow() && reminderRowBusy(currentOpenRow()) && document.activeElement && currentOpenRow().contains(document.activeElement)) {
      // Still allow sync; applyReminderSoftSync skips busy rows.
    }
    return false;
  }

  function reminderListRows(list) {
    const board = list && list.closest('[data-js="pam-board"]');
    const rows = list ? [...list.querySelectorAll('.item')] : [];
    const open = board && board.querySelector('[data-js="pam-mid-list"] .item');
    if (open && !rows.some((row) => row.getAttribute('data-id') === open.getAttribute('data-id'))) {
      rows.push(open);
    }
    return rows;
  }

  function reminderRowStamps() {
    const list = document.querySelector('.apple-list');
    if (!list) {
      return '';
    }
    const parts = [];
    reminderListRows(list).forEach((row) => {
      const id = row.getAttribute('data-id') || '';
      const stamp = row.getAttribute('data-sync-stamp') || '';
      if (row.hasAttribute('data-open-extra')) {
        return;
      }
      if (/^\d+$/.test(id) && /^[0-9a-f]{16}$/.test(stamp)) {
        parts.push(id + '.' + stamp);
      }
    });
    return parts.join(',');
  }

  function reminderSoftRowCount(list) {
    return reminderListRows(list).filter((row) => !row.hasAttribute('data-open-extra')).length;
  }

  function reminderListMatches(items) {
    const list = document.querySelector('.apple-list');
    if (!list || !Array.isArray(items)) {
      return false;
    }
    const ids = reminderListRows(list).map((row) => String(row.getAttribute('data-id') || ''));
    if (ids.length !== items.length) {
      return false;
    }
    const incoming = items.map((item) => String(item.id));
    return ids.every((id) => incoming.includes(id));
  }

  function softSyncReminders(reason) {
    if (reminderSoftBlocked()) {
      return Promise.resolve(false);
    }
    if (window.flowPollClaim && !window.flowPollClaim(document.visibilityState === 'hidden')) {
      return Promise.resolve(false);
    }
    const now = Date.now();
    if (reason !== 'force' && now - reminderSoftLastRun < 1200) {
      return Promise.resolve(false);
    }
    if (reminderSoftInflight) {
      return reminderSoftInflight;
    }
    const bg = window.flowBackground;
    if (bg && bg.busy()) {
      return Promise.resolve(false);
    }
    const bgCtrl = bg ? bg.take() : null;
    if (bg && !bgCtrl) {
      return Promise.resolve(false);
    }
    reminderSoftLastRun = now;
    const startedNav = window.flowNav && window.flowNav.current ? window.flowNav.current() : null;
    const url = new URL(location.href);
    url.searchParams.set('p', 'reminders');
    url.searchParams.set('intent', 'sync');
    if (reminderSoftStamp) {
      url.searchParams.set('stamp', reminderSoftStamp);
    } else {
      url.searchParams.delete('stamp');
    }
    const syncList = document.querySelector('.apple-list');
    if (syncList) {
      url.searchParams.set('n', String(reminderSoftRowCount(syncList)));
    }
    const rowStamps = reminderRowStamps();
    if (rowStamps) {
      url.searchParams.set('rst', rowStamps);
    } else {
      url.searchParams.delete('rst');
    }
    const gen = ++reminderSoftNavGen;
    reminderSoftInflight = fetch(url.toString(), {
      credentials: 'same-origin',
      signal: bgCtrl ? bgCtrl.signal : undefined,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
      },
    }).then((res) => {
      if (res.status === 419) {
        showReloadNotice();
        throw new Error('csrf');
      }
      if (!res.ok) {
        throw new Error('sync');
      }
      return res.json();
    }).then((data) => {
      if (window.flowNav && window.flowNav.hasOrder && window.flowNav.hasOrder()) {
        return false;
      }
      if (startedNav != null && window.flowNav && window.flowNav.current && window.flowNav.current() !== startedNav) {
        return false;
      }
      if (!data || !data.ok || gen !== reminderSoftNavGen) {
        return false;
      }
      if (data.stamp && reminderSoftStamp && data.stamp === reminderSoftStamp && !Array.isArray(data.items)) {
        paintReminderMore(data);
        paintReminderCounts(data.counts);
        return false;
      }
      const sameList = reminderListMatches(data.items);
      if (data.stamp && data.stamp === reminderSoftStamp && sameList) {
        paintReminderMore(data);
        paintReminderCounts(data.counts);
        return false;
      }
      if (!reminderSoftStamp && data.stamp && Array.isArray(data.items) && sameList) {
        const list = document.querySelector('.apple-list');
        if (list) {
          data.items.forEach((item) => {
            const row = list.querySelector('.item[data-id="' + item.id + '"]')
              || (list.closest('[data-js="pam-board"]')?.querySelector('[data-js="pam-mid-list"] .item[data-id="' + item.id + '"]'));
            if (row) {
              row.setAttribute('data-sync-stamp', item.stamp);
            }
          });
        }
        reminderSoftStamp = data.stamp;
        paintReminderMore(data);
        paintReminderCounts(data.counts);
        return false;
      }
      const changed = applyReminderSoftSync(data);
      reminderSoftStamp = data.stamp || reminderSoftStamp;
      return changed;
    }).catch(() => false).finally(() => {
      if (bg && bgCtrl) {
        bg.release(bgCtrl);
      }
      reminderSoftInflight = null;
    });
    return reminderSoftInflight;
  }

  window.__flowSoftSyncReminders = softSyncReminders;

  function reminderSoftShouldPause() {
    if (document.visibilityState === 'hidden') {
      return true;
    }
    return Date.now() - reminderSoftIdleAt > REMINDER_SOFT_IDLE_MS;
  }

  function reminderSoftNoteActivity() {
    reminderSoftIdleAt = Date.now();
    if (!reminderSoftPaused || document.visibilityState !== 'visible') {
      return;
    }
    reminderSoftPaused = false;
    softSyncReminders('activity');
    scheduleReminderSoftPoll();
  }

  function scheduleReminderSoftPoll() {
    window.clearInterval(reminderSoftTimer);
    reminderSoftTimer = 0;
    if (!document.querySelector('.apple-list')) {
      return;
    }
    if (reminderSoftShouldPause()) {
      reminderSoftPaused = true;
      return;
    }
    reminderSoftPaused = false;
    reminderSoftTimer = window.setInterval(() => {
      if (reminderSoftShouldPause()) {
        reminderSoftPaused = true;
        window.clearInterval(reminderSoftTimer);
        reminderSoftTimer = 0;
        return;
      }
      pulseReminders();
    }, REMINDER_SOFT_POLL_MS);
  }

  function pulseReminders() {
    if (reminderSoftBlocked()) {
      return Promise.resolve(false);
    }
    if (window.flowPollClaim && !window.flowPollClaim(document.visibilityState === 'hidden')) {
      return Promise.resolve(false);
    }
    if (reminderSoftInflight) {
      return reminderSoftInflight;
    }
    const bg = window.flowBackground;
    if (bg && bg.busy()) {
      return Promise.resolve(false);
    }
    const bgCtrl = bg ? bg.take() : null;
    if (bg && !bgCtrl) {
      return Promise.resolve(false);
    }
    const url = new URL(location.href);
    url.searchParams.set('p', 'reminders');
    url.searchParams.set('intent', 'pulse');
    const syncList = document.querySelector('.apple-list');
    if (syncList) {
      url.searchParams.set('n', String(reminderSoftRowCount(syncList)));
    }
    let followSync = false;
    reminderSoftInflight = fetch(url.toString(), {
      credentials: 'same-origin',
      signal: bgCtrl ? bgCtrl.signal : undefined,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
      },
    }).then((res) => {
      if (res.status === 419) {
        showReloadNotice();
        throw new Error('csrf');
      }
      if (!res.ok) {
        throw new Error('pulse');
      }
      return res.json();
    }).then((data) => {
      if (!data || !data.ok || Array.isArray(data.items)) {
        return false;
      }
      if (data.counts) {
        paintReminderCounts(data.counts);
      }
      followSync = !data.stamp || data.stamp !== reminderSoftStamp;
      return false;
    }).catch(() => false).finally(() => {
      if (bg && bgCtrl) {
        bg.release(bgCtrl);
      }
      reminderSoftInflight = null;
    }).then(() => {
      if (followSync) {
        return softSyncReminders('force');
      }
      return false;
    });
    return reminderSoftInflight;
  }

  if (document.body.classList.contains('page-reminders') && !document.body.classList.contains('page-kontakter') && document.querySelector('.apple-list')) {
    const seeded = document.querySelector('.apple-list');
    if (seeded && seeded.getAttribute('data-list-stamp')) {
      reminderSoftStamp = seeded.getAttribute('data-list-stamp');
    }
    scheduleReminderSoftPoll();
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'hidden') {
        reminderSoftPaused = true;
        window.clearInterval(reminderSoftTimer);
        reminderSoftTimer = 0;
        if (window.flowPollRelease) {
          window.flowPollRelease();
        }
        return;
      }
      if (document.visibilityState === 'visible') {
        reminderSoftIdleAt = Date.now();
        reminderSoftPaused = false;
        softSyncReminders('visible');
        scheduleReminderSoftPoll();
      }
    });
    ['pointerdown', 'keydown', 'touchstart'].forEach((type) => {
      document.addEventListener(type, reminderSoftNoteActivity, { passive: true });
    });
    window.addEventListener('pageshow', (event) => {
      if (event.persisted || document.visibilityState === 'visible') {
        softSyncReminders('pageshow');
      }
    });
  }

  /* —— Påminnelser: grupper «Försenat»/«Idag» —— */
  function paintReminderGroups() {
    const list = document.querySelector('.apple-list[data-groups="today"]');
    if (!list) {
      return;
    }
    const lateHead = list.querySelector('.crm-group[data-group="late"]');
    const todayHead = list.querySelector('.crm-group[data-group="today"]');
    const rows = [...list.querySelectorAll('.item')].filter((row) => !row.hidden && row.style.display !== 'none');
    const late = rows.filter((row) => row.classList.contains('is-late'));
    const rest = rows.filter((row) => !row.classList.contains('is-late'));
    if (lateHead) {
      lateHead.hidden = late.length === 0;
      const n = lateHead.querySelector('strong');
      if (n) {
        n.textContent = String(late.length);
      }
      list.insertBefore(lateHead, list.firstChild);
    }
    // Försenade först, i den ordning de redan står.
    // Pinnen för valt kort är inte en .item. Den får inte bli ankare, då
    // hamnar den under alla rader och listans topp är en annan påminnelse.
    const skipDeskPin = (node) => {
      while (node && node.nodeType === 1 && node.classList.contains('pam-desk-pin')) {
        node = node.nextSibling;
      }
      return node;
    };
    let anchor = skipDeskPin(lateHead ? lateHead.nextSibling : list.firstChild);
    late.forEach((row) => {
      anchor = skipDeskPin(anchor);
      if (row !== anchor) {
        list.insertBefore(row, anchor);
      } else {
        anchor = skipDeskPin(anchor.nextSibling);
        return;
      }
      anchor = skipDeskPin(row.nextSibling);
    });
    if (todayHead) {
      todayHead.hidden = rest.length === 0;
      const n = todayHead.querySelector('strong');
      if (n) {
        n.textContent = String(rest.length);
      }
      if (rest.length) {
        list.insertBefore(todayHead, rest[0]);
      } else {
        list.appendChild(todayHead);
      }
    }
  }

  paintReminderGroups();

  /* —— Påminnelser: filter, flikar och sök utan helsidesladdning —— */
  let reminderNavGen = 0;

  function reminderPageUrl(href) {
    const url = new URL(href, location.href);
    url.searchParams.set('intent', 'page');
    url.searchParams.delete('open');
    return url.toString();
  }

  function swapReminderPart(doc, selector) {
    const now = document.querySelector(selector);
    const next = doc.querySelector(selector);
    if (now && next) {
      now.replaceWith(next);
      return next;
    }
    return null;
  }

  function applyReminderPage(data, keepFocus) {
    const doc = new DOMParser().parseFromString('<!doctype html><body>' + String(data.html || '') + '</body>', 'text/html');
    if (!doc.querySelector('.crm-main')) {
      return false;
    }
    const heldRows = [...document.querySelectorAll('.apple-list .item')].filter((row) => snoozeRowPinned(row));
    if (currentOpenRow() && !snoozeHoldActive(currentOpenRow())) {
      closeOpenReminder();
    }
    swapReminderPart(doc, '.crm-stats');
    swapReminderPart(doc, '.crm-tags');
    swapReminderPart(doc, '.crm-who');
    const main = swapReminderPart(doc, '.crm-main');
    const flashNow = document.querySelectorAll('.crm-app > .flash');
    flashNow.forEach((el) => el.remove());
    if (searchForm) {
      const nextForm = doc.querySelector('[data-js="apple-search"]');
      if (nextForm) {
        searchForm.querySelectorAll('input[type="hidden"]').forEach((el) => el.remove());
        nextForm.querySelectorAll('input[type="hidden"]').forEach((el) => {
          searchForm.insertBefore(el, searchForm.firstChild);
        });
        const nextClear = nextForm.querySelector('[data-js="search-clear"]');
        if (searchClear && nextClear) {
          searchClear.setAttribute('href', nextClear.getAttribute('href') || '');
        }
        const nextQ = nextForm.querySelector('[data-js="apple-search-q"]');
        if (searchInput && nextQ && !keepFocus && document.activeElement !== searchInput) {
          searchInput.value = nextQ.value;
        }
        syncSearchClear();
      }
    }
    if (data.company) {
      const chrome = document.querySelector('.chrome-company');
      if (chrome) {
        const wrap = document.createElement('div');
        wrap.innerHTML = data.company;
        const next = wrap.querySelector('.chrome-company');
        if (next) {
          chrome.replaceWith(next);
        }
      }
    }
    refreshCloseRefs();
    if (main) {
      const list = main.querySelector('.apple-list');
      heldRows.forEach((row) => {
        if (!list || !snoozeRowPinned(row)) {
          return;
        }
        const id = snoozeRowId(row);
        const existing = id ? list.querySelector('.item[data-id="' + id + '"]') : null;
        if (existing && existing !== row) {
          existing.replaceWith(row);
        } else if (!row.isConnected) {
          const anchor = list.querySelector('.item');
          list.insertBefore(row, anchor);
        }
        ensureSnoozeHoldRow(row);
      });
      bindReminderSubtree(main);
      main.querySelectorAll('[data-js="reminder-more"]').forEach(bindReminderMore);
    }
    paintReminderGroups();
    reminderSoftStamp = '';
    restoreReminderFilters();
    stampReminderFormActions();
    return true;
  }

  let reminderPageCtrl = null;
  window.addEventListener('flow:nav', () => {
    reminderNavGen += 1;
    if (reminderPageCtrl) {
      reminderPageCtrl.abort();
      reminderPageCtrl = null;
    }
  });

  function softNavigateReminders(href, opts) {
    const options = opts || {};
    const gen = ++reminderNavGen;
    reminderSoftNavGen += 1;
    const startedNav = window.flowNav && window.flowNav.current ? window.flowNav.current() : null;
    if (reminderPageCtrl) {
      reminderPageCtrl.abort();
    }
    reminderPageCtrl = new AbortController();
    const pageCtrl = reminderPageCtrl;
    const app = document.querySelector('.crm-app');
    return fetch(reminderPageUrl(href), {
      credentials: 'same-origin',
      signal: pageCtrl.signal,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
      },
    }).then((res) => {
      if (!res.ok) {
        throw new Error('page');
      }
      return res.json();
    }).then((data) => {
      if (gen !== reminderNavGen) {
        return;
      }
      if (window.flowNav && window.flowNav.hasOrder && window.flowNav.hasOrder()) {
        return;
      }
      if (startedNav != null && window.flowNav && window.flowNav.current && window.flowNav.current() !== startedNav) {
        return;
      }
      if (!data || !data.ok || !applyReminderPage(data, !!options.keepFocus)) {
        throw new Error('page');
      }
      if (options.history !== false && window.history && typeof history.pushState === 'function') {
        const clean = new URL(href, location.href);
        clean.searchParams.delete('intent');
        const target = clean.pathname + clean.search;
        if (options.replace) {
          history.replaceState({ flowReminders: true }, '', target);
        } else {
          history.pushState({ flowReminders: true }, '', target);
        }
        reminderHistoryUrl = target;
      }
    }).catch((err) => {
      if (err && err.name === 'AbortError') {
        return;
      }
      if (window.flowNav && window.flowNav.hasOrder && window.flowNav.hasOrder()) {
        return;
      }
      if (gen === reminderNavGen) {
        location.href = href;
      }
    }).finally(() => {
      if (gen === reminderNavGen && app) {
        app.removeAttribute('aria-busy');
      }
    });
  }

  if (document.querySelector('.crm-app') && !document.body.classList.contains('page-kontakter')) {
    document.addEventListener('click', (event) => {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      const link = event.target && event.target.closest
        ? event.target.closest('.crm-stats a.smart-tile, .crm-tags a.tag-chip, .crm-who a.chip')
        : null;
      if (!link || !link.getAttribute('href')) {
        return;
      }
      event.preventDefault();
      window.clearTimeout(typeof searchTimer === 'number' ? searchTimer : 0);
      reminderFilterPin = null;
      softNavigateReminders(link.getAttribute('href'));
    });
    window.addEventListener('popstate', () => {
      if (typeof window.flowReminderOpenPop === 'function' && window.flowReminderOpenPop()) {
        return;
      }
      if (window.flowShell) {
        return;
      }
      if (new URLSearchParams(location.search).get('p') === 'reminders' || document.querySelector('.crm-app')) {
        if (searchInput && document.activeElement !== searchInput) {
          searchInput.value = activeSearchQuery();
          syncSearchClear();
        }
        softNavigateReminders(location.href, { history: false });
      }
    });
  }

  /* —— «Markera som klar»: sparas direkt, raden lämnar listan efter DONE_HOLD_MS —— */
  const DONE_HOLD_MS = 5000;
  let reminderBar = null;
  let donePending = null;

  function reminderBarEl() {
    if (reminderBar && document.body.contains(reminderBar)) {
      return reminderBar;
    }
    reminderBar = document.createElement('div');
    reminderBar.className = 'crm-bar';
    reminderBar.setAttribute('role', 'status');
    reminderBar.setAttribute('aria-live', 'polite');
    reminderBar.hidden = true;
    reminderBar.innerHTML = '<span class="crm-bar-text"></span>';
    document.body.appendChild(reminderBar);
    return reminderBar;
  }

  function bindReminderBarPause(bar) {
    if (!bar || bar._flowPauseBound) {
      return;
    }
    bar._flowPauseBound = true;
    const syncHold = () => {
      if (bar._flowOver || bar._flowDown) {
        pauseReminderBar(bar);
        return;
      }
      resumeReminderBar(bar);
    };
    bar.addEventListener('mouseenter', () => {
      bar._flowOver = true;
      syncHold();
    });
    bar.addEventListener('mouseleave', () => {
      bar._flowOver = false;
      syncHold();
    });
    bar.addEventListener('pointerdown', (event) => {
      bar._flowDown = true;
      try {
        bar.setPointerCapture(event.pointerId);
      } catch (e) {
        /* pekaren går att släppa ändå */
      }
      syncHold();
    });
    const release = () => {
      bar._flowDown = false;
      syncHold();
    };
    bar.addEventListener('pointerup', release);
    bar.addEventListener('pointercancel', release);
    bar.addEventListener('touchstart', () => {
      bar._flowDown = true;
      syncHold();
    }, { passive: true });
    bar.addEventListener('touchend', release);
    bar.addEventListener('touchcancel', release);
  }

  function startReminderBarTimer(bar, ms) {
    window.clearTimeout(bar._flowHide);
    bar._flowRemain = ms;
    bar._flowArmAt = Date.now();
    bar._flowPaused = false;
    bar._flowHide = window.setTimeout(() => {
      if (!bar._flowPaused) {
        bar.hidden = true;
      }
    }, ms);
  }

  function pauseReminderBar(bar) {
    if (!bar || bar.hidden || bar._flowPaused) {
      return;
    }
    bar._flowPaused = true;
    const elapsed = Date.now() - (bar._flowArmAt || Date.now());
    bar._flowRemain = Math.max(0, (bar._flowRemain || 0) - elapsed);
    window.clearTimeout(bar._flowHide);
    if (typeof bar._flowSync === 'function') {
      bar._flowSync(bar._flowRemain, true);
    }
  }

  function resumeReminderBar(bar) {
    if (!bar || !bar._flowPaused || bar.hidden) {
      return;
    }
    bar._flowPaused = false;
    const ms = bar._flowRemain || 0;
    if (typeof bar._flowSync === 'function') {
      bar._flowSync(ms, false);
    }
    startReminderBarTimer(bar, ms);
  }

  function showReminderBar(text, ms) {
    const bar = reminderBarEl();
    bar._flowSync = null;
    bar.querySelector('.crm-bar-text').textContent = text;
    bar.hidden = false;
    bindReminderBarPause(bar);
    startReminderBarTimer(bar, ms);
  }

  function doneFormData(form, closeLead) {
    const data = new FormData(form);
    const id = data.get('id');
    if (id == null || String(id).trim() === '' || String(id) === '0') {
      const row = form.closest('.apple-list .item');
      const fallback = row ? String(row.getAttribute('data-id') || '') : '';
      if (fallback !== '' && fallback !== '0') {
        data.set('id', fallback);
      }
    }
    if (!String(data.get('_csrf') || '')) {
      const token = (document.querySelector('meta[name="csrf"]') || {}).content || '';
      if (token) {
        data.set('_csrf', token);
      }
    }
    data.set('done', '1');
    if (closeLead) {
      data.set('close_lead', '1');
    }
    return data;
  }

  function replaceReminderRow(row, html, wasOpen) {
    if (!row || !html) {
      return row;
    }
    const wrap = document.createElement('ul');
    wrap.innerHTML = html;
    const next = wrap.querySelector('.item');
    if (!next || !row.parentNode) {
      return row;
    }
    row.replaceWith(next);
    bindReminderSubtree(next);
    next._flowDonePending = false;
    next.classList.remove('is-done', 'is-done-pending');
    if (wasOpen) {
      openReminderRow(next);
    }
    return next;
  }

  function commitReminderDone(pending, beacon) {
    if (!pending || pending.sent) {
      return Promise.resolve();
    }
    pending.sent = true;
    const { form, row } = pending;
    const body = doneFormData(form, !!(beacon && pending.closeLead));
    const req = fetch(formPostUrl(form), {
      method: 'POST',
      body,
      credentials: 'same-origin',
      keepalive: !!beacon,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
        Accept: 'application/json',
      },
    });
    pending.req = req;
    if (beacon) {
      pending.ok = true;
      return Promise.resolve();
    }
    return req.then((res) => {
      if (res.status === 419) {
        showReloadNotice();
        throw new Error('csrf');
      }
      if (!res.ok) {
        throw new Error('post');
      }
      pending.ok = true;
    }).catch(() => {
      pending.failed = true;
      row._flowParkGen = (row._flowParkGen || 0) + 1;
      window.clearTimeout(pending.timer);
      if (donePending === pending) {
        donePending = null;
      }
      row._flowDonePending = false;
      row.classList.remove('is-done', 'is-done-pending');
      /* Sent felsvar: har kortet redan fällts ihop återställs det. */
      returnSnoozeRow(row);
      row.classList.remove('is-snooze-leave');
      row.style.removeProperty('max-height');
      row.style.removeProperty('overflow');
      row.style.removeProperty('box-sizing');
      restoreTodayRow(row);
      showReminderBar('Kunde inte spara.', 2800);
    });
  }

  function markReminderDone(form, closeLead) {
    const row = form.closest('.apple-list .item');
    if (!row || row._flowDonePending) {
      return;
    }
    if (donePending && !donePending.sent) {
      commitReminderDone(donePending);
    }
    const wasOpen = row.classList.contains('is-open');
    const start = () => {
      row._flowDonePending = true;
      row.classList.add('is-done', 'is-done-pending');
      const pending = { form, row, sent: false, ok: false, timer: 0, closeLead: !!closeLead, wasOpen };
      pending.timer = window.setTimeout(() => {
        if (pending.failed) {
          return;
        }
        if (donePending === pending) {
          donePending = null;
        }
        row._flowDonePending = false;
        closeReminderInPlace(row);
        collapseTodayRow(row);
        closeLinkedLead(pending);
        window.setTimeout(paintReminderGroups, SNOOZE_COLLAPSE_MS + 120);
        if (typeof window.__flowSoftSyncReminders === 'function') {
          window.setTimeout(() => window.__flowSoftSyncReminders('force'), SNOOZE_COLLAPSE_MS + 200);
        }
      }, DONE_HOLD_MS);
      donePending = pending;
      commitReminderDone(pending);
    };
    if (wasOpen) {
      const inline = row.querySelector('[data-js="inline"]');
      const flushing = inline && (inline._flowDirty || inline._flowSavePromise)
        ? saveInlineForm(inline)
        : Promise.resolve();
      flushing.then(start, start);
      return;
    }
    start();
  }

  function closeLinkedLead(pending, beacon) {
    if (!pending || pending.failed || !pending.closeLead || pending.leadSent) {
      return;
    }
    pending.leadSent = true;
    const send = () => {
      const body = doneFormData(pending.form, true);
      fetch(formPostUrl(pending.form), {
        method: 'POST',
        body,
        credentials: 'same-origin',
        keepalive: !!beacon,
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
          Accept: 'application/json',
        },
      }).catch(() => {});
    };
    if (beacon || pending.ok) {
      send();
      return;
    }
    Promise.resolve(pending.req).then((res) => {
      if (res && res.ok && !pending.failed) {
        send();
      }
    }, () => {});
  }

  function flushReminderDone() {
    if (donePending) {
      if (!donePending.sent) {
        commitReminderDone(donePending, true);
      } else {
        closeLinkedLead(donePending, true);
      }
      donePending = null;
    }
    document.querySelectorAll('[data-js="tap"]').forEach((form) => {
      const pending = form._flowTapPending;
      if (!pending || pending.sent) {
        return;
      }
      pending.sent = true;
      window.clearTimeout(pending.timer);
      postInPlace(form).catch(() => {});
    });
  }

  window.addEventListener('pagehide', flushReminderDone);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
      flushReminderDone();
    }
  });

  document.addEventListener('pointerdown', (event) => {
    const onTag = eventPath(event).some((node) => node && node.closest && node.closest('[data-js="tag"], [data-js="vunnen"]'));
    if (onTag) {
      flowTagPointerAt = Date.now();
    }
  }, true);

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!form || !form.classList || !form.classList.contains('check-form') || !form.closest('.apple-list .item')) {
      return;
    }
    const submitter = event.submitter || null;
    const fromTag = (Date.now() - flowTagPointerAt) < 500;
    const donePlan = (typeof flowReminderDoneSubmit === 'function')
      ? flowReminderDoneSubmit(!!submitter, !!(submitter && submitter.classList && (submitter.classList.contains('check') || submitter.classList.contains('item-klar'))), fromTag)
      : (fromTag ? 'ignore' : 'done');
    if (donePlan !== 'done') {
      event.preventDefault();
      event.stopPropagation();
      return;
    }
    const row = form.closest('.apple-list .item');
    event.preventDefault();
    if (row.classList.contains('is-done') && !row._flowDonePending) {
      row.classList.remove('is-done');
      const data = new FormData(form);
      data.set('done', '0');
      fetch(formPostUrl(form), {
        method: 'POST',
        body: data,
        credentials: 'same-origin',
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
          Accept: 'application/json',
        },
      }).then((res) => {
        if (!res.ok) {
          throw new Error('post');
        }
        const check = form.querySelector('.check');
        if (check) {
          check.setAttribute('aria-label', 'Markera som klar');
        }
        showReminderBar('Öppen igen.', 1600);
      }).catch(() => {
        row.classList.add('is-done');
        showReminderBar('Kunde inte spara.', 2800);
      });
      return;
    }
    markReminderDone(form);
  }, true);

  /* —— Mobil: svep vänster = knuffa 2 dagar, svep höger = klar och stäng lead —— */
  const SWIPE_SNOOZE_PX = 80;
  const SWIPE_MAX_PX = 120;

  function swipeRowFrom(target) {
    const row = target && target.closest ? target.closest('.apple-list .item') : null;
    if (!row || row.classList.contains('is-open') || row.classList.contains('is-done') || row._flowDonePending) {
      return null;
    }
    if (target.closest('a.item-kontakt, a[href^="tel:"], button, input, textarea, select, form')) {
      return null;
    }
    return row.querySelector('[data-js="snooze"] input[name="by"][value="2d"]') ? row : null;
  }

  let swipe = null;

  function resetSwipe(row) {
    row.style.transition = 'transform 160ms ease';
    row.style.transform = '';
    row.classList.remove('is-swiping', 'is-swipe-armed');
    window.setTimeout(() => {
      row.style.transition = '';
      row._flowSwiping = false;
    }, 180);
  }

  document.addEventListener('pointerdown', (event) => {
    if (event.pointerType === 'mouse' && event.button !== 0) {
      return;
    }
    if (event.pointerType !== 'mouse' && !event.isPrimary) {
      return;
    }
    const row = swipeRowFrom(event.target);
    if (!row) {
      return;
    }
    swipe = {
      row,
      id: event.pointerId,
      pointerType: event.pointerType,
      x: event.clientX,
      y: event.clientY,
      dx: 0,
      active: false,
      dead: false,
      dir: 0,
    };
  }, { passive: true });

  document.addEventListener('pointermove', (event) => {
    if (!swipe || event.pointerId !== swipe.id || swipe.dead) {
      return;
    }
    const dx = event.clientX - swipe.x;
    const dy = event.clientY - swipe.y;
    if (!swipe.active) {
      if (Math.abs(dy) > 10 && Math.abs(dy) > Math.abs(dx)) {
        swipe.dead = true; // scroll
        return;
      }
      if (Math.abs(dx) < 12) {
        return;
      }
      swipe.dir = dx > 0 ? 1 : -1;
      swipe.active = true;
      swipe.row._flowSwiping = true;
      swipe.row.classList.add('is-swiping');
    }
    const dir = swipe.dir || (dx > 0 ? 1 : -1);
    swipe.dx = dir > 0
      ? Math.min(SWIPE_MAX_PX, Math.max(0, dx))
      : Math.max(-SWIPE_MAX_PX, Math.min(0, dx));
    swipe.row.style.transform = 'translateX(' + swipe.dx + 'px)';
    const armed = dir > 0 ? swipe.dx >= SWIPE_SNOOZE_PX : swipe.dx <= -SWIPE_SNOOZE_PX;
    swipe.row.classList.toggle('is-swipe-armed', armed);
    swipe.row.classList.toggle('is-swipe-close', dir > 0 && armed);
  }, { passive: true });

  function endSwipe(event) {
    if (!swipe || (event && event.pointerId !== swipe.id)) {
      return;
    }
    const s = swipe;
    swipe = null;
    const dx = event && typeof event.clientX === 'number' ? event.clientX - s.x : s.dx;
    const dy = event && typeof event.clientY === 'number' ? event.clientY - s.y : 0;
    const gesture = window.flowReminderGesture(s.pointerType, dx, dy, event ? event.type : '');
    if (s.active) {
      s.row.classList.remove('is-swipe-close');
      resetSwipe(s.row);
    }
    if (gesture !== 'open') {
      s.row._flowSwipeClickBlock = Date.now();
    }
    if (gesture === 'open') {
      openReminderRow(s.row);
      return;
    }
    if (gesture === 'done') {
      const check = s.row.querySelector('.check-form');
      if (check) {
        markReminderDone(check, true);
      }
      return;
    }
    if (gesture !== 'snooze') {
      return;
    }
    const input = s.row.querySelector('[data-js="snooze"] input[name="by"][value="2d"]');
    const form = input ? input.form : null;
    if (!form) {
      return;
    }
    if (typeof form.requestSubmit === 'function') {
      form.requestSubmit();
    } else {
      form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
    }
  }

  document.addEventListener('pointerup', endSwipe, true);
  document.addEventListener('pointercancel', endSwipe, true);
  document.addEventListener('click', (event) => {
    const row = event.target && event.target.closest ? event.target.closest('.apple-list .item') : null;
    if (row && row._flowSwipeClickBlock && Date.now() - row._flowSwipeClickBlock < 400) {
      event.preventDefault();
      event.stopPropagation();
      event.stopImmediatePropagation();
    }
  }, true);

  function flowBootCalendar() {
  const sheet = document.getElementById('booking-sheet');
  const bookingForm = document.getElementById('booking-form');
  if (!sheet || !bookingForm) {
    return;
  }
  if (sheet.dataset.flowCalBoot === '1') {
    if (typeof window.flowRebindCalendar === 'function') {
      window.flowRebindCalendar();
    }
    if (typeof window.flowFillCalendar === 'function') {
      window.flowFillCalendar();
    }
    if (typeof window.flowOpenFromReminder === 'function') {
      try {
        window.flowOpenFromReminder();
      } catch {
        // Förifylld bokning får inte lämna kalendern utan klick.
      }
    }
    return;
  }
  if (window.__flowCalBound) {
    window.__flowShellFallback = true;
    return;
  }
  window.__flowCalBound = true;
  sheet.dataset.flowCalBoot = '1';

  const action = document.getElementById('booking-action');
  const idField = document.getElementById('booking-id');
  const starts = document.getElementById('booking-starts');
  const ends = document.getElementById('booking-ends');
  const whenLabel = document.getElementById('booking-when-label');
  const whenDate = document.getElementById('booking-when-date');
  const whenTimes = document.getElementById('booking-when-times');
  const whenDays = document.getElementById('booking-when-days');
  const startDay = document.getElementById('booking-start-day');
  const dayCount = document.getElementById('booking-day-count');
  const startTime = document.getElementById('booking-start-time');
  const endTime = document.getElementById('booking-end-time');
  const customer = document.getElementById('booking-customer');
  const email = document.getElementById('booking-email');
  const emailEdit = document.getElementById('booking-email-edit');
  const emailLink = document.getElementById('booking-email-link');
  const phone = document.getElementById('booking-phone');
  const phoneEdit = document.getElementById('booking-phone-edit');
  const phoneLink = document.getElementById('booking-phone-link');
  const address = document.getElementById('booking-address');
  const notes = document.getElementById('booking-notes');
  const save = document.getElementById('booking-save');
  const delBtn = document.getElementById('booking-delete');
  const moreBox = document.getElementById('booking-more');
  const repRow = document.getElementById('booking-rep');
  const repAsk = document.getElementById('booking-rep-ask');
  const seriesIdField = document.getElementById('booking-series-id');
  const occDateField = document.getElementById('booking-occ-date');
  const scopeField = document.getElementById('booking-scope');
  const REP_LONG = ['', 'måndag', 'tisdag', 'onsdag', 'torsdag', 'fredag', 'lördag', 'söndag'];
  const REP_SHORT = ['', 'mån', 'tis', 'ons', 'tors', 'fre', 'lör', 'sön'];
  const REP_MONTHS = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
  function showMore(on) {
    if (moreBox) {
      moreBox.hidden = !on;
      moreBox.open = false;
    }
    document.dispatchEvent(new CustomEvent('flow:cal-edit', { detail: on ? sheetEditEl : null }));
  }
  function calIsPhone() {
    return typeof window.matchMedia === 'function' && window.matchMedia('(max-width: 719px)').matches;
  }
  function calBoot() {
    const el = document.getElementById('flow-cal-boot');
    try {
      return JSON.parse((el && el.textContent) || 'null') || {};
    } catch {
      return {};
    }
  }
  const pointer = document.getElementById('outlook-pointer');

  const whoJob = bookingForm.querySelector('[data-js="who-job"]');
  const whoJobLabel = bookingForm.querySelector('[data-js="who-job-label"]');

  function paintWhoJob() {
    const names = [...bookingForm.querySelectorAll('input[name="assignees[]"]:checked')].map((box) => box.value);
    const jobs = [...bookingForm.querySelectorAll('input[name="job_types[]"]:checked')].map((box) =>
      box.closest('label')?.querySelector('span')?.textContent || box.value
    );
    const parts = [jobs.join(', '), names.join(', ')].filter(Boolean);
    if (whoJobLabel) {
      // Kundtexten bara när PHP satt data-copy-core på details.who-job (flow_copy_attr); Flow får den gamla.
      const copyCore = whoJob?.dataset.copyCore === '1';
      whoJobLabel.textContent = parts.join(' · ') || (copyCore ? 'Vem åker och vad gäller det?' : 'Vem · Typ');
    }
  }

  function resetJob(value) {
    const wanted = new Set(
      String(value || '')
        .split(',')
        .map((job) => job.trim().toLowerCase())
        .filter(Boolean)
    );
    bookingForm.querySelectorAll('input[name="job_types[]"]').forEach((box) => {
      box.checked = wanted.has(box.value);
    });
    paintWhoJob();
  }

  function bookingPhoneValue(raw) {
    const digits = String(raw || '').replace(/\D+/g, '');
    if (!digits) {
      return '';
    }
    const idx = digits.indexOf('7');
    if (idx === -1) {
      return digits;
    }
    return `+46${digits.slice(idx)}`;
  }

  function setSheetEmail(value) {
    const next = String(value || '').trim();
    if (email) {
      email.value = next;
    }
    if (emailEdit && emailEdit !== email) {
      emailEdit.value = next;
    }
    if (!emailLink) {
      return;
    }
    if (next) {
      emailLink.hidden = false;
      emailLink.href = `mailto:${next}`;
      emailLink.textContent = next;
      return;
    }
    emailLink.hidden = true;
    emailLink.removeAttribute('href');
    emailLink.textContent = '';
  }

  function setSheetPhone(value) {
    const next = bookingPhoneValue(value);
    if (phone) {
      phone.value = next;
    }
    if (phoneEdit && phoneEdit !== phone) {
      phoneEdit.value = next;
    }
    if (!phoneLink) {
      return;
    }
    if (next) {
      phoneLink.hidden = false;
      phoneLink.href = `tel:${next}`;
      phoneLink.textContent = next;
      return;
    }
    phoneLink.hidden = true;
    phoneLink.removeAttribute('href');
    phoneLink.textContent = '';
  }

  function syncSheetContacts() {
    if (email) {
      const typed = emailEdit && emailEdit !== email && !emailEdit.hidden
        ? emailEdit.value
        : email.value;
      email.value = String(typed || '').trim();
    }
    if (phone) {
      const typed = phoneEdit && phoneEdit !== phone && !phoneEdit.hidden
        ? phoneEdit.value
        : phone.value;
      phone.value = bookingPhoneValue(typed);
    }
  }

  const nameSuggest = document.getElementById('booking-name-suggest');
  const companyField = document.getElementById('booking-company');
  let nameSuggestTimer = 0;
  let nameSuggestGen = 0;
  let nameSuggestHits = [];
  let nameSuggestOn = -1;

  function hideNameSuggest() {
    window.clearTimeout(nameSuggestTimer);
    nameSuggestGen += 1;
    nameSuggestHits = [];
    nameSuggestOn = -1;
    if (nameSuggest) {
      nameSuggest.innerHTML = '';
      nameSuggest.hidden = true;
    }
    if (customer) {
      customer.setAttribute('aria-expanded', 'false');
      customer.removeAttribute('aria-activedescendant');
    }
  }

  function paintNameSuggestOn() {
    if (!nameSuggest) {
      return;
    }
    nameSuggest.querySelectorAll('[role="option"]').forEach((el, i) => {
      el.classList.toggle('is-on', i === nameSuggestOn);
      if (i === nameSuggestOn && el.id) {
        customer.setAttribute('aria-activedescendant', el.id);
      }
    });
    if (nameSuggestOn < 0 && customer) {
      customer.removeAttribute('aria-activedescendant');
    }
  }

  const postalInput = document.getElementById('booking-postal');
  const cityInput = document.getElementById('booking-city');
  const contactInput = document.getElementById('booking-contact');

  function sheetPostal(raw) {
    const digits = String(raw || '').replace(/\D/g, '');
    if (digits.length === 5) {
      return `${digits.slice(0, 3)} ${digits.slice(3)}`;
    }
    return String(raw || '').trim();
  }

  function sheetCity(raw) {
    return String(raw || '').trim();
  }

  function applyReminderHit(hit) {
    if (!hit) {
      return;
    }
    customer.value = String(hit.name || '');
    setSheetEmail(hit.email || '');
    setSheetPhone(hit.phone || '');
    if (address) {
      address.value = String(hit.address || hit.street || '');
    }
    if (postalInput) {
      postalInput.value = sheetPostal(hit.postal || '');
    }
    if (cityInput) {
      cityInput.value = sheetCity(hit.city || '', hit.postal || '');
    }
    if (contactInput) {
      contactInput.value = String(hit.contact_id || '');
    }
    if (notes && String(hit.notes || '').trim() !== '') {
      notes.value = String(hit.notes || '');
      growNote(notes);
    }
    hideNameSuggest();
    sheetUserEdited = true;
    if (sheet.open) {
      placeCard(null);
    }
  }

  // Uppslag på e-post: finns en kontakt hos samma kund fylls fälten och bokningen kopplas (#1120). Skapar aldrig en kontakt.
  const contactPopup = sheet.querySelector('[data-js="contact-popup"]');
  const contactPopupClose = sheet.querySelector('[data-js="contact-popup-close"]');
  if (contactPopupClose && contactPopup) {
    contactPopupClose.addEventListener('click', () => {
      contactPopup.hidden = true;
    });
  }
  function lookupContactByEmail() {
    const value = email ? email.value.trim() : '';
    if (!value || (contactInput && contactInput.value) || !/^\S+@\S+\.\S+$/.test(value)) {
      return;
    }
    const body = new URLSearchParams({ action: 'booking.contact_by_email', email: value });
    fetch(bookingForm.getAttribute('action') || window.location.pathname, {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
        Accept: 'application/json',
      },
    }).then((res) => (res.ok ? res.json() : null)).then((data) => {
      const hit = data && data.contact;
      if (!hit || !hit.contact_id || (email && email.value.trim() !== value)) {
        return;
      }
      customer.value = String(hit.name || '');
      setSheetPhone(hit.phone || '');
      if (address) {
        address.value = String(hit.address || '');
      }
      if (postalInput) {
        postalInput.value = sheetPostal(hit.postal_code || '');
      }
      if (cityInput) {
        cityInput.value = sheetCity(hit.city || '');
      }
      if (contactInput) {
        contactInput.value = String(hit.contact_id);
      }
      sheetUserEdited = true;
      if (contactPopup) {
        contactPopup.hidden = false;
      }
    }).catch(() => {});
  }
  if (email) {
    email.addEventListener('change', lookupContactByEmail);
  }

  function clearBookingWhen() {
    starts.value = '';
    ends.value = '';
    sheet.classList.remove('is-allday');
    if (whenLabel) {
      whenLabel.textContent = 'Välj datum och tid';
    }
    if (whenDate) {
      whenDate.hidden = true;
    }
    if (whenTimes) {
      whenTimes.hidden = false;
    }
    if (whenDays) {
      whenDays.hidden = true;
    }
    if (startDay) {
      startDay.value = '';
      startDay.required = true;
      startDay.disabled = false;
    }
    paintSvDay();
    if (dayCount) {
      dayCount.required = false;
      dayCount.disabled = true;
    }
    if (startTime) {
      startTime.value = '';
      startTime.required = true;
    }
    if (endTime) {
      endTime.value = '';
      endTime.required = true;
    }
    showWhenError('');
    if (save) {
      save.disabled = false;
    }
  }

  function reminderPresetDate() {
    const now = new Date();
    const day = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 7);
    return `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())}`;
  }

  function openCreateFromReminder(hit, anchor) {
    action.value = 'booking.create';
    idField.value = '';
    repOpen(null);
    clearBookingWhen();
    const presetDate = reminderPresetDate();
    setWhen((hit && hit.starts) || `${presetDate}T09:00`, (hit && hit.ends) || `${presetDate}T10:00`);
    customer.value = '';
    setSheetEmail('');
    setSheetPhone('');
    if (address) {
      address.value = '';
    }
    if (postalInput) {
      postalInput.value = '';
    }
    if (cityInput) {
      cityInput.value = '';
    }
    if (contactInput) {
      contactInput.value = '';
    }
    if (notes) {
      notes.value = '';
    }
    hideNameSuggest();
    resetJob('');
    setAssignees(defaultAssignees());
    showMore(false);
    applyReminderHit(hit);
    if (hit && hit.assignee) {
      setAssignees([String(hit.assignee)]);
    }
    showSheet(anchor || sheet, 'none');
  }

  function openFromReminderSeed() {
    const fromReminderSeed = document.getElementById('from-reminder-seed');
    if (!fromReminderSeed || fromReminderSeed.getAttribute('data-consumed') === '1') {
      return;
    }
    let hit = null;
    try {
      hit = JSON.parse(fromReminderSeed.textContent || 'null');
    } catch {
      hit = null;
    }
    if (!hit || typeof hit !== 'object') {
      return;
    }
    fromReminderSeed.setAttribute('data-consumed', '1');
    const anchor = document.querySelector('[data-js="new-booking"]') || sheet;
    openCreateFromReminder(hit, anchor);
    // Ta bort from_reminder ur adressen så en omladdning inte öppnar arket igen.
    try {
      const url = new URL(window.location.href);
      url.searchParams.delete('from_reminder');
      url.searchParams.delete('kontakt');
      history.replaceState(null, '', url.pathname + url.search + url.hash);
    } catch {
      // replaceState kan nekas på vissa origins; arket är ändå öppet.
    }
  }

  function showNameSuggest(hits) {
    if (!nameSuggest) {
      return;
    }
    nameSuggestHits = Array.isArray(hits) ? hits : [];
    nameSuggestOn = -1;
    nameSuggest.innerHTML = '';
    if (!nameSuggestHits.length) {
      nameSuggest.hidden = true;
      customer.setAttribute('aria-expanded', 'false');
      return;
    }
    nameSuggestHits.forEach((hit, i) => {
      const li = document.createElement('li');
      li.setAttribute('role', 'option');
      li.id = `booking-name-hit-${hit.id || i}`;
      const nameEl = document.createElement('span');
      nameEl.className = 'booking-name-suggest-name';
      nameEl.textContent = hit.name || '';
      li.appendChild(nameEl);
      const suggestAddress = hit.display || hit.address;
      if (suggestAddress) {
        const addrEl = document.createElement('span');
        addrEl.className = 'booking-name-suggest-addr';
        addrEl.textContent = suggestAddress;
        li.appendChild(addrEl);
      }
      nameSuggest.appendChild(li);
    });
    nameSuggest.hidden = false;
    customer.setAttribute('aria-expanded', 'true');
    if (sheet.open) {
      placeCard(null);
    }
  }

  function requestNameSuggest(raw) {
    const query = String(raw || '').trim();
    window.clearTimeout(nameSuggestTimer);
    if (query.length < 3) {
      hideNameSuggest();
      return;
    }
    nameSuggestTimer = window.setTimeout(() => {
      const gen = ++nameSuggestGen;
      const action = bookingForm.getAttribute('action') || window.location.pathname;
      const url = new URL(action, window.location.origin);
      url.searchParams.set('intent', 'reminder-names');
      url.searchParams.set('format', 'json');
      url.searchParams.set('q', query);
      if (companyField && companyField.value) {
        url.searchParams.set('co', companyField.value);
      }
      fetch(url.toString(), {
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
      }).then((res) => {
        if (!res.ok) {
          throw new Error('name-suggest');
        }
        return res.json();
      }).then((data) => {
        if (gen !== nameSuggestGen) {
          return;
        }
        showNameSuggest(Array.isArray(data.hits) ? data.hits : []);
      }).catch(() => {
        if (gen === nameSuggestGen) {
          hideNameSuggest();
        }
      });
    }, 200);
  }

  if (customer && nameSuggest) {
    customer.addEventListener('input', () => {
      if (contactInput) {
        contactInput.value = '';
      }
      requestNameSuggest(customer.value);
    });
    customer.addEventListener('keydown', (event) => {
      if (nameSuggest.hidden || !nameSuggestHits.length) {
        if (event.key === 'Escape') {
          hideNameSuggest();
        }
        return;
      }
      if (event.key === 'ArrowDown') {
        event.preventDefault();
        nameSuggestOn = nameSuggestOn < nameSuggestHits.length - 1 ? nameSuggestOn + 1 : 0;
        paintNameSuggestOn();
        return;
      }
      if (event.key === 'ArrowUp') {
        event.preventDefault();
        nameSuggestOn = nameSuggestOn > 0 ? nameSuggestOn - 1 : nameSuggestHits.length - 1;
        paintNameSuggestOn();
        return;
      }
      if (event.key === 'Enter' && nameSuggestOn >= 0) {
        event.preventDefault();
        applyReminderHit(nameSuggestHits[nameSuggestOn]);
        return;
      }
      if (event.key === 'Escape') {
        event.preventDefault();
        hideNameSuggest();
      }
    });
    nameSuggest.addEventListener('pointerdown', (event) => {
      const item = event.target.closest('[role="option"]');
      if (!item || !nameSuggest.contains(item)) {
        return;
      }
      event.preventDefault();
      const idx = Array.prototype.indexOf.call(nameSuggest.querySelectorAll('[role="option"]'), item);
      applyReminderHit(nameSuggestHits[idx]);
    });
    customer.addEventListener('blur', () => {
      window.setTimeout(() => {
        if (document.activeElement === customer || (nameSuggest && nameSuggest.contains(document.activeElement))) {
          return;
        }
        hideNameSuggest();
      }, 160);
    });
  }

  const phoneField = phoneEdit && phoneEdit !== phone ? phoneEdit : phone;
  if (phoneField) {
    phoneField.addEventListener('blur', () => {
      const next = bookingPhoneValue(phoneField.value);
      if (phoneField.value !== next) {
        phoneField.value = next;
      }
    });
  }

  function namesFrom(csv) {
    return String(csv || '')
      .split(',')
      .map((name) => name.trim())
      .filter(Boolean);
  }

  function setAssignees(names) {
    const chosen = new Set(names);
    bookingForm.querySelectorAll('input[name="assignees[]"]').forEach((box) => {
      box.checked = chosen.has(box.value);
    });
    paintWhoJob();
  }

  function defaultAssignees() {
    const group = bookingForm.querySelector('[data-js="assignee-chips"]');
    return namesFrom(group?.dataset.default || '');
  }

  function solDefaultAssignee() {
    if (String(calBoot().company || '') === 'branch') {
      return '';
    }
    const box = bookingForm.querySelector('input[name="job_types[]"][value="sol"]');
    return box && box.dataset.who ? String(box.dataset.who) : '';
  }


  function pad(n) {
    return String(n).padStart(2, '0');
  }

  function parseStamp(value) {
    const [date, time] = String(value || '').split('T');
    if (!date || !time) {
      return null;
    }
    const [y, m, d] = date.split('-').map(Number);
    const [hh, mm] = time.split(':').map(Number);
    return new Date(y, m - 1, d, hh, mm || 0, 0, 0);
  }

  function stampOf(date) {
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
  }

  function formatWhen(startIso, endIso) {
    const s = parseStamp(startIso);
    const e = parseStamp(endIso);
    if (!s || !e) {
      return '';
    }
    const days = ['sön', 'mån', 'tis', 'ons', 'tor', 'fre', 'lör'];
    return `${days[s.getDay()]} ${s.getDate()}/${s.getMonth() + 1} ${pad(s.getHours())}:${pad(s.getMinutes())}–${pad(e.getHours())}:${pad(e.getMinutes())}`;
  }

  function timePart(value) {
    const match = String(value || '').match(/^(\d{2}:\d{2})/);
    return match ? match[1] : '';
  }

  const whenError = document.getElementById('booking-when-error');

  function clockMinutes(clock) {
    const match = String(clock || '').match(/^(\d{2}):(\d{2})/);
    if (!match) {
      return null;
    }
    return (Number(match[1]) * 60) + Number(match[2]);
  }

  function minutesToClock(total) {
    const clamped = Math.max(0, Math.min((23 * 60) + 30, total));
    return `${pad(Math.floor(clamped / 60))}:${pad(clamped % 60)}`;
  }

  function snapHalfMinutes(total) {
    const rem = ((total % 30) + 30) % 30;
    if (rem === 0) {
      return total;
    }
    return rem < 15 ? total - rem : total + (30 - rem);
  }

  function durationMinutes(startIso, endIso) {
    const s = parseStamp(startIso);
    const e = parseStamp(endIso);
    if (!s || !e) {
      return null;
    }
    return Math.round((e.getTime() - s.getTime()) / 60000);
  }

  function snapTimed(startIso, endIso) {
    const s = parseStamp(startIso);
    if (!s) {
      return { start: startIso, end: endIso };
    }
    const day = `${s.getFullYear()}-${pad(s.getMonth() + 1)}-${pad(s.getDate())}`;
    let startMin = snapHalfMinutes((s.getHours() * 60) + s.getMinutes());
    if (startMin > (23 * 60) + 30) {
      startMin = (23 * 60) + 30;
    }
    const e = parseStamp(endIso);
    let endMin = e ? snapHalfMinutes((e.getHours() * 60) + e.getMinutes()) : null;
    if (endMin !== null && endMin > (23 * 60) + 30) {
      endMin = (23 * 60) + 30;
    }
    return {
      start: `${day}T${minutesToClock(startMin)}`,
      end: endMin === null ? endIso : `${day}T${minutesToClock(endMin)}`,
    };
  }

  function showWhenError(message) {
    if (!whenError) {
      return;
    }
    const text = String(message || '');
    whenError.hidden = text === '';
    whenError.textContent = text;
  }

  function guardHalfHourChoices() {
    if (!startTime || !endTime || startTime.tagName !== 'SELECT' || endTime.tagName !== 'SELECT') {
      return;
    }
    Array.from(startTime.options).forEach((opt) => {
      opt.disabled = false;
    });
    Array.from(endTime.options).forEach((opt) => {
      opt.disabled = false;
    });
  }

  function paintDurationError() {
    const allDay = isAllDay(starts.value, ends.value) || (sheet && sheet.classList.contains('is-allday'));
    if (!allDay) {
      guardHalfHourChoices();
    }
    const minutes = durationMinutes(starts.value, ends.value);
    const short = !allDay && minutes !== null && minutes < 60;
    showWhenError(short ? 'Bokningen måste vara minst en timme.' : '');
    if (save && bookingForm.getAttribute('data-busy') !== '1') {
      save.disabled = false;
    }
    return short;
  }

  function addMinutes(startIso, minutes) {
    const d = parseStamp(startIso);
    if (!d) {
      return startIso;
    }
    d.setMinutes(d.getMinutes() + minutes);
    return stampOf(d);
  }

  function isAllDay(startIso, endIso) {
    const s = parseStamp(startIso);
    const e = parseStamp(endIso);
    if (!s || !e) {
      return false;
    }
    return s.getHours() === 0 && s.getMinutes() === 0 && e.getHours() === 0 && e.getMinutes() === 0 && e.getTime() > s.getTime();
  }

  function formatDays(startIso, endIso) {
    const s = parseStamp(startIso);
    const e = parseStamp(endIso);
    if (!s || !e) {
      return '';
    }
    const days = ['sön', 'mån', 'tis', 'ons', 'tor', 'fre', 'lör'];
    const last = new Date(e.getTime());
    last.setDate(last.getDate() - 1);
    const a = `${days[s.getDay()]} ${s.getDate()}/${s.getMonth() + 1}`;
    if (last.getFullYear() === s.getFullYear() && last.getMonth() === s.getMonth() && last.getDate() === s.getDate()) {
      return a;
    }
    return `${a}–${days[last.getDay()]} ${last.getDate()}/${last.getMonth() + 1}`;
  }

  function isWeekday(date) {
    const day = date.getDay();
    return day !== 0 && day !== 6;
  }

  function nextWeekday(date) {
    const d = new Date(date.getTime());
    while (!isWeekday(d)) {
      d.setDate(d.getDate() + 1);
    }
    return d;
  }

  function weekdayCount(startIso, endIso) {
    const s = parseStamp(String(startIso || '').slice(0, 10) + 'T00:00');
    const e = parseStamp(String(endIso || '').slice(0, 10) + 'T00:00');
    if (!s || !e || e.getTime() <= s.getTime()) {
      return 1;
    }
    let n = 0;
    const d = new Date(s.getTime());
    while (d.getTime() < e.getTime()) {
      if (isWeekday(d)) {
        n++;
      }
      d.setDate(d.getDate() + 1);
    }
    return Math.max(1, Math.min(10, n));
  }

  function addWeekdays(startIso, days) {
    const raw = String(startIso || '').slice(0, 10);
    let d = parseStamp(`${raw}T00:00`);
    if (!d) {
      return `${raw}T00:00`;
    }
    d = nextWeekday(d);
    let left = Math.max(1, Math.min(10, days));
    while (left > 0) {
      if (isWeekday(d)) {
        left--;
        if (left === 0) {
          d.setDate(d.getDate() + 1);
          return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T00:00`;
        }
      }
      d.setDate(d.getDate() + 1);
    }
    return stampOf(d);
  }

  const startDaySv = document.getElementById('booking-start-day-sv');
  const SV_DAYS = ['sön', 'mån', 'tis', 'ons', 'tor', 'fre', 'lör'];
  const SV_MONTHS = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
  /* Datumfältet visar «ons 7 okt» oavsett webbläsarens språk; värdet är fortfarande ISO. */
  function paintSvDay() {
    if (!startDaySv || !startDay) {
      return;
    }
    const m = String(startDay.value || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!m) {
      startDaySv.textContent = 'Välj dag';
      return;
    }
    const dt = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
    let label = SV_DAYS[dt.getDay()] + ' ' + dt.getDate() + ' ' + SV_MONTHS[dt.getMonth()];
    if (dt.getFullYear() !== new Date().getFullYear()) {
      label += ' ' + dt.getFullYear();
    }
    startDaySv.textContent = label;
  }
  if (startDay) {
    startDay.addEventListener('click', () => {
      if (typeof startDay.showPicker === 'function') {
        try {
          startDay.showPicker();
        } catch {
          // Picker kan nekas utan användargest; fältet går ändå att skriva i.
        }
      }
    });
    startDay.addEventListener('input', paintSvDay);
    startDay.addEventListener('change', paintSvDay);
  }

  function setWhen(startIso, endIso) {
    let start = startIso || '';
    let end = endIso || '';
    const allDay = isAllDay(start, end);
    if (!allDay) {
      const snapped = snapTimed(start, end);
      start = snapped.start;
      end = snapped.end;
    }
    let s = parseStamp(start);
    let e = parseStamp(end);
    if (!allDay && s && e && e.getTime() <= s.getTime()) {
      end = addMinutes(start, 60);
      e = parseStamp(end);
    } else if (!allDay && s && !e) {
      end = addMinutes(start, 60);
      e = parseStamp(end);
    }
    starts.value = start;
    ends.value = end;
    if (whenLabel) {
      whenLabel.textContent = allDay ? formatDays(start, end) : formatWhen(start, end);
    }
    sheet.classList.toggle('is-allday', allDay);
    if (whenDate) {
      whenDate.hidden = true;
    }
    if (whenTimes) {
      whenTimes.hidden = allDay;
    }
    if (whenDays) {
      whenDays.hidden = !allDay;
    }
    if (startDay) {
      startDay.required = true;
      startDay.disabled = false;
      if (s) {
        const day = allDay ? nextWeekday(new Date(s.getFullYear(), s.getMonth(), s.getDate())) : s;
        startDay.value = `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())}`;
      }
    }
    paintSvDay();
    if (dayCount) {
      dayCount.required = allDay;
      dayCount.disabled = !allDay;
      if (allDay) {
        dayCount.value = String(weekdayCount(start, end));
      }
    }
    if (startTime) {
      startTime.required = !allDay;
      if (s && !allDay) {
        startTime.value = `${pad(s.getHours())}:${pad(s.getMinutes())}`;
      }
    }
    if (endTime) {
      endTime.required = !allDay;
      if (e && !allDay) {
        endTime.value = `${pad(e.getHours())}:${pad(e.getMinutes())}`;
      }
    }
    paintDurationError();
    repSync();
    repRefresh();
  }

  function bookingDayValue() {
    if (startDay && /^\d{4}-\d{2}-\d{2}$/.test(startDay.value)) {
      return startDay.value;
    }
    const fromHidden = String(starts.value || '').slice(0, 10);
    return /^\d{4}-\d{2}-\d{2}$/.test(fromHidden) ? fromHidden : '';
  }

  function syncWhenFromTimes() {
    if (isAllDay(starts.value, ends.value) || (sheet && sheet.classList.contains('is-allday'))) {
      return;
    }
    const date = bookingDayValue();
    if (!date || !startTime) {
      return;
    }
    const startClock = timePart(startTime.value);
    if (!startClock) {
      return;
    }
    const endClock = timePart(endTime ? endTime.value : '');
    setWhen(`${date}T${startClock}`, endClock ? `${date}T${endClock}` : addMinutes(`${date}T${startClock}`, 60));
  }

  function syncWhenFromDays() {
    const date = bookingDayValue();
    if (!date) {
      return;
    }
    const n = dayCount ? parseInt(dayCount.value, 10) || 1 : 1;
    const start = `${date}T00:00`;
    setWhen(start, addWeekdays(start, n));
  }

  if (startTime) {
    startTime.addEventListener('change', syncWhenFromTimes);
    startTime.addEventListener('input', syncWhenFromTimes);
  }
  if (endTime) {
    endTime.addEventListener('change', syncWhenFromTimes);
    endTime.addEventListener('input', syncWhenFromTimes);
  }
  if (startDay) {
    const dayWrap = startDay.closest('.when-day');
    if (dayWrap) {
      dayWrap.addEventListener('click', (event) => {
        if (startDay.disabled || sheet.classList.contains('is-blocking-pickers')) {
          return;
        }
        if (event.target === startDay) {
          return;
        }
        if (typeof startDay.showPicker === 'function') {
          try {
            startDay.showPicker();
          } catch {
            startDay.focus();
          }
        } else {
          startDay.focus();
        }
      });
    }
    startDay.addEventListener('change', () => {
      if (isAllDay(starts.value, ends.value) || (sheet && sheet.classList.contains('is-allday'))) {
        syncWhenFromDays();
        return;
      }
      syncWhenFromTimes();
    });
  }
  if (dayCount) {
    dayCount.addEventListener('change', syncWhenFromDays);
  }
  function bookingSaveButtons() {
    const list = [];
    if (save) {
      list.push(save);
    }
    const extra = sheet.querySelector('[data-js="sheet-discard-save"]');
    if (extra && extra !== save) {
      list.push(extra);
    }
    return list;
  }

  function lockBookingSubmit() {
    bookingForm.setAttribute('data-busy', '1');
    bookingSaveButtons().forEach((btn) => {
      btn.setAttribute('aria-busy', 'true');
      btn.disabled = true;
    });
  }

  function releaseBookingSubmit() {
    bookingForm.removeAttribute('data-busy');
    bookingSaveButtons().forEach((btn) => {
      btn.removeAttribute('aria-busy');
      btn.disabled = false;
    });
  }

  /* ---- Återkommande bokningar (kö punkt 8) ----
     Raden Upprepa under «När» och frågan «Bara den här gången / Den här och kommande gånger / Hela serien» vid Spara,
     Avboka och dra-flytt av en förekomst. Servern får series_id + occ_date + scope, aldrig förekomstens syntetiska id.
     En vanlig bokning går orörd genom alla grenar här (series_id är tomt). */

  function repPart(name) {
    return repRow ? repRow.querySelector('[data-js="' + name + '"]') : null;
  }

  function repChecked(name) {
    const el = bookingForm.querySelector('input[name="' + name + '"]:checked');
    return el ? el.value : '';
  }

  function repSetRadio(name, value) {
    bookingForm.querySelectorAll('input[name="' + name + '"]').forEach((el) => {
      el.checked = el.value === value;
    });
  }

  function repDayList() {
    return [...bookingForm.querySelectorAll('input[name="rep_days[]"]:checked')]
      .map((el) => parseInt(el.value, 10)).filter((n) => n >= 1 && n <= 7).sort((a, b) => a - b);
  }

  function repSetDays(csv) {
    const on = String(csv || '').split(',').map((n) => n.trim());
    bookingForm.querySelectorAll('input[name="rep_days[]"]').forEach((el) => {
      el.checked = on.includes(el.value);
    });
  }

  function repDate(ymd) {
    const m = String(ymd || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
    return m ? new Date(parseInt(m[1], 10), parseInt(m[2], 10) - 1, parseInt(m[3], 10)) : null;
  }

  function repIso(d) {
    return d.getDay() === 0 ? 7 : d.getDay();
  }

  function repLabel(d) {
    const year = d.getFullYear() !== new Date().getFullYear() ? ' ' + d.getFullYear() : '';
    return REP_SHORT[repIso(d)] + ' ' + d.getDate() + ' ' + REP_MONTHS[d.getMonth()] + year;
  }

  function repList(items, names) {
    const list = items.map((n) => names[n]);
    const last = list.pop();
    return list.length ? list.join(', ') + ' och ' + last : (last || '');
  }

  function repOrdinal(n) {
    return n + ([11, 12, 13].includes(n % 100) || ![1, 2].includes(n % 10) ? ':e' : ':a');
  }

  function repMonday(d) {
    return new Date(d.getFullYear(), d.getMonth(), d.getDate() - (repIso(d) - 1));
  }

  // Första träffen på eller efter start (vecka: vald veckodag i en aktiv vecka räknat från startveckan).
  function repFirst(freq, days, start) {
    if (freq !== 'week' && freq !== 'biweek') {
      return start;
    }
    const step = freq === 'biweek' ? 2 : 1;
    for (let i = 0; i < 7 * 2 * step + 7; i += 1) {
      const d = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
      const weeks = Math.round((repMonday(d) - repMonday(start)) / 604800000);
      if (days.includes(repIso(d)) && weeks % step === 0) {
        return d;
      }
    }
    return start;
  }

  // Gångerna i en regel (samma regler som servern, src/bookings/series.php), högst `max` stycken.
  function repDates(freq, days, start, endKind, count, until, max) {
    const first = repFirst(freq, days, start);
    const out = [];
    const limit = new Date(first.getFullYear() + 5, first.getMonth(), first.getDate());
    const stop = (d) => (endKind === 'count' && out.length >= count) || out.length >= max || d > limit || (endKind === 'until' && until && d > until);
    if (freq === 'day') {
      for (let k = 0; ; k += 1) {
        const d = new Date(first.getFullYear(), first.getMonth(), first.getDate() + k);
        if (stop(d)) { break; }
        out.push(d);
      }
    } else if (freq === 'week' || freq === 'biweek') {
      const step = freq === 'biweek' ? 2 : 1;
      for (let k = 0; ; k += 1) {
        const d = new Date(first.getFullYear(), first.getMonth(), first.getDate() + k);
        if (stop(d)) { break; }
        if (days.includes(repIso(d)) && Math.round((repMonday(d) - repMonday(first)) / 604800000) % step === 0) {
          out.push(d);
        }
      }
    } else if (freq === 'month') {
      for (let m = 0; ; m += 1) {
        const dim = new Date(first.getFullYear(), first.getMonth() + m + 1, 0).getDate();
        const d = new Date(first.getFullYear(), first.getMonth() + m, Math.min(first.getDate(), dim));
        if (stop(d)) { break; }
        out.push(d);
      }
    }
    return out;
  }

  // «varje måndag och onsdag», «varannan måndag», «varje dag», «varje månad den 14:e».
  function repWhat(freq, days, dayOfMonth) {
    if (freq === 'day') { return 'varje dag'; }
    if (freq === 'month') { return 'varje månad den ' + repOrdinal(dayOfMonth); }
    return (freq === 'biweek' ? 'varannan ' : 'varje ') + repList(days, REP_LONG);
  }

  function repShortText(freq, days, dayOfMonth) {
    if (freq === 'day') { return 'Varje dag'; }
    if (freq === 'month') { return 'Varje månad den ' + repOrdinal(dayOfMonth); }
    return (freq === 'biweek' ? 'Varannan vecka' : 'Varje vecka') + ' på ' + repList(days, REP_SHORT);
  }

  function repInputs() {
    const endKind = repChecked('rep_end') || 'never';
    const countEl = bookingForm.querySelector('input[name="rep_count"]');
    const untilEl = bookingForm.querySelector('input[name="rep_until"]');
    return {
      freq: repChecked('rep_freq') || 'none',
      days: repDayList(),
      endKind,
      count: countEl ? parseInt(countEl.value, 10) || 0 : 0,
      until: untilEl ? String(untilEl.value || '') : '',
    };
  }

  // Texten under panelen. Tom vid «Aldrig». Fel i valet visas i stället för sammanfattningen.
  function repSentence(inp) {
    if (inp.freq === 'none') { return ''; }
    const startYmd = (bookingDayValue() || String(starts.value || '').slice(0, 10));
    const start = repDate(startYmd);
    if (!start) { return ''; }
    if ((inp.freq === 'week' || inp.freq === 'biweek') && !inp.days.length) { return 'Välj minst en veckodag.'; }
    if (inp.endKind === 'count' && (inp.count < 2 || inp.count > 366)) { return 'Antal gånger måste vara mellan 2 och 366.'; }
    const until = inp.endKind === 'until' ? repDate(inp.until) : null;
    const dates = repDates(inp.freq, inp.days, start, inp.endKind, inp.count, until, 400);
    if (inp.endKind === 'until' && (!until || !dates.length)) { return 'Slutdatum måste vara efter första gången.'; }
    const firstDay = dates[0] || start;
    const times = (startTime && endTime && startTime.value && endTime.value) ? ' ' + startTime.value + '–' + endTime.value : '';
    let text = 'Upprepas ' + repWhat(inp.freq, inp.days, firstDay.getDate()) + times;
    if (inp.endKind === 'count') { text += ', ' + inp.count + ' gånger'; }
    if (inp.endKind === 'never') { text += ', utan slut'; }
    text += '. Första ' + repLabel(firstDay);
    if (inp.endKind !== 'never' && dates.length) { text += ', sista ' + repLabel(dates[dates.length - 1]); }
    return text + '.';
  }

  function repSeriesMode() {
    return !!seriesIdField && seriesIdField.value !== '';
  }

  // Raden syns inte vid heldag eller när en vanlig bokning ändras (görs inte om till serie i den här versionen).
  function repSync() {
    if (!repRow) { return; }
    const allDay = sheet.classList.contains('is-allday');
    if (allDay && !repSeriesMode()) {
      repSetRadio('rep_freq', 'none');
    }
    repRow.hidden = allDay || (action.value === 'booking.update' && !repSeriesMode());
  }

  function repRefresh() {
    if (!repRow) { return; }
    const inp = repInputs();
    const days = repPart('rep-days');
    if (days) {
      days.hidden = !(inp.freq === 'week' || inp.freq === 'biweek');
    }
    if ((inp.freq === 'week' || inp.freq === 'biweek') && !inp.days.length) {
      const start = repDate(bookingDayValue() || String(starts.value || '').slice(0, 10));
      if (start) {
        repSetDays(String(repIso(start)));
        inp.days = repDayList();
      }
    }
    const val = repPart('rep-val');
    if (val) {
      const start = repDate(bookingDayValue() || String(starts.value || '').slice(0, 10));
      val.textContent = inp.freq === 'none' || !start ? 'Aldrig' : repShortText(inp.freq, inp.days, start.getDate());
      val.classList.toggle('is-set', inp.freq !== 'none');
    }
    const sum = repPart('rep-sum');
    if (sum) {
      sum.textContent = repSentence(inp);
    }
  }

  function repTogglePanel(open) {
    const panel = repPart('rep-panel');
    if (!panel) { return; }
    const next = typeof open === 'boolean' ? open : panel.hidden;
    panel.hidden = !next;
    repRow.querySelectorAll('[data-js="rep-toggle"]').forEach((btn) => btn.setAttribute('aria-expanded', next ? 'true' : 'false'));
    repRefresh();
  }

  // Formuläret öppnas: förifyll från kortets data-* (förekomst) eller nollställ (ny eller vanlig bokning).
  function repOpen(btn) {
    const ds = btn && btn.dataset && btn.dataset.series ? btn.dataset : null;
    if (seriesIdField) { seriesIdField.value = ds ? ds.series : ''; }
    if (occDateField) { occDateField.value = ds ? (ds.occ || '') : ''; }
    if (scopeField) { scopeField.value = ''; }
    if (!repRow) { return; }
    repSetRadio('rep_freq', ds ? (ds.repFreq || 'none') : 'none');
    repSetDays(ds ? ds.repDays : '');
    repSetRadio('rep_end', ds ? (ds.repEnd || 'never') : 'never');
    const countEl = bookingForm.querySelector('input[name="rep_count"]');
    const untilEl = bookingForm.querySelector('input[name="rep_until"]');
    if (countEl) { countEl.value = ds && parseInt(ds.repCount, 10) > 0 ? ds.repCount : '10'; }
    if (untilEl) { untilEl.value = ds ? (ds.repUntil || '') : ''; }
    const info = repPart('rep-info');
    const head = repPart('rep-head');
    if (info) {
      info.hidden = !ds;
      const text = repPart('rep-info-text');
      if (text) { text.textContent = ds ? (ds.seriesText || '') : ''; }
      const no = repPart('rep-series-no');
      if (no && ds) {
        no.textContent = parseInt(ds.seriesTotal, 10) > 0 ? 'Gång ' + ds.seriesNo + ' av ' + ds.seriesTotal + ' i serien' : 'Gång ' + ds.seriesNo + ' i serien';
      }
    }
    if (head) { head.hidden = !!ds; }
    repTogglePanel(false);
    repSync();
    repRefresh();
  }

  // Regeln i formuläret ändrad jämfört med förekomstens data-*.
  function repRuleChanged(ds) {
    if (!ds || !ds.series) { return false; }
    const inp = repInputs();
    const days = inp.freq === 'week' || inp.freq === 'biweek' ? inp.days.join(',') : '';
    const oldDays = ds.repFreq === 'week' || ds.repFreq === 'biweek' ? String(ds.repDays || '') : '';
    return inp.freq !== ds.repFreq || days !== oldDays || inp.endKind !== ds.repEnd
      || (inp.endKind === 'count' && String(inp.count) !== String(parseInt(ds.repCount, 10) || 0))
      || (inp.endKind === 'until' && inp.until !== String(ds.repUntil || ''));
  }

  // Frågan. Svarar med 'this', 'following' eller 'all', eller null vid Avbryt/Esc.
  // opts: {kind: 'update'|'cancel', ds, oldStart, oldEnd, newStart, newEnd, ruleChanged}
  function askSeriesScope(opts) {
    return new Promise((resolve) => {
      if (!repAsk) {
        resolve('this');
        return;
      }
      if (!repAsk.isConnected) {
        resolve(null);
        return;
      }
      const part = (name) => repAsk.querySelector('[data-js="' + name + '"]');
      const ds = opts.ds || {};
      const cancel = opts.kind === 'cancel';
      const whenParts = String(ds.when || '').split(' · ');
      const dayLabel = whenParts[0] || '';
      const oldTime = String(opts.oldStart || '').slice(11, 16) + '–' + String(opts.oldEnd || '').slice(11, 16);
      const newTime = String(opts.newStart || '').slice(11, 16) + '–' + String(opts.newEnd || '').slice(11, 16);
      const dateChanged = !cancel && String(opts.newStart || '').slice(0, 10) !== String(opts.oldStart || '').slice(0, 10);
      const timeChanged = !cancel && (dateChanged || newTime !== oldTime);
      const newDate = repDate(String(opts.newStart || ''));
      const newDay = dateChanged && newDate ? repLabel(newDate) : dayLabel;
      const occ = repDate(ds.occ || '');
      const what = repWhat(ds.repFreq || 'week', String(ds.repDays || '').split(',').map((n) => parseInt(n, 10)).filter((n) => n > 0), occ ? occ.getDate() : 1);
      const total = parseInt(ds.seriesTotal, 10) > 0 ? 'Alla ' + ds.seriesTotal + ' gånger' : 'Alla gånger i serien';
      part('rep-ask-title').textContent = cancel ? 'Avboka återkommande bokning' : 'Ändra återkommande bokning';
      const lead = [ds.customer || 'Bokning', dayLabel + ' ' + oldTime].join(' · ');
      part('rep-ask-sub').textContent = lead + (cancel ? '' : (timeChanged ? ' flyttas till ' + (dateChanged ? newDay + ' ' : '') + newTime : ' ändras')) + '. Bokningen upprepas ' + what + '.';
      let this_; let following; let all;
      if (cancel) {
        this_ = 'Bara ' + dayLabel + ' avbokas.' + (ds.seriesNext ? ' Nästa gång, ' + ds.seriesNext + ', ligger kvar.' : '');
        following = dayLabel + ' och alla senare gånger avbokas. Tidigare gånger finns kvar i kalendern.';
        all = total + ' avbokas, även de som redan varit.';
      } else if (timeChanged) {
        this_ = 'Bara ' + dayLabel + ' flyttas till ' + (dateChanged ? newDay + ' ' : '') + newTime + '. Resten av serien ligger kvar på ' + oldTime + '.';
        following = dayLabel + ' och alla senare gånger flyttas till ' + newTime + '. Tidigare gånger ändras inte.';
        all = total + ', även de som redan varit, flyttas till ' + newTime + '.';
      } else {
        this_ = 'Bara ' + dayLabel + ' ändras. Resten av serien ligger kvar som den är.';
        following = dayLabel + ' och alla senare gånger ändras. Tidigare gånger ändras inte.';
        all = total + ', även de som redan varit, ändras.';
      }
      part('rep-cx-this').textContent = this_;
      part('rep-cx-following').textContent = following;
      part('rep-cx-all').textContent = all;
      const ruleChanged = !!opts.ruleChanged;
      const off = { this: ruleChanged, following: dateChanged, all: dateChanged };
      let note = '';
      if (dateChanged && ruleChanged) {
        note = 'Byt dag och upprepning var för sig.';
      } else if (dateChanged) {
        note = 'Gäller bara tiden på dagen. Ändra upprepningen under «Ändra upprepning» för att byta dag.';
      } else if (ruleChanged) {
        note = 'Ändrad upprepning gäller den här och kommande gånger eller hela serien.';
      }
      const noteEl = part('rep-ask-note');
      noteEl.textContent = note;
      noteEl.hidden = note === '';
      let chosen = '';
      repAsk.querySelectorAll('input[name="rep_ask_scope"]').forEach((radio) => {
        radio.disabled = !!off[radio.value];
        radio.checked = false;
      });
      const preferred = ['this', 'following', 'all'].find((v) => !off[v]) || '';
      const pick = repAsk.querySelector('input[name="rep_ask_scope"][value="' + preferred + '"]');
      if (pick) {
        pick.checked = true;
        chosen = preferred;
      }
      const ok = part('rep-ask-ok');
      ok.textContent = cancel ? 'Avboka' : 'Spara';
      ok.classList.toggle('btn-danger', cancel);
      ok.classList.toggle('btn-save', !cancel);
      ok.disabled = chosen === '';
      repAsk.querySelectorAll('input[name="rep_ask_scope"]').forEach((radio) => {
        radio.onchange = () => {
          ok.disabled = !radio.checked;
        };
      });
      let done = false;
      const finish = (value) => {
        if (done) { return; }
        done = true;
        ok.onclick = null;
        part('rep-ask-cancel').onclick = null;
        repAsk.onkeydown = null;
        repAsk.oncancel = null;
        if (typeof repAsk.close === 'function' && repAsk.open) {
          repAsk.close();
        } else {
          repAsk.removeAttribute('open');
        }
        resolve(value);
      };
      ok.onclick = () => {
        const sel = repAsk.querySelector('input[name="rep_ask_scope"]:checked');
        finish(sel && !sel.disabled ? sel.value : null);
      };
      part('rep-ask-cancel').onclick = () => finish(null);
      repAsk.oncancel = (event) => {
        event.preventDefault();
        finish(null);
      };
      if (typeof repAsk.showModal === 'function') {
        if (!repAsk.open) {
          repAsk.showModal();
        }
      } else {
        repAsk.setAttribute('open', '');
      }
      try {
        (pick || ok).focus({ preventScroll: true });
      } catch {
        // Fokus är en hjälp, inget krav.
      }
    });
  }

  function seriesNeedsScope() {
    return repSeriesMode() && action.value === 'booking.update' && scopeField && scopeField.value === '';
  }

  if (repRow) {
    repRow.querySelectorAll('[data-js="rep-toggle"]').forEach((btn) => {
      btn.addEventListener('click', () => repTogglePanel());
    });
    bookingForm.addEventListener('change', repRefresh);
    bookingForm.addEventListener('input', repRefresh);
  }

  bookingForm.addEventListener('submit', (event) => {
    if (bookingForm.getAttribute('data-busy') === '1') {
      event.preventDefault();
      return;
    }
    syncSheetContacts();
    const allDaySubmit = isAllDay(starts.value, ends.value) || (sheet && sheet.classList.contains('is-allday'));
    if (allDaySubmit) {
      syncWhenFromDays();
    } else {
      syncWhenFromTimes();
    }
    if (paintDurationError()) {
      event.preventDefault();
      hideSheetDiscard();
      releaseBookingSubmit();
      return;
    }
    if (seriesNeedsScope()) {
      // Återkommande bokning: fråga vilka gånger ändringen gäller, skicka sedan om formuläret med scope.
      event.preventDefault();
      hideSheetDiscard();
      releaseBookingSubmit();
      const ds = sheetEditEl && sheetEditEl.dataset ? sheetEditEl.dataset : {};
      askSeriesScope({
        kind: 'update', ds, oldStart: ds.starts, oldEnd: ds.ends, newStart: starts.value, newEnd: ends.value, ruleChanged: repRuleChanged(ds),
      }).then((scope) => {
        if (!scope) {
          return;
        }
        scopeField.value = scope;
        if (typeof bookingForm.requestSubmit === 'function') {
          bookingForm.requestSubmit();
        } else {
          lockBookingSubmit();
          bookingForm.submit();
        }
      });
      return;
    }
    if (bookingForm.dataset.overlapOk === '1') {
      delete bookingForm.dataset.overlapOk;
      lockBookingSubmit();
      return;
    }
    const names = bookingOverlapNames(starts.value, ends.value, idField ? idField.value : '');
    if (!names) {
      lockBookingSubmit();
      return;
    }
    event.preventDefault();
    hideSheetDiscard();
    if (window.confirm(names + ' är redan bokad då. Spara ändå?')) {
      bookingForm.dataset.overlapOk = '1';
      // requestSubmit inne i submit-eventet ignoreras av webbläsaren, så skicka när eventet är klart.
      window.setTimeout(() => {
        if (typeof bookingForm.requestSubmit === 'function') {
          bookingForm.requestSubmit();
        } else {
          delete bookingForm.dataset.overlapOk; // submit() ger inget submit-event som förbrukar flaggan
          lockBookingSubmit();
          bookingForm.submit();
        }
      }, 0);
    } else {
      if (scopeField) { scopeField.value = ''; } // avbruten krockvarning: nästa Spara frågar om vilka gånger igen
      releaseBookingSubmit();
    }
  });
  window.addEventListener('pageshow', () => {
    releaseBookingSubmit();
  });

  function viewBox() {
    const vv = window.visualViewport;
    if (vv) {
      return { width: vv.width, height: vv.height, top: vv.offsetTop, left: vv.offsetLeft };
    }
    return { width: window.innerWidth, height: window.innerHeight, top: 0, left: 0 };
  }

  let cardAnchor = null;

  function placeCard(anchor) {
    if (anchor) {
      cardAnchor = anchor;
    }
    const box = viewBox();
    const vw = box.width;
    const vh = box.height;
    const pad = 8;
    const floor = box.top + pad;
    const ceiling = box.top + vh - pad;
    const maxH = Math.max(120, vh - pad * 2);
    sheet.style.maxHeight = `${maxH}px`;
    const phone = window.innerWidth < 720;
    const card = sheet.getBoundingClientRect();
    const ch = Math.min(card.height || maxH, maxH);

    if (phone) {
      sheet.classList.add('is-sheet');
      sheet.style.left = '0px';
      sheet.style.right = '0px';
      sheet.style.top = 'auto';
      sheet.style.bottom = '0px';
      sheet.style.width = '100%';
      sheet.style.maxWidth = '100%';
      sheet.style.margin = '0';
      sheet.style.maxHeight = `${Math.max(120, Math.round(vh))}px`;
      if (pointer) {
        pointer.dataset.side = 'down';
      }
      return;
    }
    sheet.classList.remove('is-sheet');
    sheet.style.bottom = '';
    sheet.style.margin = '';

    const slot = (anchor || cardAnchor)
      ? (anchor || cardAnchor).getBoundingClientRect()
      : { left: vw / 2, right: vw / 2, top: vh / 2, bottom: vh / 2, height: 0 };
    const cw = Math.min(card.width || 340, vw - pad * 2);
    const gap = 14;
    let left = slot.right + gap;
    let top = slot.top;
    let side = 'left';
    if (left + cw > box.left + vw - pad) {
      left = slot.left - cw - gap;
      side = 'right';
    }
    if (left < box.left + pad) {
      left = Math.max(box.left + pad, Math.min(box.left + vw - cw - pad, slot.left));
      top = slot.bottom + gap;
      side = 'up';
      if (top + ch > ceiling) {
        top = Math.max(floor, slot.top - ch - gap);
        side = 'down';
      }
    }
    if (top + ch > ceiling) {
      top = Math.max(floor, ceiling - ch);
    }
    if (top < floor) {
      top = floor;
    }
    const room = Math.max(120, ceiling - top);
    sheet.style.maxHeight = `${Math.min(maxH, room)}px`;
    sheet.style.left = `${Math.round(left)}px`;
    sheet.style.right = 'auto';
    sheet.style.width = '';
    sheet.style.maxWidth = '';
    sheet.style.top = `${Math.round(top)}px`;
    if (pointer) {
      pointer.dataset.side = side;
    }
    try {
      sheet.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    } catch {
      // Older WebKit without scrollIntoView options.
    }
  }

  let ignoreCloseUntil = 0;
  let skipSlotClick = false;
  let ignoreTimeAutofocusUntil = 0;
  let blockPickersTimer = 0;

  function isNativePickerField(el) {
    return !!(el && (el.type === 'time' || el.type === 'date'));
  }

  function blurNativePickers() {
    const ae = document.activeElement;
    if (isNativePickerField(ae) && sheet.contains(ae)) {
      ae.blur();
      focusSheetChrome();
    }
  }

  function focusSheetChrome() {
    try {
      sheet.focus({ preventScroll: true });
    } catch {
      sheet.focus();
    }
  }

  const discardBox = sheet.querySelector('[data-js="sheet-discard"]');
  const discardKeep = sheet.querySelector('[data-js="sheet-discard-keep"]');
  const discardDrop = sheet.querySelector('[data-js="sheet-discard-drop"]');
  let sheetOpenedSnapshot = '';
  let sheetUserEdited = false;
  let sheetBaselineTimer = 0;

  function bookingSheetSnapshot() {
    syncSheetContacts();
    const assignees = [...bookingForm.querySelectorAll('input[name="assignees[]"]:checked')].map((el) => el.value).sort().join(',');
    const jobs = [...bookingForm.querySelectorAll('input[name="job_types[]"]:checked')].map((el) => el.value).sort().join(',');
    return [
      action ? action.value : '',
      idField ? idField.value : '',
      starts ? starts.value : '',
      ends ? ends.value : '',
      customer ? String(customer.value || '').trim() : '',
      email ? String(email.value || '').trim() : '',
      phone ? String(phone.value || '').trim() : '',
      address ? String(address.value || '').trim() : '',
      postalInput ? postalInput.value.trim() : '',
      cityInput ? cityInput.value.trim() : '',
      notes ? String(notes.value || '').trim() : '',
      assignees,
      jobs,
    ].join('\n');
  }

  function isBookingSheetDirty() {
    return bookingSheetSnapshot() !== sheetOpenedSnapshot;
  }

  function absorbSheetAutofill() {
    if (sheetUserEdited || !sheet.open) {
      return;
    }
    captureSheetSnapshot();
  }

  function hideSheetDiscard() {
    if (discardBox) {
      discardBox.hidden = true;
    }
    sheet.classList.remove('is-discarding');
  }

  function closeBookingSheet() {
    hideSheetDiscard();
    sheet.close();
  }

  function showSheetDiscard() {
    if (!discardBox) {
      return;
    }
    discardBox.hidden = false;
    sheet.classList.add('is-discarding');
    if (discardKeep) {
      try {
        discardKeep.focus({ preventScroll: true });
      } catch {
        discardKeep.focus();
      }
    }
  }

  function requestCloseBookingSheet() {
    if (discardBox && !discardBox.hidden) {
      return;
    }
    if (!isBookingSheetDirty()) {
      closeBookingSheet();
      return;
    }
    showSheetDiscard();
  }

  function captureSheetSnapshot() {
    sheetOpenedSnapshot = bookingSheetSnapshot();
    hideSheetDiscard();
  }

  if (discardKeep) {
    discardKeep.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      hideSheetDiscard();
      ignoreCloseUntil = performance.now() + 400;
    });
  }
  if (discardDrop) {
    discardDrop.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      closeBookingSheet();
    });
  }
  bookingForm.addEventListener('beforeinput', () => {
    sheetUserEdited = true;
  });
  bookingForm.addEventListener('input', (event) => {
    const target = event.target;
    if (event.inputType) {
      sheetUserEdited = true;
      return;
    }
    if (target && target.matches && target.matches('input[type="time"], input[type="date"], input[type="checkbox"], select')) {
      sheetUserEdited = true;
    }
  });
  bookingForm.addEventListener('change', (event) => {
    const target = event.target;
    if (target && target.matches && target.matches('input[type="time"], input[type="date"], input[type="checkbox"], select')) {
      sheetUserEdited = true;
    }
  });
  bookingForm.addEventListener('animationstart', (event) => {
    if (event.animationName === 'flowAutofillStart') {
      absorbSheetAutofill();
    }
  });

  function showSheet(anchor, focusMode) {
    if (anchor && anchor.flowAnchor && anchor.flowAnchor.isConnected) {
      anchor = anchor.flowAnchor; // «Per person»: originalkortet är dolt, placera arket vid det synliga kortet
    }
    ignoreCloseUntil = performance.now() + 400;
    if (!sheet.isConnected) {
      return;
    }
    if (!sheet.open) {
      sheet.showModal();
    }
    sheetUserEdited = false;
    captureSheetSnapshot();
    window.clearTimeout(sheetBaselineTimer);
    sheetBaselineTimer = window.setTimeout(absorbSheetAutofill, 700);
    document.body.classList.add('sheet-open');
    document.body.classList.add('sheet-open');
    if (whoJob) {
      whoJob.open = true;
    }
    paintWhoJob();
    growNote(notes);
    if (focusMode !== 'time') {
      ignoreTimeAutofocusUntil = performance.now() + 500;
      sheet.classList.add('is-blocking-pickers');
      window.clearTimeout(blockPickersTimer);
      blockPickersTimer = window.setTimeout(() => {
        sheet.classList.remove('is-blocking-pickers');
      }, 500);
      focusSheetChrome();
      blurNativePickers();
    } else {
      ignoreTimeAutofocusUntil = 0;
      sheet.classList.remove('is-blocking-pickers');
      window.clearTimeout(blockPickersTimer);
    }
    requestAnimationFrame(() => {
      growNote(notes);
      placeCard(anchor);
      requestAnimationFrame(() => {
        placeCard(anchor);
        if (focusMode === 'time' && startTime && whenTimes && !whenTimes.hidden) {
          try {
            startTime.focus({ preventScroll: true });
          } catch {
            startTime.focus();
          }
          if (typeof startTime.showPicker === 'function') {
            try {
              startTime.showPicker();
            } catch {
              // Focus is enough when the native picker is already open.
            }
          }
        } else {
          focusSheetChrome();
          blurNativePickers();
        }
        if (!sheetUserEdited) {
          captureSheetSnapshot();
        }
      });
    });
  }

  sheet.addEventListener('focusin', (event) => {
    if (performance.now() >= ignoreTimeAutofocusUntil) {
      return;
    }
    if (!isNativePickerField(event.target)) {
      return;
    }
    event.target.blur();
    focusSheetChrome();
  });

  sheet.addEventListener('close', () => {
    document.body.classList.remove('sheet-open');
    ignoreTimeAutofocusUntil = 0;
    sheet.classList.remove('is-blocking-pickers');
    window.clearTimeout(blockPickersTimer);
    hideNameSuggest();
    hideSheetDiscard();
  });

  sheet.addEventListener('cancel', (event) => {
    event.preventDefault();
    if (performance.now() < ignoreCloseUntil) {
      return;
    }
    requestCloseBookingSheet();
  });

  notes.addEventListener('input', () => {
    growNote(notes);
    if (sheet.open) {
      placeCard(null);
    }
  });
  bookingForm.addEventListener('change', (event) => {
    const target = event.target;
    if (!(target instanceof HTMLInputElement)) {
      return;
    }
    if (target.matches('input[name="assignees[]"]') && target.checked && target.dataset.job) {
      const jobOn = bookingForm.querySelector('input[name="job_types[]"]:checked');
      if (!jobOn) {
        resetJob(target.dataset.job);
      }
    }
    if (target.matches('input[name="job_types[]"]') && target.checked) {
      applySelectedJobRange(target.value);
      const solWho = solDefaultAssignee();
      if (target.value === 'sol' && solWho) {
        const checked = [...bookingForm.querySelectorAll('input[name="assignees[]"]:checked')].map((box) => box.value);
        const filterWho = String(calBoot().who || '').trim();
        const baseline = filterWho ? [filterWho] : defaultAssignees();
        const same = checked.length === baseline.length && checked.every((name, index) => name === baseline[index]);
        if (checked.length === 0 || same) {
          setAssignees([solWho]);
        }
      } else if (target.dataset.who) {
        const whoOn = bookingForm.querySelector('input[name="assignees[]"]:checked');
        if (!whoOn) {
          setAssignees([target.dataset.who]);
        }
      }
    }
    if (target.matches('input[name="assignees[]"], input[name="job_types[]"]')) {
      paintWhoJob();
    }
  });
  if (whoJob) {
    whoJob.addEventListener('toggle', () => {
      if (!sheet.open) {
        return;
      }
      requestAnimationFrame(() => {
        placeCard(cardAnchor);
        requestAnimationFrame(() => placeCard(cardAnchor));
      });
    });
  }
  if (window.visualViewport) {
    const relayout = () => {
      if (sheet.open) {
        placeCard(null);
      }
    };
    window.visualViewport.addEventListener('resize', relayout);
    window.visualViewport.addEventListener('scroll', relayout);
  }

  function selectedJobKey() {
    const chip = document.querySelector('.cal-filter .chip-job.is-on');
    return chip && chip.dataset.job ? chip.dataset.job : '';
  }

  function productClickRange(startIso, endIso, dragged, jobKey) {
    const job = jobKey !== undefined ? String(jobKey || '') : selectedJobKey();
    const day = String(startIso || '').slice(0, 10);
    if (!job || !day) {
      return { start: startIso, end: endIso, job: '', skipFiveDay: false };
    }
    if (job === 'sol') {
      const week = solWeekRange(day);
      if (week) {
        return { start: week.start, end: week.end, job, skipFiveDay: true };
      }
    }
    if (dragged) {
      return { start: startIso, end: endIso, job, skipFiveDay: false };
    }
    if (job === 'laddbox') {
      const hour = parseInt(String(startIso || '').slice(11, 13), 10);
      if (Number.isNaN(hour) || hour < 12) {
        return { start: `${day}T07:00`, end: `${day}T12:00`, job, skipFiveDay: true };
      }
      return { start: `${day}T12:00`, end: `${day}T16:00`, job, skipFiveDay: true };
    }
    if (job === 'batteri') {
      // Heldag 07–16 (9 h). En dragning behåller det markerade intervallet.
      return { start: `${day}T07:00`, end: `${day}T16:00`, job, skipFiveDay: true };
    }
    return { start: startIso, end: endIso, job, skipFiveDay: false };
  }

  function applySelectedJobRange(job) {
    if (!action || action.value !== 'booking.create' || !job) {
      return;
    }
    const day = String((starts && starts.value) || '').slice(0, 10);
    if (!day) {
      return;
    }
    const baseStart = !isAllDay(starts.value, ends.value) && String(starts.value || '').slice(11, 16)
      ? starts.value
      : `${day}T09:00`;
    const baseEnd = !isAllDay(starts.value, ends.value) && String(ends.value || '').slice(11, 16)
      ? ends.value
      : `${day}T10:00`;
    const preset = productClickRange(baseStart, baseEnd, false, job);
    setWhen(preset.start, preset.end);
  }

  function openCreate(startIso, endIso, anchor, dragged) {
    action.value = 'booking.create';
    idField.value = '';
    repOpen(null);
    const preset = productClickRange(startIso, endIso, !!dragged);
    let start = preset.start;
    let end = preset.end || addMinutes(startIso, 60);
    if (!isAllDay(start, end)) {
      const span = durationMinutes(start, end);
      if (span !== null && span < 60) {
        end = addMinutes(start, 60);
      }
    }
    if (isAllDay(start, end)) {
      // Heldag på lör/sön: dagräknaren och startdagen visar nästa vardag, så dolda starts/ends ska göra det också.
      const sd = parseStamp(String(start).slice(0, 10) + 'T00:00');
      if (sd && !isWeekday(sd)) {
        const n = weekdayCount(start, end);
        start = stampOf(nextWeekday(sd));
        end = addWeekdays(start, n);
      }
    }
    setWhen(start, end);
    customer.value = '';
    setSheetEmail('');
    setSheetPhone('');
    address.value = '';
    if (postalInput) {
      postalInput.value = '';
    }
    if (cityInput) {
      cityInput.value = '';
    }
    if (contactInput) {
      contactInput.value = '';
    }
    notes.value = '';
    hideNameSuggest();
    resetJob(preset.job);
    const solWho = preset.job === 'sol' ? solDefaultAssignee() : '';
    const filterWho = String(calBoot().who || '').trim();
    setAssignees(solWho ? [solWho] : (filterWho ? [filterWho] : defaultAssignees()));
    showMore(false);
    showSheet(anchor, isAllDay(start, end) ? 'none' : 'time');
  }

  let sheetEditEl = null;

  function openEdit(btn) {
    sheetEditEl = btn;
    action.value = 'booking.update';
    idField.value = btn.dataset.id || '';
    repOpen(btn);
    setWhen(btn.dataset.starts || '', btn.dataset.ends || addMinutes(btn.dataset.starts || '', 60));
    customer.value = btn.dataset.customer || '';
    setSheetEmail(btn.dataset.email || '');
    setSheetPhone(btn.dataset.phone || '');
    address.value = btn.dataset.address || '';
    if (postalInput) {
      postalInput.value = '';
    }
    if (cityInput) {
      cityInput.value = '';
    }
    if (contactInput) {
      contactInput.value = btn.dataset.contact || '';
    }
    notes.value = btn.dataset.notes || '';
    hideNameSuggest();
    resetJob(btn.dataset.job || '');
    setAssignees(namesFrom(btn.dataset.assignees || ''));
    showMore(true);
    showSheet(btn, 'none');
  }

  /* Läsvy: klick på en bokning visar tid, adress, telefon, e-post och länk till
     ordern/påminnelsen. «Ändra» sitter i huvudet och öppnar formuläret. Avboka
     ligger i «…». På mobil är det ett bottenark med stora Ring- och Navigera-knappar. */
  const readBox = document.getElementById('booking-read');
  let readEl = null;

  function readPart(name) {
    return readBox ? readBox.querySelector('[data-js="' + name + '"]') : null;
  }

  function setReadLink(name, href, text) {
    const el = readPart(name);
    if (!el) {
      return;
    }
    if (href) {
      el.href = href;
      el.textContent = text;
      el.hidden = false;
    } else {
      el.removeAttribute('href');
      el.textContent = '';
      el.hidden = true;
    }
  }

  function openRead(el) {
    if (!readBox || !readBox.isConnected || typeof readBox.showModal !== 'function') {
      openEdit(el);
      return;
    }
    if (readBox.open && readEl === el) {
      return;
    }
    readEl = el;
    const d = el.dataset;
    const phoneValue = bookingPhoneValue(d.phone || '');
    const emailValue = String(d.email || '').trim();
    const addr = String(d.address || '').trim();
    const jobs = String(d.job || '').split(',').map((j) => peekJobs[j.trim()] || '').filter(Boolean).join(', ');
    readPart('read-when').textContent = d.when || '';
    const readRep = readPart('read-rep');
    if (readRep) {
      readRep.textContent = d.seriesText || '';
      readRep.hidden = !d.seriesText;
    }
    readPart('read-address').textContent = addr || d.customer || 'Bokning';
    readPart('read-customer').textContent = addr ? (d.customer || '') : '';
    readPart('read-customer').hidden = !addr || !d.customer;
    setReadLink('read-phone', phoneValue ? 'tel:' + phoneValue : '', phoneValue);
    readPart('read-phone-row').hidden = !phoneValue;
    setReadLink('read-email', emailValue ? 'mailto:' + emailValue : '', emailValue);
    readPart('read-email-row').hidden = !emailValue;
    const who = [jobs, String(d.assignees || '').split(',').map((n) => n.trim()).filter(Boolean).join(', ')].filter(Boolean).join(' · ');
    readPart('read-who').textContent = who;
    readPart('read-who-row').hidden = !who;
    readPart('read-notes').textContent = d.notes || '';
    readPart('read-notes').hidden = !String(d.notes || '').trim();
    setReadLink('read-call', phoneValue ? 'tel:' + phoneValue : '', 'Ring');
    setReadLink('read-nav', addr ? 'https://www.google.com/maps/dir/?api=1&destination=' + encodeURIComponent(addr) : '', 'Navigera');
    readBox.querySelector('.cal-read-big').hidden = !phoneValue && !addr;
    if (d.order) {
      setReadLink('read-open', d.order, 'Öppna order');
    } else if (d.reminder) {
      setReadLink('read-open', d.reminder, 'Öppna påminnelse');
    } else {
      setReadLink('read-open', '', '');
    }
    const more = readBox.querySelector('.cal-read-more');
    if (more) {
      more.open = false;
    }
    readBox.classList.toggle('is-sheet', calIsPhone());
    if (!readBox.open) {
      readBox.showModal();
    }
    document.dispatchEvent(new CustomEvent('flow:cal-read', { detail: el }));
    const edit = readPart('read-edit');
    if (edit) {
      try {
        edit.focus({ preventScroll: true });
      } catch {
        edit.focus();
      }
    }
  }

  function closeRead() {
    if (readBox && readBox.open) {
      readBox.close();
    }
  }

  function elementUnderDialog(dialog, x, y) {
    if (!dialog) {
      return null;
    }
    const prev = dialog.style.pointerEvents;
    dialog.style.pointerEvents = 'none';
    const under = document.elementFromPoint(x, y);
    dialog.style.pointerEvents = prev;
    return under;
  }

  if (readBox) {
    function releaseReadToday() {
      const el = readEl;
      if (!el) {
        closeRead();
        return;
      }
      const raw = String(el.dataset.starts || '');
      const match = raw.match(/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/);
      const day = match ? match[1] : '';
      const time = match ? match[2] : '';
      const boot = calBootData();
      const target = String(boot.today || '');
      const plan = (typeof flowCalPopupToday === 'function')
        ? flowCalPopupToday(day, time, target)
        : { action: day && target && day === target ? 'feedback' : 'close', day: target || day, time };
      if (plan.action === 'feedback') {
        closeRead();
        requestAnimationFrame(() => flashCalToday(plan.day || day, el));
        return;
      }
      if (plan.action === 'set-today' && plan.day && plan.time) {
        const prevStart = String(el.dataset.starts || '');
        const prevEnd = String(el.dataset.ends || '');
        const nextStart = plan.day + prevStart.slice(10);
        const nextEnd = (prevEnd.slice(0, 10) === prevStart.slice(0, 10) ? plan.day : prevEnd.slice(0, 10)) + prevEnd.slice(10);
        el.dataset.starts = nextStart;
        el.dataset.ends = nextEnd;
        if (el.classList.contains('wg-allday-item') || el.dataset.allday === '1') {
          applyAlldayVisual(el, nextStart, nextEnd);
        } else if (el.closest('.week-grid')) {
          applyTimedVisual(el, nextStart, nextEnd);
        }
        closeRead();
        saveMoved(el, nextStart, nextEnd);
        requestAnimationFrame(() => flashCalToday(plan.day, el));
        return;
      }
      closeRead();
    }
    // «…»-menyn är position:fixed (kortet klipper annars); placeras under knappen när den öppnas.
    const readMore = readBox.querySelector('.cal-read-more');
    function placeReadMore() {
      if (!readMore || !readMore.open) {
        return;
      }
      const r = readMore.querySelector('.sheet-more-btn').getBoundingClientRect();
      const menu = readMore.querySelector('.sheet-more-menu');
      menu.style.top = r.bottom + 4 + 'px';
      menu.style.right = window.innerWidth - r.right + 'px';
    }
    if (readMore) {
      readMore.addEventListener('toggle', placeReadMore);
      readBox.querySelector('.cal-read-card').addEventListener('scroll', () => {
        readMore.open = false;
      });
      document.addEventListener('pointerdown', (event) => {
        if (readMore.open && !readMore.contains(event.target)) {
          readMore.open = false;
        }
      });
    }
    readBox.addEventListener('click', (event) => {
      if (event.target !== readBox) {
        return;
      }
      const under = elementUnderDialog(readBox, event.clientX, event.clientY);
      const todayLink = under && under.closest ? under.closest('a.week-today') : null;
      if (todayLink) {
        event.preventDefault();
        releaseReadToday();
        return;
      }
      closeRead();
    });
    const closeBtn = readPart('read-close');
    if (closeBtn) {
      closeBtn.addEventListener('click', closeRead);
    }
    const editBtn = readPart('read-edit');
    if (editBtn) {
      editBtn.addEventListener('click', () => {
        const el = readEl;
        closeRead();
        if (el) {
          openEdit(el);
          if (calIsPhone() && startTime && whenTimes && !whenTimes.hidden) {
            try {
              startTime.focus({ preventScroll: true });
            } catch {
              startTime.focus();
            }
          }
        }
      });
    }
    const cancelBtn = readPart('read-cancel');
    if (cancelBtn) {
      cancelBtn.addEventListener('click', () => {
        const el = readEl;
        if (!el || !el.dataset.id || cancelBtn.disabled || cancelBtn.getAttribute('data-busy') === '1') {
          return;
        }
        if (el.dataset.series) {
          askSeriesScope({ kind: 'cancel', ds: el.dataset, oldStart: el.dataset.starts, oldEnd: el.dataset.ends }).then((scope) => {
            if (scope) {
              armAvboka(cancelBtn, el.dataset.id, { id: el.dataset.series, occ: el.dataset.occ || '', scope });
            }
          });
          return;
        }
        if (!window.confirm('Avboka den här bokningen?')) {
          return;
        }
        armAvboka(cancelBtn, el.dataset.id);
      });
    }
  }

  if (delBtn) {
    delBtn.addEventListener('click', () => {
      if (!idField.value || action.value === 'booking.create' || delBtn.getAttribute('data-busy') === '1') {
        return;
      }
      if (repSeriesMode()) {
        // Återkommande bokning: frågan ersätter bekräftelsen.
        const ds = sheetEditEl && sheetEditEl.dataset ? sheetEditEl.dataset : {};
        askSeriesScope({ kind: 'cancel', ds, oldStart: ds.starts, oldEnd: ds.ends }).then((scope) => {
          if (scope) {
            armAvboka(delBtn, idField.value, { id: seriesIdField.value, occ: occDateField.value, scope });
          }
        });
        return;
      }
      if (!window.confirm('Avboka den här bokningen?')) {
        return;
      }
      armAvboka(delBtn, idField.value);
    });
  }

  let pendingCancel = null;

  function setAvbokaBusy(btn, on) {
    if (!btn) {
      return;
    }
    btn.disabled = !!on;
    if (on) {
      btn.setAttribute('data-busy', '1');
      btn.setAttribute('aria-busy', 'true');
    } else {
      btn.removeAttribute('data-busy');
      btn.removeAttribute('aria-busy');
    }
  }

  function hideCalToast() {
    const toast = document.querySelector('[data-js="cal-toast"]');
    if (!toast) {
      return;
    }
    toast.hidden = true;
  }

  function showCalToast(text) {
    const toast = document.querySelector('[data-js="cal-toast"]');
    if (!toast) {
      return;
    }
    const span = toast.querySelector('[data-js="cal-toast-text"]');
    if (span) {
      span.textContent = text;
    }
    toast.hidden = false;
  }

  function commitAvboka(state, keepalive) {
    if (!state || state.sent || state.undone || !bookingForm) {
      return;
    }
    state.sent = true;
    clearTimeout(state.timer);
    action.value = 'booking.cancel';
    idField.value = state.id;
    // Alltid satta: kvarglömda serie-fält från ett avbrutet ark får aldrig följa med en vanlig avbokning.
    if (seriesIdField) { seriesIdField.value = state.series ? state.series.id : ''; }
    if (occDateField) { occDateField.value = state.series ? state.series.occ : ''; }
    if (scopeField) { scopeField.value = state.series ? state.series.scope : ''; }
    if (keepalive && typeof fetch === 'function') {
      const csrf = bookingForm.querySelector('input[name="_csrf"]');
      const body = new URLSearchParams();
      body.set('_csrf', csrf ? String(csrf.value || '') : '');
      body.set('action', 'booking.cancel');
      body.set('id', state.id);
      if (state.series) {
        body.set('series_id', state.series.id);
        body.set('occ_date', state.series.occ);
        body.set('scope', state.series.scope);
      }
      fetch(bookingForm.action || window.location.href, {
        method: 'POST',
        body,
        credentials: 'same-origin',
        keepalive: true,
      }).catch(() => {});
      return;
    }
    bookingForm.submit();
  }

  function armAvboka(btn, id, series) {
    const bookingId = String(id || '').trim();
    if (bookingId === '' || (pendingCancel && !pendingCancel.sent && !pendingCancel.undone)) {
      return;
    }
    const state = { id: bookingId, sent: false, undone: false, timer: 0, series: series || null };
    pendingCancel = state;
    closeRead();
    if (sheet && sheet.open) {
      sheet.close();
    }
    setAvbokaBusy(btn, true);
    // Avbokas direkt efter bekräftelsen. Ingen sexsekundersväntan.
    showCalToast('Avbokar…');
    commitAvboka(state, false);
  }


  function bindNewBookingButtons() {
    document.querySelectorAll('[data-js="new-booking"]').forEach((btn) => {
      if (btn._flowNewBound) {
        return;
      }
      btn._flowNewBound = true;
      btn.addEventListener('click', (event) => {
        event.preventDefault();
        const dayNode = document.querySelector('.wg-day-col.is-today')
          || document.querySelector('[data-js="month-day"].is-today')
          || document.querySelector('.wg-day-col')
          || document.querySelector('[data-js="month-day"]');
        const now = new Date();
        const y = now.getFullYear();
        const m = String(now.getMonth() + 1).padStart(2, '0');
        const d = String(now.getDate()).padStart(2, '0');
        const day = (dayNode && dayNode.dataset.day) || `${y}-${m}-${d}`;
        openCreate(`${day}T09:00`, `${day}T10:00`, btn, false);
      });
    });
  }
  bindNewBookingButtons();

  let slots = Array.from(document.querySelectorAll('[data-js="slot"]'));
  let dayCells = Array.from(document.querySelectorAll('[data-js="allday"]'));
  let drag = null;

  function nearestByX(nodes, x) {
    let best = null;
    let bestDist = Infinity;
    nodes.forEach((node) => {
      const box = node.getBoundingClientRect();
      if (x >= box.left && x < box.right) {
        best = node;
        bestDist = 0;
        return;
      }
      const dist = x < box.left ? box.left - x : x - box.right;
      if (dist < bestDist) {
        bestDist = dist;
        best = node;
      }
    });
    return best;
  }

  function dayAt(x, y) {
    if (dayCells.length) {
      const hit = nearestByX(dayCells, x);
      if (hit) {
        return hit;
      }
    }
    const el = document.elementFromPoint(x, y);
    return el ? el.closest('[data-js="allday"]') : null;
  }

  function sameDay(a, b) {
    return String(a.dataset.starts || '').slice(0, 10) === String(b.dataset.starts || '').slice(0, 10);
  }

  let timedGhost = null;
  let dayGhost = null;

  function ensureGhost(allDay) {
    if (allDay) {
      if (!dayGhost) {
        dayGhost = document.createElement('div');
        dayGhost.className = 'wg-item wg-allday-item wg-ghost is-laddbox';
        dayGhost.setAttribute('aria-hidden', 'true');
      }
      return dayGhost;
    }
    if (!timedGhost) {
      timedGhost = document.createElement('div');
      timedGhost.className = 'wg-item wg-ghost is-laddbox';
      timedGhost.setAttribute('aria-hidden', 'true');
    }
    return timedGhost;
  }

  function hideGhosts() {
    if (timedGhost) {
      timedGhost.remove();
    }
    if (dayGhost) {
      dayGhost.remove();
    }
  }

  function paintSolWeekGhost(startIso) {
    const week = solWeekRange(String(startIso || '').slice(0, 10));
    if (!week) {
      return false;
    }
    if (timedGhost) {
      timedGhost.remove();
    }
    const ghost = ensureGhost(true);
    ghost.className = 'wg-item wg-allday-item wg-ghost is-sol';
    const row = document.querySelector('.wg-allday');
    if (row && ghost.parentElement !== row) {
      row.appendChild(ghost);
    }
    applyAlldayVisual(ghost, week.start, week.end);
    return true;
  }

  function ghostTone(job) {
    if (job === 'batteri' || job === 'sol' || job === 'laddbox' || job === 'service') {
      return 'is-' + job;
    }
    return 'is-laddbox';
  }

  function paintProductGhost(startIso, endIso, dragged) {
    const preset = productClickRange(startIso, endIso, dragged);
    if (preset.job === 'sol' && paintSolWeekGhost(preset.start)) {
      return;
    }
    const timedProduct = !dragged && (preset.job === 'batteri' || preset.job === 'laddbox') && !isAllDay(preset.start, preset.end);
    if (timedProduct || !isAllDay(preset.start, preset.end)) {
      if (dayGhost) {
        dayGhost.remove();
      }
      const ghost = ensureGhost(false);
      ghost.className = 'wg-item wg-ghost ' + ghostTone(preset.job);
      applyTimedVisual(ghost, preset.start, preset.end);
      return;
    }
    if (timedGhost) {
      timedGhost.remove();
    }
    const ghost = ensureGhost(true);
    ghost.className = 'wg-item wg-allday-item wg-ghost ' + ghostTone(preset.job);
    const row = document.querySelector('.wg-allday');
    if (row && ghost.parentElement !== row) {
      row.appendChild(ghost);
    }
    applyAlldayVisual(ghost, preset.start, preset.end);
  }

  function paintTimedGhost(from, to) {
    if (!from || !to) {
      if (timedGhost) {
        timedGhost.remove();
      }
      return;
    }
    const range = rangeOf(from, to);
    paintProductGhost(range.start, range.end, from !== to);
  }

  function paintAlldayGhost(from, to) {
    if (!from || !to) {
      if (dayGhost) {
        dayGhost.remove();
      }
      return;
    }
    const range = dayRangeOf(from, to);
    paintProductGhost(range.start, range.end, from !== to);
  }

  function colAt(x) {
    return nearestByX(Array.from(document.querySelectorAll('.wg-day-col')), x);
  }

  function slotAt(x, y) {
    const col = colAt(x);
    if (!col) {
      const el = document.elementFromPoint(x, y);
      return el ? el.closest('[data-js="slot"]') : null;
    }
    const cells = Array.from(col.querySelectorAll('[data-js="slot"]'));
    if (!cells.length) {
      return null;
    }
    const hit = cells.find((cell) => {
      const box = cell.getBoundingClientRect();
      return y >= box.top && y < box.bottom;
    });
    if (hit) {
      return hit;
    }
    const first = cells[0].getBoundingClientRect();
    const last = cells[cells.length - 1].getBoundingClientRect();
    if (y < first.top) {
      return cells[0];
    }
    if (y >= last.bottom) {
      return cells[cells.length - 1];
    }
    return cells[0];
  }

  function rangeOf(a, b) {
    const startA = a.dataset.starts;
    const startB = b.dataset.starts;
    const first = startA <= startB ? a : b;
    const last = startA <= startB ? b : a;
    return { start: first.dataset.starts, end: last.dataset.ends, anchor: first };
  }

  function slotHeight() {
    const cell = slots[0];
    return cell ? cell.getBoundingClientRect().height : 21;
  }

  function minutesBetween(startIso, endIso) {
    const s = parseStamp(startIso);
    const e = parseStamp(endIso);
    if (!s || !e) {
      return 30;
    }
    return Math.round((e.getTime() - s.getTime()) / 60000);
  }

  function addDaysIso(stamp, days) {
    const raw = String(stamp || '');
    const iso = raw.includes('T') ? raw : `${raw}T00:00`;
    const d = parseStamp(iso);
    if (!d) {
      return raw;
    }
    d.setDate(d.getDate() + days);
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  }

  function weekMondayIso(day) {
    const d = parseStamp(`${String(day || '').slice(0, 10)}T00:00`);
    if (!d) {
      return '';
    }
    const back = d.getDay() === 0 ? 6 : d.getDay() - 1;
    d.setDate(d.getDate() - back);
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  }

  function solWeekRange(day) {
    const monday = weekMondayIso(day);
    if (!monday) {
      return null;
    }
    return { start: `${monday}T00:00`, end: `${addDaysIso(monday, 5)}T00:00` };
  }

  function dayDiff(a, b) {
    return minutesBetween(`${String(a).slice(0, 10)}T00:00`, `${String(b).slice(0, 10)}T00:00`) / 1440;
  }

  function applyTimedVisual(btn, startIso, endIso) {
    calendarRestorePhoneFit(btn);
    const day = String(startIso || '').slice(0, 10);
    const col = slots.map((slot) => slot.closest('.wg-day-col')).find((node) => {
      const first = node && node.querySelector('[data-js="slot"]');
      return first && String(first.dataset.starts || '').slice(0, 10) === day;
    });
    const s = parseStamp(startIso);
    const e = parseStamp(endIso);
    if (!s || !e) {
      return;
    }
    const startMin = (s.getHours() * 60) + s.getMinutes();
    const endMin = (e.getHours() * 60) + e.getMinutes();
    const row = Math.floor((startMin - 420) / 30) + 1;
    const span = Math.max(1, Math.ceil((endMin - startMin) / 30));
    btn.style.gridRow = `${row} / span ${span}`;
    if (col && btn.parentElement !== col) {
      col.appendChild(btn);
    }
  }

  function applyAlldayVisual(btn, startIso, endIso) {
    calendarRestorePhoneFit(btn);
    const startDay = String(startIso || '').slice(0, 10);
    const endDay = String(endIso || '').slice(0, 10);
    const first = dayCells[0] ? dayCells[0].dataset.day : '';
    if (!first) {
      return;
    }
    const col = dayDiff(first, startDay) + 2;
    const span = Math.max(1, dayDiff(startDay, endDay));
    btn.style.gridColumn = `${col} / span ${span}`;
  }

  function fillBookingForm(btn, startIso, endIso) {
    action.value = 'booking.update';
    idField.value = btn.dataset.id || '';
    repOpen(btn);
    customer.value = btn.dataset.customer || '';
    setSheetEmail(btn.dataset.email || '');
    setSheetPhone(btn.dataset.phone || '');
    address.value = btn.dataset.address || '';
    if (postalInput) {
      postalInput.value = '';
    }
    if (cityInput) {
      cityInput.value = '';
    }
    if (contactInput) {
      contactInput.value = btn.dataset.contact || '';
    }
    notes.value = btn.dataset.notes || '';
    resetJob(btn.dataset.job || '');
    setAssignees(namesFrom(btn.dataset.assignees || ''));
    setWhen(startIso, endIso);
  }

  function bookingOverlapNames(startIso, endIso, ignoreId, assigneeCsv) {
    const mine = new Set();
    const source = assigneeCsv !== undefined
      ? String(assigneeCsv || '')
      : [...bookingForm.querySelectorAll('input[name="assignees[]"]:checked')].map((el) => el.value).join(',');
    source.split(',').forEach((name) => {
      const key = name.trim().toLowerCase();
      if (key) {
        mine.add(key);
      }
    });
    if (!mine.size) {
      return '';
    }
    const start = String(startIso || '').replace(' ', 'T');
    const end = String(endIso || '').replace(' ', 'T');
    const hits = new Set();
    document.querySelectorAll('[data-js="edit-booking"][data-starts]').forEach((el) => {
      if (ignoreId && el.dataset.id === String(ignoreId)) {
        return;
      }
      const a = el.dataset.starts || '';
      const b = el.dataset.ends || '';
      if (!(a < end && start < b)) {
        return;
      }
      String(el.dataset.assignees || '').split(',').forEach((name) => {
        const key = name.trim().toLowerCase();
        if (mine.has(key)) {
          hits.add(name.trim());
        }
      });
    });
    return [...hits].join(', ');
  }

  function saveMoved(btn, startIso, endIso, scope) {
    fillBookingForm(btn, startIso, endIso);
    if (scope && scopeField) { scopeField.value = scope; } // fillBookingForm nollställer; återkommande bokning har redan fått sin fråga
    if (startTime) {
      startTime.required = false;
    }
    if (endTime) {
      endTime.required = false;
    }
    if (startDay) {
      startDay.required = false;
    }
    if (dayCount) {
      dayCount.required = false;
    }
    bookingForm.noValidate = true;
    const poster = document.createElement('form');
    poster.method = 'post';
    poster.action = formPostUrl(bookingForm);
    poster.style.display = 'none';
    bookingForm.querySelectorAll('input[name], textarea[name], select[name]').forEach((field) => {
      if (field.disabled) {
        return;
      }
      if ((field.type === 'checkbox' || field.type === 'radio') && !field.checked) {
        return;
      }
      const hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = field.name;
      hidden.value = field.value;
      poster.appendChild(hidden);
    });
    document.body.appendChild(poster);
    poster.submit();
  }

  let itemDrag = null;
  let dragClickBlock = false; // engångsflagg: första klicket efter en flyttdragning öppnar inte bokningen
  let dragTip = null;
  const DRAG_DAYS = ['sön', 'mån', 'tis', 'ons', 'tors', 'fre', 'lör'];
  const DRAG_MONTHS = ['jan', 'feb', 'mars', 'apr', 'maj', 'juni', 'juli', 'aug', 'sep', 'okt', 'nov', 'dec'];

  function dragDayLabel(iso) {
    const p = String(iso).slice(0, 10).split('-').map(Number);
    return DRAG_DAYS[new Date(p[0], p[1] - 1, p[2]).getDay()] + ' ' + p[2] + ' ' + DRAG_MONTHS[p[1] - 1];
  }

  function dragSpan(startIso, endIso) {
    return dragDayLabel(startIso) + ' · ' + String(startIso).slice(11, 16) + '–' + String(endIso).slice(11, 16);
  }

  function dragMovesTimed(state) {
    return !!state && !state.allDay && state.mode === 'move';
  }

  function removeDragTip() {
    if (dragTip) {
      dragTip.remove();
      dragTip = null;
    }
  }

  // Förhandsruta under flyttdragning: mål, krock och ursprung.
  function paintDragTip(state, ghost) {
    if (!dragTip) {
      dragTip = document.createElement('div');
      dragTip.className = 'kal-drag-tip';
      document.body.appendChild(dragTip);
    }
    const names = bookingOverlapNames(state.nextStart, state.nextEnd, state.btn.dataset.id || '', state.btn.dataset.assignees || '');
    dragTip.textContent = '';
    [
      ['b', '', 'Flyttas till ' + dragSpan(state.nextStart, state.nextEnd)],
      ['span', names ? 'kal-drag-warn' : 'kal-drag-ok', names ? 'Krock med ' + names : '✓ Ledig tid, ingen krock'],
      ['span', 'kal-drag-from', 'Från ' + dragSpan(state.origStart, state.origEnd)],
    ].forEach((row) => {
      const line = document.createElement(row[0]);
      line.className = row[1];
      line.textContent = row[2];
      dragTip.appendChild(line);
    });
    const r = ghost.getBoundingClientRect();
    dragTip.style.left = Math.max(8, Math.min(r.left, window.innerWidth - dragTip.offsetWidth - 8)) + 'px';
    let top = r.bottom + 8;
    if (top + dragTip.offsetHeight > window.innerHeight) {
      top = r.top - dragTip.offsetHeight - 8;
    }
    dragTip.style.top = Math.max(8, top) + 'px';
  }

  function showDragMsg(text) {
    const old = document.querySelector('.kal-drag-msg');
    if (old) {
      old.remove();
    }
    const box = document.createElement('div');
    box.className = 'kal-drag-msg';
    box.setAttribute('role', 'alert');
    box.textContent = text;
    document.body.appendChild(box);
    window.setTimeout(() => box.remove(), 6000);
  }

  function restoreDragged(el, state) {
    el.dataset.starts = state.origStart;
    el.dataset.ends = state.origEnd;
    if (state.allDay) {
      applyAlldayVisual(el, state.origStart, state.origEnd);
    } else {
      applyTimedVisual(el, state.origStart, state.origEnd);
    }
  }

  // Flytt av en tidsatt bokning: bara tiden ändras, servern (booking.move) köar inget flyttmejl.
  function saveMovedOnly(el, state, scope) {
    const token = (document.querySelector('meta[name="csrf"]') || {}).content || '';
    const body = new FormData();
    body.set('action', 'booking.move');
    body.set('_csrf', token);
    body.set('id', el.dataset.id || '');
    body.set('starts_at', state.nextStart);
    body.set('ends_at', state.nextEnd);
    if (scope && el.dataset.series) {
      // Återkommande bokning: servern tar serie, gång och val, inte det syntetiska id:t.
      body.set('series_id', el.dataset.series);
      body.set('occ_date', el.dataset.occ || '');
      body.set('scope', scope);
    }
    fetch(window.location.href, {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': token, Accept: 'application/json' },
    }).then((res) => res.json().catch(() => null).then((data) => {
      if (res.status === 419) {
        throw new Error('Sidan behöver laddas om.');
      }
      // Bara uttryckligt ok:true räknas: HTML från inloggningssidan eller en redirect är inget sparat.
      if (!res.ok || !data || data.ok !== true) {
        throw new Error((data && data.error) || 'Bokningen kunde inte flyttas. Ladda om sidan och försök igen.');
      }
      if (data.series) {
        window.location.reload(); // andra gånger i serien kan ha ändrats: rita om vyn
        return;
      }
      const toIso = (v) => String(v || '').replace(' ', 'T').slice(0, 16);
      const sv = toIso(data.starts_at);
      const en = toIso(data.ends_at);
      if (sv && en && (sv !== state.nextStart || en !== state.nextEnd)) {
        el.dataset.starts = sv; // servern sparade en annan tid
        el.dataset.ends = en;
        applyTimedVisual(el, sv, en);
      }
      if (data.flash) {
        showDragMsg(data.flash);
      }
    })).catch((error) => {
      restoreDragged(el, state);
      showDragMsg(error && error.message ? error.message : 'Bokningen kunde inte flyttas.');
    });
  }

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && itemDrag && itemDrag.moved && !itemDrag.cancelled) {
      event.preventDefault();
      event.stopPropagation();
      itemDrag.cancelled = true; // pointerup avslutar utan sparning
      itemDrag.nextStart = itemDrag.origStart;
      itemDrag.nextEnd = itemDrag.origEnd;
      hideGhosts();
      removeDragTip();
      itemDrag.btn.classList.remove('is-dragging', 'is-drag-src');
    }
  }, true);

  function pathHasDataJs(event, name) {
    const path = typeof event.composedPath === 'function' ? event.composedPath() : [];
    for (let i = 0; i < path.length; i++) {
      const node = path[i];
      if (node && node.getAttribute && node.getAttribute('data-js') === name) {
        return true;
      }
    }
    return !!(event.target && event.target.closest && event.target.closest('[data-js="' + name + '"]'));
  }

  function pathHasEditBooking(event) {
    return pathHasDataJs(event, 'edit-booking');
  }

  function ignoreOccupiedSlot(event) {
    return pathHasEditBooking(event) || pathHasDataJs(event, 'outlook-busy') || !!itemDrag;
  }

  function hitMode(btn, event, allDay) {
    const box = btn.getBoundingClientRect();
    if (allDay) {
      if (event.clientX - box.left <= 8) {
        return 'start';
      }
      if (box.right - event.clientX <= 8) {
        return 'end';
      }
      return 'move';
    }
    if (event.clientY - box.top <= 7) {
      return 'start';
    }
    if (box.bottom - event.clientY <= 7) {
      return 'end';
    }
    return 'move';
  }

  function nodeOpensBooking(node) {
    if (!node || !node.getAttribute) {
      return false;
    }
    if (node.getAttribute('data-js') === 'edit-booking') {
      return true;
    }
    return String(node.getAttribute('data-id') || '') !== '' && node.getAttribute('data-editable') === '1';
  }

  function bindOutlookBusy(el) {
    if (!el || el._flowOutlookBound) {
      return;
    }
    el._flowOutlookBound = true;
    el.addEventListener('pointerdown', (event) => {
      event.stopPropagation();
      skipSlotClick = true;
    });
    el.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      skipSlotClick = true;
      if (!nodeOpensBooking(el)) {
        return;
      }
      if (calIsPhone()) {
        openRead(el);
      } else {
        openEdit(el);
      }
    });
  }

  function bindEditBooking(el) {
    if (!el || el._flowEditBound) {
      return;
    }
    el._flowEditBound = true;
    el.addEventListener('pointerdown', (event) => {
      event.stopPropagation();
      skipSlotClick = true;
      if (el.closest('.month-cal, .cal-list, .cal-search-hits')) {
        return;
      }
      if (event.pointerType && event.pointerType !== 'mouse') {
        return;
      }
      if (event.button !== 0) {
        return;
      }
      const allDay = el.classList.contains('wg-allday-item') || el.dataset.allday === '1';
      const box = el.getBoundingClientRect();
      const spanDays = Math.max(1, dayDiff(el.dataset.starts || '', el.dataset.ends || ''));
      hidePeek();
      dragClickBlock = false; // kvarglömd flagga (släpp utanför kortet) ska inte svälja ett riktigt klick
      itemDrag = {
        btn: el,
        allDay,
        mode: hitMode(el, event, allDay),
        startX: event.clientX,
        startY: event.clientY,
        origStart: el.dataset.starts || '',
        origEnd: el.dataset.ends || '',
        nextStart: el.dataset.starts || '',
        nextEnd: el.dataset.ends || '',
        moved: false,
        grabSlots: allDay ? 0 : Math.floor(Math.max(0, event.clientY - box.top) / slotHeight()),
        grabDays: allDay ? Math.floor(Math.max(0, event.clientX - box.left) / Math.max(8, box.width / spanDays)) : 0,
      };
      document.body.classList.add('is-cal-dragging');
      try {
        el.setPointerCapture(event.pointerId);
      } catch {
        // optional
      }
    });
    el.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      skipSlotClick = true;
      if (itemDrag || dragClickBlock) {
        dragClickBlock = false;
        return;
      }
      if (calIsPhone()) {
        openRead(el);
      } else {
        openEdit(el);
      }
    });
  }

  function bindPaintedCalendarItems(root) {
    const scope = root || document;
    scope.querySelectorAll('[data-js="edit-booking"]').forEach(bindEditBooking);
    scope.querySelectorAll('[data-js="outlook-busy"]').forEach((el) => {
      if (nodeOpensBooking(el)) {
        bindEditBooking(el);
        return;
      }
      bindOutlookBusy(el);
    });
  }

  let weekGrid = document.querySelector('.week-grid');
  let peek = document.querySelector('.wg-peek');
  const peekJobs = { batteri: 'Batteri', sol: 'Sol', laddbox: 'Elbilsladdare', service: 'Service' };

  function fineHover() {
    return window.matchMedia('(hover: hover) and (pointer: fine)').matches;
  }

  function peekEscape(text) {
    return String(text || '').replace(/[&<>"']/g, (ch) => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;',
    }[ch]));
  }

  function hidePeek() {
    if (!peek) {
      return;
    }
    peek.classList.remove('is-on');
    peek.hidden = true;
    peek.innerHTML = '';
  }

  function placePeek(anchor) {
    if (!peek || !anchor) {
      return;
    }
    const box = anchor.getBoundingClientRect();
    const pad = 16;
    peek.hidden = false;
    peek.classList.add('is-on');
    const w = peek.offsetWidth;
    const h = peek.offsetHeight;
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    let left = box.left;
    let top = box.bottom + 4;
    left = Math.min(Math.max(pad, left), Math.max(pad, vw - pad - w));
    if (top + h > vh - pad) {
      top = box.top - h - 4;
    }
    top = Math.min(Math.max(pad, top), Math.max(pad, vh - pad - h));
    peek.style.left = `${Math.round(left)}px`;
    peek.style.top = `${Math.round(top)}px`;
  }

  function showPeek(el) {
    if (!peek || !fineHover() || !el || el.classList.contains('wg-ghost')) {
      return;
    }
    if (el.getAttribute('data-overlap') !== '1') {
      return;
    }
    const allDay = el.classList.contains('wg-allday-item') || el.dataset.allday === '1';
    const name = el.dataset.customer || el.dataset.who || '';
    const title = peekJobs[el.dataset.job] || el.dataset.title || '';
    const start = el.dataset.starts || '';
    const end = el.dataset.ends || '';
    let when = '';
    if (allDay) {
      const a = start.slice(0, 10);
      const b = end.slice(0, 10);
      when = a && b && b !== a ? `${a} – ${b}` : 'Heldag';
    } else if (start && end) {
      when = `${start.slice(11, 16)}–${end.slice(11, 16)}`;
    }
    const rows = [];
    if (name) {
      rows.push(`<strong>${peekEscape(name)}</strong>`);
    }
    if (when) {
      rows.push(`<span class="wg-peek-muted">${peekEscape(when)}</span>`);
    }
    if (title) {
      rows.push(`<span>${peekEscape(title)}</span>`);
    }
    if (!rows.length) {
      return;
    }
    peek.innerHTML = rows.join('');
    placePeek(el);
  }

  function bindGridPeek(grid) {
    if (!grid || grid._flowPeekBound) {
      return;
    }
    const node = grid.querySelector('.wg-peek');
    if (!node) {
      return;
    }
    peek = node;
    weekGrid = grid;
    grid._flowPeekBound = true;
    grid.addEventListener('pointerover', (event) => {
      if (event.pointerType && event.pointerType !== 'mouse') {
        return;
      }
      const el = event.target && event.target.closest ? event.target.closest('.wg-item') : null;
      if (!el || !weekGrid.contains(el)) {
        return;
      }
      showPeek(el);
    });
    grid.addEventListener('pointerout', (event) => {
      const el = event.target && event.target.closest ? event.target.closest('.wg-item') : null;
      if (!el) {
        return;
      }
      const next = event.relatedTarget;
      if (next && el.contains(next)) {
        return;
      }
      hidePeek();
    });
  }
  bindGridPeek(weekGrid);

  function paintItemDrag(el, startIso, endIso, allDay) {
    const ghost = ensureGhost(!!allDay);
    const job = [...el.classList].find((name) => name.indexOf('is-') === 0 && name !== 'is-dragging') || 'is-none';
    ghost.className = allDay
      ? 'wg-item wg-allday-item wg-ghost ' + job
      : 'wg-item wg-ghost ' + job;
    ghost.innerHTML = el.innerHTML;
    if (allDay) {
      const row = document.querySelector('.wg-allday');
      if (row && ghost.parentElement !== row) {
        row.appendChild(ghost);
      }
      applyAlldayVisual(ghost, startIso, endIso);
    } else {
      applyTimedVisual(ghost, startIso, endIso);
    }
    el.classList.add('is-dragging');
  }

  function finishItemDrag(event) {
    if (!itemDrag) {
      return;
    }
    const el = itemDrag.btn;
    const state = itemDrag;
    itemDrag = null;
    document.body.classList.remove('is-cal-dragging');
    el.classList.remove('is-dragging', 'is-drag-src');
    skipSlotClick = true;
    if (event) {
      event.preventDefault();
      event.stopPropagation();
    }
    hideGhosts();
    removeDragTip();
    if (state.moved) {
      dragClickBlock = true; // klicket efter släpp ska inte öppna bokningen, även efter window.confirm
    }
    if (state.cancelled) {
      return;
    }
    if (!state.moved) {
      if (calIsPhone()) {
        openRead(el);
      } else {
        openEdit(el);
      }
      return;
    }
    if (state.nextStart === state.origStart && state.nextEnd === state.origEnd) {
      return;
    }
    el.dataset.starts = state.nextStart;
    el.dataset.ends = state.nextEnd;
    if (state.allDay) {
      applyAlldayVisual(el, state.nextStart, state.nextEnd);
    } else {
      applyTimedVisual(el, state.nextStart, state.nextEnd);
    }
    if (!state.allDay && el.dataset.series && state.mode !== 'move') {
      // Kantdragning (ändrad längd) på en återkommande gång: samma fråga, sedan vanligt booking.update med val.
      askSeriesScope({
        kind: 'update', ds: el.dataset, oldStart: state.origStart, oldEnd: state.origEnd, newStart: state.nextStart, newEnd: state.nextEnd,
      }).then((scope) => {
        if (!scope) {
          restoreDragged(el, state);
          return;
        }
        const names = bookingOverlapNames(state.nextStart, state.nextEnd, el.dataset.id || '', el.dataset.assignees || '');
        if (names && !window.confirm(names + ' är redan bokad då. Spara ändå?')) {
          restoreDragged(el, state);
          return;
        }
        saveMoved(el, state.nextStart, state.nextEnd, scope);
      });
      return;
    }
    if (dragMovesTimed(state) && el.dataset.series) {
      // Återkommande bokning: samma fråga som vid Spara. Avbryt/Esc ställer tillbaka kortet och skickar ingenting.
      askSeriesScope({
        kind: 'update', ds: el.dataset, oldStart: state.origStart, oldEnd: state.origEnd, newStart: state.nextStart, newEnd: state.nextEnd,
      }).then((scope) => {
        if (!scope) {
          restoreDragged(el, state);
          return;
        }
        const names = bookingOverlapNames(state.nextStart, state.nextEnd, el.dataset.id || '', el.dataset.assignees || '');
        if (names && !window.confirm(names + ' är redan bokad då. Spara ändå?')) {
          restoreDragged(el, state);
          return;
        }
        saveMovedOnly(el, state, scope);
      });
      return;
    }
    if (dragMovesTimed(state)) {
      const names = bookingOverlapNames(state.nextStart, state.nextEnd, el.dataset.id || '', el.dataset.assignees || '');
      if (names && !window.confirm(names + ' är redan bokad då. Spara ändå?')) {
        restoreDragged(el, state);
        return;
      }
      saveMovedOnly(el, state);
      return;
    }
    saveMoved(el, state.nextStart, state.nextEnd);
  }

  function updateItemDrag(event) {
    if (!itemDrag) {
      return;
    }
    if (itemDrag.cancelled) {
      return; // Esc: ingen ny spökruta eller förhandsruta förrän släpp
    }
    const el = itemDrag.btn;
    if (event.pointerType && event.pointerType !== 'mouse') {
      event.preventDefault();
    }
    const dx = event.clientX - itemDrag.startX;
    const dy = event.clientY - itemDrag.startY;
    if (!itemDrag.moved && Math.hypot(dx, dy) < 6) {
      return;
    }
    if (!itemDrag.moved && Math.abs(dx) >= Math.abs(dy)) {
      itemDrag.mode = 'move';
    }
    itemDrag.moved = true;
    if (itemDrag.allDay) {
      const over = dayAt(event.clientX, event.clientY);
      if (!over) {
        return;
      }
      const first = dayCells[0] ? dayCells[0].dataset.day : '';
      const lastEx = dayCells[dayCells.length - 1] ? String(dayCells[dayCells.length - 1].dataset.ends || '').slice(0, 10) : '';
      const span = Math.max(1, dayDiff(itemDrag.origStart, itemDrag.origEnd));
      let startDay = over.dataset.day || '';
      let endDay = addDaysIso(startDay, span);
      if (itemDrag.mode === 'move') {
        startDay = addDaysIso(over.dataset.day || '', -itemDrag.grabDays);
        endDay = addDaysIso(startDay, span);
      } else if (itemDrag.mode === 'start') {
        startDay = over.dataset.day || '';
        endDay = String(itemDrag.origEnd || '').slice(0, 10);
        if (startDay >= endDay) {
          startDay = addDaysIso(endDay, -1);
        }
      } else {
        startDay = String(itemDrag.origStart || '').slice(0, 10);
        endDay = String(over.dataset.ends || '').slice(0, 10);
        if (endDay <= startDay) {
          endDay = addDaysIso(startDay, 1);
        }
      }
      if (startDay < first) {
        const shift = dayDiff(startDay, first);
        startDay = first;
        endDay = addDaysIso(endDay, shift);
      }
      if (endDay > lastEx) {
        const shift = dayDiff(lastEx, endDay);
        endDay = lastEx;
        startDay = addDaysIso(startDay, -shift);
      }
      if (startDay < first) {
        startDay = first;
      }
      itemDrag.nextStart = `${startDay}T00:00`;
      itemDrag.nextEnd = `${endDay}T00:00`;
      paintItemDrag(el, itemDrag.nextStart, itemDrag.nextEnd, true);
      return;
    }
    const origCol = el.closest('.wg-day-col');
    const over = itemDrag.mode === 'move' ? slotAt(event.clientX, event.clientY) : slotAtInCol(event.clientX, event.clientY, origCol);
    if (!over) {
      return;
    }
    const day = String(over.dataset.starts || '').slice(0, 10);
    const minStart = `${day}T07:00`;
    const maxEnd = `${day}T17:00`;
    let startIso = over.dataset.starts || '';
    let endIso = over.dataset.ends || '';
    if (itemDrag.mode === 'move') {
      const duration = minutesBetween(itemDrag.origStart, itemDrag.origEnd);
      startIso = addMinutes(over.dataset.starts || '', -itemDrag.grabSlots * 30);
      endIso = addMinutes(startIso, duration);
      if (startIso.slice(0, 10) !== day) {
        startIso = minStart;
        endIso = addMinutes(startIso, duration);
      }
      if (startIso < minStart) {
        const shift = minutesBetween(startIso, minStart);
        startIso = minStart;
        endIso = addMinutes(endIso, shift);
      }
      if (endIso > maxEnd) {
        const shift = minutesBetween(maxEnd, endIso);
        endIso = maxEnd;
        startIso = addMinutes(startIso, -shift);
      }
      if (startIso < minStart) {
        startIso = minStart;
      }
    } else if (itemDrag.mode === 'start') {
      startIso = over.dataset.starts || itemDrag.origStart;
      endIso = itemDrag.origEnd;
      if (startIso.slice(0, 10) !== String(endIso).slice(0, 10)) {
        startIso = `${String(endIso).slice(0, 10)}T${String(startIso).slice(11, 16)}`;
      }
      if (durationMinutes(startIso, endIso) === null || durationMinutes(startIso, endIso) < 60) {
        startIso = addMinutes(endIso, -60);
      }
      if (startIso < `${String(endIso).slice(0, 10)}T07:00`) {
        startIso = `${String(endIso).slice(0, 10)}T07:00`;
      }
    } else {
      startIso = itemDrag.origStart;
      endIso = over.dataset.ends || itemDrag.origEnd;
      if (endIso.slice(0, 10) !== String(startIso).slice(0, 10)) {
        endIso = `${String(startIso).slice(0, 10)}T${String(endIso).slice(11, 16)}`;
      }
      if (durationMinutes(startIso, endIso) === null || durationMinutes(startIso, endIso) < 60) {
        endIso = addMinutes(startIso, 60);
      }
      const dayEnd = `${String(startIso).slice(0, 10)}T17:00`;
      if (endIso > dayEnd) {
        endIso = dayEnd;
        if (durationMinutes(startIso, endIso) === null || durationMinutes(startIso, endIso) < 60) {
          startIso = addMinutes(endIso, -60);
        }
      }
    }
    itemDrag.nextStart = startIso;
    itemDrag.nextEnd = endIso;
    paintItemDrag(el, startIso, endIso, false);
    if (dragMovesTimed(itemDrag)) {
      el.classList.add('is-drag-src'); // streckad spökruta på ursprungsplatsen
      paintDragTip(itemDrag, ensureGhost(false));
    }
  }

  document.addEventListener('pointermove', updateItemDrag, { capture: true, passive: false });
  document.addEventListener('pointerup', finishItemDrag, true);
  document.addEventListener('pointercancel', finishItemDrag, true);

  bindPaintedCalendarItems(document);

  const openBookingParams = new URLSearchParams(location.search);
  const openBookingId = String(openBookingParams.get('open') || openBookingParams.get('id') || '').trim();
  function tryOpenBookingById() {
    if (!openBookingId) {
      return;
    }
    const openEl = document.querySelector('[data-js="edit-booking"][data-id="' + openBookingId + '"]');
    if (openEl) {
      openEl.classList.add('is-cal-hit');
      if (typeof calIsPhone === 'function' && calIsPhone()) {
        openRead(openEl);
      } else {
        openEdit(openEl);
      }
    }
  }
  tryOpenBookingById();

  let calWaveGen = 0;
  let calWaveAbort = null;
  const calReady = new Map();
  const calInflight = new Map();
  let calNavBusy = false;
  let calWaitTok = null;
  function calWaitEnd() {
    if (calWaitTok && window.flowWait) {
      window.flowWait.done(calWaitTok);
    }
    calWaitTok = null;
  }
  function calWaitBegin(el) {
    calWaitEnd();
    if (window.flowWait) {
      calWaitTok = window.flowWait.start(el, { dim: false });
    }
  }
  let calJsonGen = 0;

  function calJsonHeaders() {
    return {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
    };
  }

  function calCacheFits(data) {
    const bootEl = document.getElementById('flow-cal-boot');
    let company = '';
    try {
      company = String((JSON.parse((bootEl && bootEl.textContent) || '{}') || {}).company || '');
    } catch {
      company = '';
    }
    const cached = data && data.frame && data.frame.boot ? String(data.frame.boot.company || '') : '';
    return !(company && cached && company !== cached);
  }

  function calDropExcept(url) {
    Array.from(calReady.keys()).forEach((key) => {
      if (key !== url) {
        calReady.delete(key);
      }
    });
    Array.from(calInflight.keys()).forEach((key) => {
      if (key === url) {
        return;
      }
      const entry = calInflight.get(key);
      calInflight.delete(key);
      if (entry && entry.ctrl) {
        try {
          entry.ctrl.abort();
        } catch {
          // already settled
        }
      }
    });
  }

  function calBookingsLoad(url, park) {
    if (calReady.has(url)) {
      const data = calReady.get(url);
      if (!park) {
        calReady.delete(url);
      }
      if (!calCacheFits(data)) {
        calReady.delete(url);
      } else {
        return Promise.resolve(data);
      }
    }
    const existing = calInflight.get(url);
    if (existing) {
      if (!park) {
        existing.park = false;
      }
      return existing.promise;
    }
    const ctrl = new AbortController();
    const entry = { park: !!park, ctrl, promise: null };
    const init = {
      credentials: 'same-origin',
      signal: ctrl.signal,
      headers: calJsonHeaders(),
    };
    if (park) {
      init.priority = 'low';
    }
    entry.promise = fetch(url, init).then((res) => {
      if (!res.ok) {
        const err = new Error('wave');
        err.status = res.status;
        throw err;
      }
      return res.json();
    }).then((data) => {
      if (calInflight.get(url) === entry) {
        calInflight.delete(url);
      }
      if (entry.park && !ctrl.signal.aborted && calCacheFits(data)) {
        calReady.set(url, data);
      }
      return data;
    }).catch((err) => {
      if (calInflight.get(url) === entry) {
        calInflight.delete(url);
      }
      throw err;
    });
    calInflight.set(url, entry);
    return entry.promise;
  }

  function calPrefetchAdjacent() {
    if (calNavBusy || document.visibilityState === 'hidden') {
      return;
    }
    let boot = {};
    try {
      boot = calBoot();
    } catch {
      boot = {};
    }
    const urls = Array.isArray(boot.adjacent) ? boot.adjacent : [];
    const run = () => {
      if (calNavBusy || document.visibilityState === 'hidden') {
        return;
      }
      urls.forEach((url) => {
        const key = String(url || '');
        if (!key || calReady.has(key) || calInflight.has(key)) {
          return;
        }
        calBookingsLoad(key, true).catch(() => {});
      });
    };
    if (typeof window.requestIdleCallback === 'function') {
      window.requestIdleCallback(run, { timeout: 1200 });
    } else {
      window.setTimeout(run, 60);
    }
  }

  function fillCalendarWaves(prepared) {
    if (document.visibilityState === 'hidden') {
      if (calWaveAbort) {
        calWaveAbort.abort();
        calWaveAbort = null;
      }
      return;
    }
    if (window.flowBackground) {
      window.flowBackground.abort();
    }
    if (calWaveAbort) {
      calWaveAbort.abort();
    }
    const waveAbort = new AbortController();
    calWaveAbort = waveAbort;
    const waveGen = ++calWaveGen;
    const bootEl = document.getElementById('flow-cal-boot');
    if (!bootEl) {
      return;
    }
    let boot = null;
    try {
      boot = JSON.parse(bootEl.textContent || 'null');
    } catch {
      boot = null;
    }
    if (!boot || typeof boot !== 'object') {
      return;
    }
    if (String(boot.view || '') === 'list') {
      let listPayload = prepared && prepared.wave === 'list' ? prepared : null;
      if (!listPayload) {
        const seedEl = document.getElementById('flow-cal-seed');
        if (seedEl && seedEl.getAttribute('data-consumed') !== '1') {
          try {
            const seed = JSON.parse(seedEl.textContent || 'null');
            if (seed && seed.wave === 'list') {
              seedEl.setAttribute('data-consumed', '1');
              listPayload = seed;
            }
          } catch {
            listPayload = null;
          }
        }
      }
      if (listPayload) {
        paintCalList(listPayload);
      } else {
        const list = document.querySelector('[data-js="cal-list"]');
        if (list) {
          bindPaintedCalendarItems(list);
        }
      }
      return;
    }
    const cacheName = 'flow.cal.v3.' + String(boot.cacheKey || '');
    let lastBookings = null;
    let lastOutlook = null;
    let outlookPainted = false;
    const jobFilterOn = String(boot.job || '').trim() !== '';
    let outlookPolls = 0;
    let outlookPoll = 0;

    function showOutlookStale(on) {
      const label = document.querySelector('[data-js="cal-stale"]');
      if (!label) {
        return;
      }
      if (!on) {
        label.textContent = 'uppdateras…';
      }
      label.hidden = !on;
    }

    function applyOutlookFreshness(data) {
      const label = document.querySelector('[data-js="cal-stale"]');
      const refresh = data && data.outlook_refresh && typeof data.outlook_refresh === 'object' ? data.outlook_refresh : null;
      const partial = !!(refresh && refresh.partial);
      const stale = !!(data && data.stale) && !partial;
      if (!label) {
        return stale;
      }
      if (partial) {
        label.textContent = String((data && data.stale_label) || 'några kalendrar är gamla');
        label.hidden = false;
        stopOutlookPoll();
        return false;
      }
      label.textContent = 'uppdateras…';
      label.hidden = !stale;
      return stale;
    }

    function stopOutlookPoll() {
      if (outlookPoll) {
        clearTimeout(outlookPoll);
        outlookPoll = 0;
      }
    }

    function nodesFromHtml(html) {
      const box = document.createElement('div');
      box.innerHTML = String(html || '').trim();
      return Array.from(box.children);
    }

    function syncAlldayRows() {
      const row = document.querySelector('.wg-allday');
      if (!row) {
        return;
      }
      const n = row.querySelectorAll('.wg-allday-item:not(.wg-ghost)').length;
      row.style.setProperty('--allday-rows', String(n + 1));
      row.classList.toggle('is-stack', n > 0);
    }

    function clearWave(wave) {
      document.querySelectorAll('[data-wave="' + wave + '"]').forEach((el) => el.remove());
    }

    function insertNodes(host, nodes, wave) {
      if (!host) {
        return;
      }
      nodes.forEach((node) => {
        const tagged = node.getAttribute('data-wave') || wave;
        if (!node.getAttribute('data-wave')) {
          node.setAttribute('data-wave', tagged);
        }
        host.appendChild(node);
        if (nodeOpensBooking(node)) {
          bindEditBooking(node);
        } else if (tagged === 'outlook' || node.getAttribute('data-js') === 'outlook-busy') {
          bindOutlookBusy(node);
        } else {
          bindEditBooking(node);
        }
      });
    }

    function paintPayload(payload, wave) {
      if (!payload || typeof payload !== 'object') {
        return;
      }
      if (wave === 'outlook') {
        outlookPainted = true;
        clearWave('bookings');
        clearWave('outlook');
      } else if (outlookPainted) {
        return;
      } else {
        clearWave(wave);
      }
      const timed = payload.timed && typeof payload.timed === 'object' ? payload.timed : {};
      Object.keys(timed).forEach((day) => {
        const col = document.querySelector('.wg-day-col[data-day="' + day + '"]');
        (timed[day] || []).forEach((html) => insertNodes(col, nodesFromHtml(html), wave));
      });
      const alldayHost = document.querySelector('.wg-allday');
      // Dagvyn: bara heldagar som täcker dagen, i en kolumn och en rad var.
      let dayCol = 0;
      if (boot.view === 'day' && boot.day && boot.monday) {
        dayCol = 2 + Math.round((new Date(boot.day + 'T12:00:00') - new Date(boot.monday + 'T12:00:00')) / 86400000);
      }
      let dayLane = 0;
      (payload.allday || []).forEach((html) => {
        let nodes = nodesFromHtml(html);
        if (dayCol > 0) {
          nodes = nodes.filter((node) => {
            const start = parseInt(node.style.gridColumnStart, 10) || 0;
            const spanHit = String(node.style.gridColumnEnd || '').match(/span\s+(\d+)/);
            const span = spanHit ? parseInt(spanHit[1], 10) : 1;
            if (!start || dayCol < start || dayCol >= start + span) {
              return false;
            }
            dayLane += 1;
            node.style.gridColumn = '2 / span 1';
            node.style.gridRow = String(dayLane);
            return true;
          });
        }
        insertNodes(alldayHost, nodes, wave);
      });
      syncAlldayRows();
      ['early', 'late'].forEach((when) => {
        const row = document.querySelector('[data-js="cal-out"][data-when="' + when + '"]');
        if (!row) {
          return;
        }
        const byDay = payload[when] && typeof payload[when] === 'object' ? payload[when] : {};
        Object.keys(byDay).forEach((day) => {
          const cell = row.querySelector('.wg-out-cell[data-day="' + day + '"]');
          const col = document.querySelector('.wg-day-col[data-day="' + day + '"]');
          (byDay[day] || []).forEach((html) => {
            insertNodes(cell, nodesFromHtml(html), wave);
            // Mobil: samma rad överst/underst i dagens lista.
            const copies = nodesFromHtml(html);
            copies.forEach((node) => {
              node.classList.add('wg-out-inline');
              node.style.order = when === 'early' ? '-1' : '100000';
            });
            insertNodes(col, copies, wave);
          });
        });
        const any = !!row.querySelector('.wg-out-item');
        row.hidden = !any;
        document.querySelectorAll('.wg-day-col').forEach((col) => {
          const cell = row.querySelector('.wg-out-cell[data-day="' + col.dataset.day + '"]');
          col.classList.toggle('has-' + when, !!(cell && cell.querySelector('.wg-out-item')));
        });
      });
      const month = payload.month && typeof payload.month === 'object' ? payload.month : {};
      Object.keys(month).forEach((day) => {
        const cell = document.querySelector('[data-js="month-day"][data-day="' + day + '"]');
        (month[day] || []).forEach((html) => insertNodes(cell, nodesFromHtml(html), wave));
      });
      const sols = payload.sols && typeof payload.sols === 'object' ? payload.sols : {};
      Object.keys(sols).forEach((week) => {
        const weekEl = document.querySelector('.mv-week[data-week="' + week + '"]');
        if (!weekEl) {
          return;
        }
        let box = weekEl.querySelector('.mv-sols');
        if (!box && (sols[week] || []).length) {
          box = document.createElement('div');
          box.className = 'mv-sols';
          const days = weekEl.querySelector('.mv-days');
          weekEl.insertBefore(box, days);
        }
        if (!box) {
          return;
        }
        if (wave === 'outlook') {
          box.querySelectorAll('[data-wave="bookings"], [data-wave="outlook"]').forEach((el) => el.remove());
        } else {
          box.querySelectorAll('[data-wave="' + wave + '"]').forEach((el) => el.remove());
        }
        (sols[week] || []).forEach((html) => {
          const nodes = nodesFromHtml(html);
          nodes.forEach((node) => {
            const lane = document.createElement('div');
            lane.className = 'mv-sol-lane';
            const tagged = node.getAttribute('data-wave') || wave;
            lane.setAttribute('data-wave', tagged);
            lane.appendChild(node);
            box.appendChild(lane);
            bindEditBooking(node);
          });
        });
      });
      if (wave === 'bookings' || wave === 'outlook') {
        tryOpenBookingById();
      }
      fitCalendarPhone();
    }

    function clearWaveIn(host) {
      if (!host) {
        return;
      }
      host.querySelectorAll('[data-wave="bookings"], [data-wave="outlook"]').forEach((el) => el.remove());
    }

    function applyOutlookDelta(data) {
      const delta = data && data.delta && typeof data.delta === 'object' ? data.delta : {};
      const timed = delta.timed && typeof delta.timed === 'object' ? delta.timed : null;
      if (timed) {
        Object.keys(timed).forEach((day) => {
          const col = document.querySelector('.wg-day-col[data-day="' + day + '"]');
          clearWaveIn(col);
          (timed[day] || []).forEach((html) => insertNodes(col, nodesFromHtml(html), 'outlook'));
        });
      }
      if (Object.prototype.hasOwnProperty.call(delta, 'allday')) {
        const alldayHost = document.querySelector('.wg-allday');
        clearWaveIn(alldayHost);
        let dayCol = 0;
        if (boot.view === 'day' && boot.day && boot.monday) {
          dayCol = 2 + Math.round((new Date(boot.day + 'T12:00:00') - new Date(boot.monday + 'T12:00:00')) / 86400000);
        }
        let dayLane = 0;
        (delta.allday || []).forEach((html) => {
          let nodes = nodesFromHtml(html);
          if (dayCol > 0) {
            nodes = nodes.filter((node) => {
              const start = parseInt(node.style.gridColumnStart, 10) || 0;
              const spanHit = String(node.style.gridColumnEnd || '').match(/span\s+(\d+)/);
              const span = spanHit ? parseInt(spanHit[1], 10) : 1;
              if (!start || dayCol < start || dayCol >= start + span) {
                return false;
              }
              dayLane += 1;
              node.style.gridColumn = '2 / span 1';
              node.style.gridRow = String(dayLane);
              return true;
            });
          }
          insertNodes(alldayHost, nodes, 'outlook');
        });
        syncAlldayRows();
      } else if (Object.prototype.hasOwnProperty.call(delta, 'allday_rows')) {
        const row = document.querySelector('.wg-allday');
        if (row) {
          row.style.setProperty('--allday-rows', String(delta.allday_rows));
        }
      }
      ['early', 'late'].forEach((when) => {
        if (!delta[when] || typeof delta[when] !== 'object') {
          return;
        }
        const row = document.querySelector('[data-js="cal-out"][data-when="' + when + '"]');
        if (!row) {
          return;
        }
        Object.keys(delta[when]).forEach((day) => {
          const cell = row.querySelector('.wg-out-cell[data-day="' + day + '"]');
          const col = document.querySelector('.wg-day-col[data-day="' + day + '"]');
          clearWaveIn(cell);
          if (col) {
            col.querySelectorAll('.wg-out-inline[data-wave]').forEach((el) => el.remove());
          }
          (delta[when][day] || []).forEach((html) => {
            insertNodes(cell, nodesFromHtml(html), 'outlook');
            const copies = nodesFromHtml(html);
            copies.forEach((node) => {
              node.classList.add('wg-out-inline');
              node.style.order = when === 'early' ? '-1' : '100000';
            });
            insertNodes(col, copies, 'outlook');
          });
        });
        row.hidden = !row.querySelector('.wg-out-item');
      });
      if (delta.month && typeof delta.month === 'object') {
        Object.keys(delta.month).forEach((day) => {
          const cell = document.querySelector('[data-js="month-day"][data-day="' + day + '"]');
          if (!cell) {
            return;
          }
          cell.querySelectorAll('[data-wave], .mv-item').forEach((el) => el.remove());
          (delta.month[day] || []).forEach((html) => insertNodes(cell, nodesFromHtml(html), 'outlook'));
        });
      }
      if (delta.sols && typeof delta.sols === 'object') {
        Object.keys(delta.sols).forEach((week) => {
          const weekEl = document.querySelector('.mv-week[data-week="' + week + '"]');
          if (!weekEl) {
            return;
          }
          let box = weekEl.querySelector('.mv-sols');
          if (!box && (delta.sols[week] || []).length) {
            box = document.createElement('div');
            box.className = 'mv-sols';
            const days = weekEl.querySelector('.mv-days');
            weekEl.insertBefore(box, days);
          }
          if (!box) {
            return;
          }
          box.querySelectorAll('.mv-sol-lane').forEach((el) => el.remove());
          (delta.sols[week] || []).forEach((html) => {
            nodesFromHtml(html).forEach((node) => {
              const lane = document.createElement('div');
              lane.className = 'mv-sol-lane';
              lane.setAttribute('data-wave', node.getAttribute('data-wave') || 'outlook');
              lane.appendChild(node);
              box.appendChild(lane);
              bindEditBooking(node);
            });
          });
        });
      }
      tryOpenBookingById();
      fitCalendarPhone();
    }

    function freshPaint(data, wave) {
      if (waveGen !== calWaveGen) {
        return;
      }
      if (wave === 'outlook' && data && data.delta && !data.timed) {
        applyOutlookDelta(data);
        return;
      }
      paintPayload(data, wave);
    }

    function remember() {
      if (!cacheName) {
        return;
      }
      try {
        window.localStorage.setItem(cacheName, JSON.stringify({
          bookings: lastBookings,
          outlook: lastOutlook,
        }));
      } catch {
        // private mode
      }
    }

    function fetchWave(url) {
      return fetch(url, {
        credentials: 'same-origin',
        signal: waveAbort.signal,
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-Token': (document.querySelector('meta[name="csrf"]') || {}).content || '',
        },
      }).then((res) => {
        if (!res.ok) {
          throw new Error('wave');
        }
        return res.json();
      });
    }

    let seededNow = false;
    let seedPayload = null;
    const seedEl = document.getElementById('flow-cal-seed');
    if (prepared && prepared.ok && prepared.key && prepared.key === boot.stateKey && prepared.wave !== 'outlook') {
      seedPayload = prepared;
      seededNow = true;
      lastBookings = prepared;
      if (seedEl) {
        seedEl.setAttribute('data-consumed', '1');
      }
    } else if (seedEl && seedEl.getAttribute('data-consumed') !== '1') {
      let seed = null;
      try {
        seed = JSON.parse(seedEl.textContent || 'null');
      } catch {
        seed = null;
      }
      if (seed && seed.key && seed.key === boot.stateKey) {
        seedEl.setAttribute('data-consumed', '1');
        seedPayload = seed;
        lastBookings = seed;
        seededNow = true;
      }
    }
    // Mjuk navigering river det synliga rutnätet. Första HTML-sidan har redan
    // korten, så den ska inte ritas om och inte hämtas igen. Ett dolt veckorutnät
    // under månaden räknas inte som synliga kort.
    let visibleBooking = false;
    document.querySelectorAll('[data-js="cal-page"] [data-js="edit-booking"]').forEach((node) => {
      if (!node.closest('[hidden]')) {
        visibleBooking = true;
      }
    });
    if (seededNow && seedPayload && !visibleBooking) {
      freshPaint(seedPayload, 'bookings');
    }
    if (!seededNow) {
      try {
        const cached = JSON.parse(window.localStorage.getItem(cacheName) || 'null');
        if (cached && typeof cached === 'object') {
          if (cached.bookings) {
            paintPayload(cached.bookings, 'bookings');
          }
          if (cached.outlook && !jobFilterOn) {
            paintPayload(cached.outlook, 'outlook');
          }
        }
      } catch {
        // ignore stale cache
      }
    }

    const bookingsUrl = seededNow ? '' : String(boot.bookings || '');
    const outlookUrl = String(boot.outlook || '');
    const paintBookings = bookingsUrl
      ? fetchWave(bookingsUrl).then((data) => {
        lastBookings = data;
        freshPaint(data, 'bookings');
        remember();
      }).catch(() => {})
      : Promise.resolve();
    showOutlookStale(false);
    paintBookings.then(() => {
      if (waveAbort.signal.aborted || !outlookUrl || jobFilterOn) {
        showOutlookStale(false);
        if (!waveAbort.signal.aborted) {
          calPrefetchAdjacent();
        }
        return;
      }
      return fetchWave(outlookUrl).then((data) => {
        lastOutlook = data;
        freshPaint(data, 'outlook');
        remember();
        if (applyOutlookFreshness(data)) {
          scheduleOutlookPoll();
        } else {
          stopOutlookPoll();
        }
        calPrefetchAdjacent();
      }).catch(() => {});
    });

    function scheduleOutlookPoll() {
      stopOutlookPoll();
      if (outlookPolls >= 24 || waveAbort.signal.aborted || !outlookUrl || jobFilterOn) {
        return;
      }
      outlookPoll = setTimeout(() => {
        outlookPoll = 0;
        if (waveAbort.signal.aborted || !outlookUrl || jobFilterOn) {
          return;
        }
        outlookPolls += 1;
        fetchWave(outlookUrl).then((data) => {
          if (waveGen !== calWaveGen || waveAbort.signal.aborted) {
            return;
          }
          lastOutlook = data;
          freshPaint(data, 'outlook');
          remember();
          if (applyOutlookFreshness(data)) {
            scheduleOutlookPoll();
          }
        }).catch(() => {});
      }, 15000);
    }
  }
  fillCalendarWaves();

  function slotAtInCol(x, y, col) {
    if (col) {
      const hit = Array.from(col.querySelectorAll('[data-js="slot"]')).find((cell) => {
        const box = cell.getBoundingClientRect();
        return y >= box.top && y < box.bottom;
      });
      if (hit) {
        return hit;
      }
    }
    return slotAt(x, y);
  }

  function clearDrag() {
    drag = null;
    hideGhosts();
    slots.forEach((s) => s.classList.remove('is-dragging'));
  }

  function bindSlotCell(slot) {
    if (slot._flowSlotBound) {
      return;
    }
    slot._flowSlotBound = true;
    slot.addEventListener('pointerdown', (event) => {
      if (ignoreOccupiedSlot(event)) {
        return;
      }
      if (event.button !== 0 && event.pointerType === 'mouse') {
        return;
      }
      drag = { start: slot, end: slot };
      paintTimedGhost(slot, slot);
      try {
        slot.setPointerCapture(event.pointerId);
      } catch {
        // Capture is optional; move still works via elementFromPoint.
      }
    });
    slot.addEventListener('pointermove', (event) => {
      if (!drag) {
        return;
      }
      const over = slotAt(event.clientX, event.clientY);
      if (!over || !sameDay(drag.start, over)) {
        return;
      }
      drag.end = over;
      paintTimedGhost(drag.start, drag.end);
    });
    slot.addEventListener('pointerup', (event) => {
      if (!drag) {
        return;
      }
      if (ignoreOccupiedSlot(event)) {
        clearDrag();
        skipSlotClick = true;
        return;
      }
      const state = drag;
      const over = slotAt(event.clientX, event.clientY);
      if (over && sameDay(state.start, over)) {
        state.end = over;
      }
      clearDrag();
      skipSlotClick = true;
      const range = rangeOf(state.start, state.end);
      openCreate(range.start, range.end, range.anchor || state.start, state.start !== state.end);
    });
    slot.addEventListener('pointercancel', () => {
      clearDrag();
    });
    slot.addEventListener('click', (event) => {
      if (ignoreOccupiedSlot(event)) {
        event.preventDefault();
        return;
      }
      if (skipSlotClick) {
        skipSlotClick = false;
        event.preventDefault();
        return;
      }
      openCreate(slot.dataset.starts, slot.dataset.ends, slot);
    });
  }
  slots.forEach(bindSlotCell);

  let dayDrag = null;

  function paintDays(from, to) {
    paintAlldayGhost(from, to);
  }

  function dayRangeOf(a, b) {
    const dayA = a.dataset.day || '';
    const dayB = b.dataset.day || '';
    const first = dayA <= dayB ? a : b;
    const last = dayA <= dayB ? b : a;
    return { start: first.dataset.starts, end: last.dataset.ends, anchor: first };
  }

  function clearDayDrag() {
    dayDrag = null;
    hideGhosts();
    dayCells.forEach((cell) => cell.classList.remove('is-dragging'));
  }

  const weekPrev = document.querySelector('a.week-nav-prev');
  const weekNext = document.querySelector('a.week-nav-next');
  const WEEK_SWIPE_AXIS = 10;
  const WEEK_SWIPE_PX = 48;
  const WEEK_SWIPE_RATIO = 1.25;
  let weekSwipe = null;

  function weekSwipeHref(dir) {
    const link = document.querySelector(dir === 'next' ? 'a.week-nav-next' : 'a.week-nav-prev');
    return link ? link.getAttribute('href') : '';
  }

  function cancelItemDragForSwipe() {
    if (!itemDrag) {
      return;
    }
    const el = itemDrag.btn;
    const state = itemDrag;
    itemDrag = null;
    document.body.classList.remove('is-cal-dragging');
    removeDragTip();
    if (el) {
      el.classList.remove('is-dragging', 'is-drag-src');
      if (state.allDay) {
        applyAlldayVisual(el, state.origStart, state.origEnd);
      } else {
        applyTimedVisual(el, state.origStart, state.origEnd);
      }
    }
    hideGhosts();
  }

  function goWeekSwipe(dir) {
    const href = weekSwipeHref(dir);
    if (!href) {
      return;
    }
    skipSlotClick = true;
    clearDrag();
    cancelItemDragForSwipe();
    calSoftNav(href, true);
  }

  function weekSwipeFromAllDay(event) {
    const path = typeof event.composedPath === 'function' ? event.composedPath() : [];
    for (let i = 0; i < path.length; i++) {
      const node = path[i];
      if (node && node.classList && (node.classList.contains('wg-allday') || node.classList.contains('wg-allday-cell') || node.classList.contains('wg-allday-item'))) {
        return true;
      }
    }
    return !!(event.target && event.target.closest && event.target.closest('.wg-allday'));
  }

  let weekSwipeDoc = false;
  function bindGridSwipe(grid) {
    if (!grid || grid._flowSwipeBound || !weekPrev || !weekNext) {
      return;
    }
    grid._flowSwipeBound = true;
    weekGrid = grid;
    grid.addEventListener('pointerdown', (event) => {
      if (weekSwipe) {
        return;
      }
      if (event.pointerType === 'mouse') {
        return;
      }
      if (event.button !== 0) {
        return;
      }
      if (sheet.open) {
        return;
      }
      if (weekSwipeFromAllDay(event)) {
        return;
      }
      weekSwipe = {
        id: event.pointerId,
        x: event.clientX,
        y: event.clientY,
        axis: '',
      };
    }, true);

    const endWeekSwipe = (event) => {
      if (weekSwipe && event.pointerId === weekSwipe.id) {
        weekSwipe = null;
      }
    };
    if (!weekSwipeDoc) {
      weekSwipeDoc = true;
      document.addEventListener('pointermove', (event) => {
        if (!weekSwipe || event.pointerId !== weekSwipe.id || weekSwipe.axis === 'y') {
          return;
        }
        const dx = event.clientX - weekSwipe.x;
        const dy = event.clientY - weekSwipe.y;
        const ax = Math.abs(dx);
        const ay = Math.abs(dy);
        if (!weekSwipe.axis) {
          if (ax < WEEK_SWIPE_AXIS && ay < WEEK_SWIPE_AXIS) {
            return;
          }
          weekSwipe.axis = ax > ay * WEEK_SWIPE_RATIO ? 'x' : 'y';
          if (weekSwipe.axis === 'x') {
            skipSlotClick = true;
            clearDrag();
            cancelItemDragForSwipe();
            try {
              const cap = event.target;
              if (cap && typeof cap.releasePointerCapture === 'function' && typeof cap.hasPointerCapture === 'function' && cap.hasPointerCapture(event.pointerId)) {
                cap.releasePointerCapture(event.pointerId);
              }
            } catch {
              // Capture release is optional.
            }
            try {
              event.preventDefault();
            } catch {
              // Some browsers reject preventDefault on passive paths.
            }
          }
        }
        if (weekSwipe.axis === 'x' && ax >= WEEK_SWIPE_PX) {
          try {
            event.preventDefault();
          } catch {
            // ignore
          }
          const dir = dx < 0 ? 'next' : 'prev';
          weekSwipe = null;
          goWeekSwipe(dir);
        }
      }, { capture: true, passive: false });
      document.addEventListener('pointerup', endWeekSwipe, true);
      document.addEventListener('pointercancel', endWeekSwipe, true);
    }
  }
  bindGridSwipe(weekGrid);

  function bindDayCell(cell) {
    if (cell._flowDayBound) {
      return;
    }
    cell._flowDayBound = true;
    cell.addEventListener('pointerdown', (event) => {
      if (ignoreOccupiedSlot(event)) {
        return;
      }
      if (event.button !== 0 && event.pointerType === 'mouse') {
        return;
      }
      dayDrag = { start: cell, end: cell };
      paintAlldayGhost(cell, cell);
      try {
        cell.setPointerCapture(event.pointerId);
      } catch {
        // Capture is optional.
      }
    });
    cell.addEventListener('pointermove', (event) => {
      if (!dayDrag) {
        return;
      }
      const over = dayAt(event.clientX, event.clientY);
      if (!over) {
        return;
      }
      dayDrag.end = over;
      paintDays(dayDrag.start, dayDrag.end);
    });
    cell.addEventListener('pointerup', (event) => {
      if (!dayDrag) {
        return;
      }
      if (ignoreOccupiedSlot(event)) {
        clearDayDrag();
        skipSlotClick = true;
        return;
      }
      const state = dayDrag;
      const over = dayAt(event.clientX, event.clientY);
      if (over) {
        state.end = over;
      }
      clearDayDrag();
      skipSlotClick = true;
      const range = dayRangeOf(state.start, state.end);
      openCreate(range.start, range.end, range.anchor || state.start, state.start !== state.end);
    });
    cell.addEventListener('pointercancel', () => {
      clearDayDrag();
    });
    cell.addEventListener('click', (event) => {
      if (ignoreOccupiedSlot(event)) {
        event.preventDefault();
        return;
      }
      if (skipSlotClick) {
        skipSlotClick = false;
        event.preventDefault();
        return;
      }
      openCreate(cell.dataset.starts, cell.dataset.ends, cell);
    });
  }
  dayCells.forEach(bindDayCell);

  function bindMonthDay(cell) {
    if (cell._flowMonthBound) {
      return;
    }
    cell._flowMonthBound = true;
    cell.addEventListener('click', (event) => {
      if (event.target.closest('[data-js="edit-booking"], [data-js="outlook-busy"]')) {
        return;
      }
      openCreate(cell.dataset.starts, cell.dataset.ends, cell);
    });
  }
  document.querySelectorAll('[data-js="month-day"]').forEach(bindMonthDay);

  /* Mobil: veckan som lista. Tryck på dagens tomma yta = ny bokning den dagen
     (första halvtimmen som inte är upptagen), förifylld med vald person. */
  function bindMobileDayCol(col) {
    if (col._flowMobileDayBound) {
      return;
    }
    col._flowMobileDayBound = true;
    col.addEventListener('click', (event) => {
      // Tidsrutnätet tar klicket på lediga rutor. Kolumnen ska inte öppna en bokning till.
      if (!calIsPhone() || (col.querySelector && col.querySelector('[data-js="slot"]'))) {
        return;
      }
      if (event.target.closest('[data-js="edit-booking"], [data-js="outlook-busy"]')) {
        return;
      }
      const cells = Array.from(col.querySelectorAll('[data-js="slot"]'));
      if (!cells.length) {
        return;
      }
      event.preventDefault();
      const day = col.dataset.day || String((cells[0] && cells[0].dataset.starts) || '').slice(0, 10);
      if (!day) {
        return;
      }
      const job = selectedJobKey();
      const start = job === 'laddbox' || job === 'batteri' || job === 'sol' ? `${day}T07:00` : `${day}T09:00`;
      const end = job === 'laddbox' || job === 'batteri' || job === 'sol' ? `${day}T08:00` : `${day}T10:00`;
      openCreate(start, end, col, false);
    });
  }
  document.querySelectorAll('.wg-day-col').forEach(bindMobileDayCol);

  function rebindCalendarCells() {
    slots = Array.from(document.querySelectorAll('[data-js="slot"]'));
    dayCells = Array.from(document.querySelectorAll('[data-js="allday"]'));
    slots.forEach(bindSlotCell);
    dayCells.forEach(bindDayCell);
    document.querySelectorAll('[data-js="month-day"]').forEach(bindMonthDay);
    document.querySelectorAll('.wg-day-col').forEach(bindMobileDayCol);
    bindPaintedCalendarItems(document);
    bindNewBookingButtons();
  }

  /* Byte av vecka, filter och kontor utan helsidesladdning. Samma vy (vecka/månad)
     byts på plats; annars vanlig navigering. */
  let calNavGen = 0;
  let calNavAbort = null;
  window.addEventListener('flow:nav', () => {
    calNavGen += 1;
    calWaveGen += 1;
    calJsonGen += 1;
    calNavBusy = false;
    calDropExcept('');
    if (calNavAbort) {
      calNavAbort.abort();
      calNavAbort = null;
    }
    if (calWaveAbort) {
      calWaveAbort.abort();
      calWaveAbort = null;
    }
    const loadingPage = document.querySelector('[data-js="cal-page"]');
    if (loadingPage) {
      loadingPage.classList.remove('is-loading');
      calWaitEnd();
    }
  });
  function calSameView(doc) {
    const now = document.querySelector('.month-cal') ? 'month' : (document.querySelector('.week-grid') ? 'week' : '');
    const next = doc.querySelector('.month-cal') ? 'month' : (doc.querySelector('.week-grid') ? 'week' : '');
    return now !== '' && now === next;
  }
  function calSwap(doc) {
    const swapInner = (sel) => {
      const from = doc.querySelector(sel);
      const to = document.querySelector(sel);
      if (from && to) {
        to.innerHTML = from.innerHTML;
      }
    };
    const swapOuter = (sel) => {
      const from = doc.querySelector(sel);
      const to = document.querySelector(sel);
      if (from && to) {
        to.replaceWith(document.importNode(from, true));
      }
    };
    swapInner('.cal-page .week-nav');
    swapInner('.cal-page .cal-filter-main');
    swapOuter('.cal-page [data-js="cal-accounts"]');
    swapOuter('.cal-page .cal-week-log');
    swapOuter('#flow-cal-boot');
    swapInner('.chrome-company');
    const grid = document.querySelector('.cal-page .week-grid');
    const nextGrid = doc.querySelector('.cal-page .week-grid');
    if (grid && nextGrid) {
      grid.className = nextGrid.className;
      const keepPeek = grid.querySelector('.wg-peek');
      grid.innerHTML = nextGrid.innerHTML;
      const freshPeek = grid.querySelector('.wg-peek');
      if (keepPeek && freshPeek) {
        freshPeek.replaceWith(keepPeek);
      }
    } else {
      swapOuter('.cal-page .month-cal');
    }
    const company = doc.getElementById('booking-company');
    const companyField = document.getElementById('booking-company');
    if (company && companyField) {
      companyField.value = company.value;
    }
    const pick = doc.querySelector('#booking-form .who-job-pick');
    const pickHere = document.querySelector('#booking-form .who-job-pick');
    if (pick && pickHere) {
      pickHere.innerHTML = pick.innerHTML;
    }
    const nextForm = doc.getElementById('booking-form');
    if (nextForm) {
      bookingForm.setAttribute('action', nextForm.getAttribute('action') || bookingForm.getAttribute('action'));
    }
    if (doc.title) {
      document.title = doc.title;
    }
  }
  function calPageHref(href) {
    const u = new URL(href, window.location.href);
    u.searchParams.delete('intent');
    u.searchParams.delete('cal_delta');
    u.searchParams.delete('_t');
    u.searchParams.delete('ws');
    return u.pathname + u.search + u.hash;
  }

  function calBookingsHref(href) {
    const u = new URL(href, window.location.href);
    u.searchParams.set('p', 'bookings');
    u.searchParams.set('intent', 'calendar-bookings');
    u.searchParams.delete('cal_delta');
    u.searchParams.delete('open');
    u.searchParams.delete('from_reminder');
    u.searchParams.delete('kontakt');
    u.searchParams.delete('_t');
    u.searchParams.delete('ws');
    return u.pathname + u.search + u.hash;
  }

  function calSameCompanyHref(href) {
    let dest;
    try {
      dest = new URL(href, window.location.href);
    } catch {
      return false;
    }
    if ((dest.searchParams.get('p') || '') !== 'bookings') {
      return false;
    }
    if (dest.searchParams.get('open') || dest.searchParams.get('id') || dest.searchParams.get('from_reminder') || dest.searchParams.get('kontakt')) {
      return false;
    }
    const bootNow = calBoot();
    const co = dest.searchParams.get('co') || '';
    if (co && bootNow.company && co !== String(bootNow.company)) {
      return false;
    }
    return true;
  }

  /* Ny vy-sektion läggs i .cal-main, före veckologgen och listan. Förr
     lades den före #flow-cal-boot, alltså utanför .cal-main: veckan hamnade
     under hela layouten medan månaden låg kvar överst. Och page.insertBefore
     med ett ankare inne i .cal-main kastade, så bytet blev en omladdning. */
  function calInsertView(page, node, anchorSel) {
    const main = page.querySelector('.cal-main') || page;
    const anchor = main.querySelector(anchorSel || ':scope > .cal-week-log, :scope > .cal-list');
    if (anchor && anchor.parentNode === main) {
      main.insertBefore(node, anchor);
      return;
    }
    main.appendChild(node);
  }

  function paintWeekFrame(page, frame) {
    const month = page.querySelector('.month-cal');
    if (month) {
      month.hidden = true;
    }
    let grid = page.querySelector('.week-grid');
    if (!grid) {
      grid = document.createElement('section');
      grid.className = 'week-grid';
      calInsertView(page, grid);
    }
    grid.hidden = false;
    grid.classList.toggle('is-day', frame.view === 'day');
    if (frame.view !== 'day' && Array.isArray(frame.days) && frame.days.length === 7) {
      grid.style.setProperty('--cal-cols', '7');
    } else {
      grid.style.removeProperty('--cal-cols');
    }
    if (frame.phoneFrom != null) {
      grid.dataset.phoneFrom = String(frame.phoneFrom);
    }
    const peekNode = grid.querySelector('.wg-peek');
    const days = Array.isArray(frame.days) ? frame.days : [];
    const sample = days[0] && days[0].date ? days[0].date : '2026-01-05';
    const slots = [];
    for (let mins = 7 * 60; mins < 17 * 60; mins += 30) {
      const end = mins + 30;
      const pad = (n) => String(n).padStart(2, '0');
      slots.push({
        starts: sample.slice(0, 10) + 'T' + pad(Math.floor(mins / 60)) + ':' + pad(mins % 60),
        ends: sample.slice(0, 10) + 'T' + pad(Math.floor(end / 60)) + ':' + pad(end % 60),
        half: mins % 60 !== 0,
        hour: mins % 60 === 0 ? pad(Math.floor(mins / 60)) : '',
      });
    }
    grid.replaceChildren();
    const head = document.createElement('div');
    head.className = 'wg-head';
    head.appendChild(document.createElement('span'));
    days.forEach((day) => {
      const cell = document.createElement('div');
      cell.className = 'wg-day' + (day.today ? ' is-today' : '') + (day.red ? ' is-red' : '');
      if (day.red) {
        cell.title = day.red;
      }
      cell.appendChild(document.createTextNode(day.head || ''));
      if (day.red) {
        cell.appendChild(document.createTextNode(' '));
        const red = document.createElement('span');
        red.className = 'wg-red';
        red.textContent = day.red;
        cell.appendChild(red);
      }
      head.appendChild(cell);
    });
    grid.appendChild(head);
    ['early', 'late'].forEach((when) => {
      const row = document.createElement('div');
      row.className = 'wg-out is-' + when;
      row.setAttribute('data-js', 'cal-out');
      row.dataset.when = when;
      row.hidden = true;
      const label = document.createElement('span');
      label.className = 'wg-out-label';
      label.textContent = when === 'early' ? 'Före 07' : 'Efter 17';
      row.appendChild(label);
      days.forEach((day) => {
        const cell = document.createElement('div');
        cell.className = 'wg-out-cell';
        cell.dataset.day = day.date || '';
        row.appendChild(cell);
      });
      if (when === 'early') {
        grid.appendChild(row);
      } else {
        row.dataset.calLate = '1';
        grid.appendChild(row);
      }
    });
    const allday = document.createElement('div');
    allday.className = 'wg-allday';
    allday.style.setProperty('--allday-rows', '1');
    const alLabel = document.createElement('span');
    alLabel.className = 'wg-allday-label';
    alLabel.textContent = 'Heldag';
    allday.appendChild(alLabel);
    days.forEach((day, i) => {
      const cell = document.createElement('div');
      cell.className = 'wg-allday-cell' + (day.today ? ' is-today' : '');
      cell.setAttribute('data-js', 'allday');
      cell.dataset.day = day.date || '';
      cell.dataset.starts = (day.date || '') + 'T00:00';
      const next = new Date((day.date || sample) + 'T12:00:00');
      next.setDate(next.getDate() + 1);
      const pad = (n) => String(n).padStart(2, '0');
      cell.dataset.ends = next.getFullYear() + '-' + pad(next.getMonth() + 1) + '-' + pad(next.getDate()) + 'T00:00';
      cell.style.gridColumn = String(i + 2);
      allday.appendChild(cell);
    });
    const earlyRow = grid.querySelector('[data-when="early"]');
    if (earlyRow && earlyRow.nextSibling) {
      grid.insertBefore(allday, earlyRow.nextSibling);
    } else {
      grid.appendChild(allday);
    }
    const body = document.createElement('div');
    body.className = 'wg-body';
    const hours = document.createElement('div');
    hours.className = 'wg-hours';
    slots.forEach((slot) => {
      const span = document.createElement('span');
      span.className = 'wg-hour' + (slot.half ? ' is-half' : '');
      span.textContent = slot.hour;
      hours.appendChild(span);
    });
    body.appendChild(hours);
    days.forEach((day) => {
      const col = document.createElement('div');
      col.className = 'wg-day-col' + (day.today ? ' is-today' : '') + (day.red ? ' is-red' : '');
      col.dataset.day = day.date || '';
      const bits = [day.label || day.head || ''];
      if (day.red) {
        bits.push(day.red);
      }
      if (day.today) {
        bits.push('idag');
      }
      col.dataset.label = bits.filter(Boolean).join(' · ');
      const daySlots = calSlotRowsFor(day.date || sample);
      daySlots.forEach((slot, i) => {
        const cell = document.createElement('div');
        cell.className = 'wg-cell' + (slot.half ? ' is-half' : '');
        cell.setAttribute('data-js', 'slot');
        cell.dataset.starts = slot.starts;
        cell.dataset.ends = slot.ends;
        cell.style.gridRow = String(i + 1);
        col.appendChild(cell);
      });
      body.appendChild(col);
    });
    grid.appendChild(body);
    const late = grid.querySelector('[data-cal-late="1"]');
    if (late) {
      grid.appendChild(late);
    }
    if (peekNode) {
      grid.appendChild(peekNode);
    } else {
      const peekNew = document.createElement('div');
      peekNew.className = 'wg-peek';
      peekNew.hidden = true;
      peekNew.setAttribute('aria-hidden', 'true');
      grid.appendChild(peekNew);
    }
    let log = page.querySelector('.cal-week-log');
    if (!log) {
      log = document.createElement('details');
      log.className = 'cal-week-log';
      const summary = document.createElement('summary');
      summary.textContent = page.dataset.copyCore === '1' ? 'Ändringar den här veckan' : 'Veckologg';
      const logBody = document.createElement('div');
      logBody.setAttribute('data-cal-log-body', '');
      log.append(summary, logBody);
      calInsertView(page, log, ':scope > .cal-list');
    }
    log.hidden = false;
    log.open = false;
    log.removeAttribute('data-loaded');
    const logBody = log.querySelector('[data-cal-log-body]');
    if (logBody) {
      logBody.textContent = '';
    }
  }

  function calSlotRowsFor(day) {
    const rows = [];
    const pad = (n) => String(n).padStart(2, '0');
    for (let mins = 7 * 60; mins < 17 * 60; mins += 30) {
      const end = mins + 30;
      rows.push({
        starts: day + 'T' + pad(Math.floor(mins / 60)) + ':' + pad(mins % 60),
        ends: day + 'T' + pad(Math.floor(end / 60)) + ':' + pad(end % 60),
        half: mins % 60 !== 0,
      });
    }
    return rows;
  }

  function paintMonthFrame(page, frame) {
    const grid = page.querySelector('.week-grid');
    if (grid) {
      grid.hidden = true;
    }
    const log = page.querySelector('.cal-week-log');
    if (log) {
      log.hidden = true;
    }
    let month = page.querySelector('.month-cal');
    if (!month) {
      month = document.createElement('section');
      month.className = 'month-cal';
      calInsertView(page, month, ':scope > .week-grid, :scope > .cal-week-log, :scope > .cal-list');
    }
    month.hidden = false;
    month.replaceChildren();
    const spec = frame.month || {};
    const head = document.createElement('div');
    head.className = 'mv-head';
    head.setAttribute('aria-hidden', 'true');
    (spec.head || []).forEach((name) => {
      const span = document.createElement('span');
      span.textContent = name;
      head.appendChild(span);
    });
    month.appendChild(head);
    (spec.weeks || []).forEach((week) => {
      const article = document.createElement('article');
      article.className = 'mv-week';
      article.dataset.week = week.monday || '';
      const title = document.createElement('h3');
      title.className = 'mv-week-label';
      title.textContent = week.label || '';
      const daysWrap = document.createElement('div');
      daysWrap.className = 'mv-days';
      (week.days || []).forEach((day) => {
        const cell = document.createElement('div');
        cell.className = 'mv-day' + (day.out ? ' is-out' : '') + (day.today ? ' is-today' : '') + (day.red ? ' is-red' : '');
        cell.setAttribute('data-js', 'month-day');
        cell.dataset.day = day.date || '';
        cell.dataset.starts = day.starts || '';
        cell.dataset.ends = day.ends || '';
        const date = document.createElement('span');
        date.className = 'mv-date';
        date.appendChild(document.createTextNode(day.n || ''));
        if (day.red) {
          date.appendChild(document.createTextNode(' '));
          const red = document.createElement('span');
          red.className = 'mv-red';
          red.textContent = day.red;
          date.appendChild(red);
        }
        cell.appendChild(date);
        daysWrap.appendChild(cell);
      });
      article.append(title, daysWrap);
      month.appendChild(article);
    });
    if (spec.legend) {
      const box = document.createElement('div');
      box.innerHTML = String(spec.legend);
      while (box.firstChild) {
        month.appendChild(box.firstChild);
      }
    }
  }

  function paintCalRanges(nav, ranges) {
    if (!nav || !ranges) {
      return;
    }
    const labels = { today: 'Idag', week: 'Vecka', month: 'Månad' };
    nav.textContent = '';
    ['today', 'week', 'month'].forEach((key) => {
      const spec = ranges[key];
      if (!spec) {
        return;
      }
      const link = document.createElement('a');
      link.className = 'chip' + (spec.on ? ' is-on' : '');
      link.href = spec.href || '#';
      link.setAttribute('data-js', 'cal-nav');
      link.setAttribute('data-range', key);
      if (spec.on) {
        link.setAttribute('aria-current', 'page');
      }
      link.textContent = labels[key] || key;
      nav.appendChild(link);
    });
  }

  function paintCalList(data) {
    const page = document.querySelector('[data-js="cal-page"]');
    if (!page || !data) {
      return;
    }
    if (data.frame) {
      applyCalFrame(data.frame);
    }
    let list = page.querySelector('[data-js="cal-list"]');
    if (!list) {
      list = document.createElement('section');
      list.className = 'cal-list';
      list.setAttribute('data-js', 'cal-list');
      const log = page.querySelector('.cal-week-log');
      calInsertView(page, list, ':scope > .cal-none');
    }
    list.hidden = false;
    list.innerHTML = typeof data.html === 'string' ? data.html : '';
    bindPaintedCalendarItems(list);
  }

  function calListHref(href) {
    const u = new URL(href, window.location.href);
    u.searchParams.set('p', 'bookings');
    u.searchParams.set('view', 'list');
    u.searchParams.set('range', 'next');
    u.searchParams.set('intent', 'calendar-list');
    u.searchParams.delete('cal_delta');
    u.searchParams.delete('open');
    u.searchParams.delete('from_reminder');
    u.searchParams.delete('kontakt');
    u.searchParams.delete('_t');
    u.searchParams.delete('ws');
    u.searchParams.delete('q');
    return u.pathname + u.search + u.hash;
  }

  function calendarLaneParts(style) {
    const text = String(style || '');
    const laneN = /(?:^|;)\s*--lane-n:\s*(\d+)/.exec(text);
    const laneI = /(?:^|;)\s*--lane-i:\s*(\d+)/.exec(text);
    const row = /grid-row:\s*(\d+)\s*\/\s*span\s*(\d+)/.exec(text);
    const col = /grid-column:\s*(\d+)\s*\/\s*span\s*(\d+)/.exec(text);
    return {
      n: laneN ? Number(laneN[1]) : 1,
      i: laneI ? Number(laneI[1]) : 0,
      row: row ? Number(row[1]) : 1,
      span: row ? Number(row[2]) : 1,
      col: col ? Number(col[1]) : 0,
      colSpan: col ? Number(col[2]) : 1,
    };
  }

  function calendarItemTitle(el) {
    const bits = [];
    el.querySelectorAll('.wg-time, .wg-lead, .wg-meta').forEach((node) => {
      if (node.classList.contains('wg-days')) {
        return;
      }
      const text = (node.textContent || '').trim();
      if (text) {
        bits.push(text);
      }
    });
    if (bits.length) {
      el.title = bits.join(' · ');
    }
  }

  function calendarDayHref(iso) {
    const link = document.querySelector('.cal-views a[data-view="day"]');
    if (!link || !iso) {
      return '#';
    }
    try {
      const url = new URL(link.getAttribute('href'), window.location.href);
      url.searchParams.set('view', 'day');
      url.searchParams.set('d', iso);
      return url.pathname + url.search;
    } catch {
      return link.href;
    }
  }

  function calendarRestorePhoneFit(el) {
    if (!el || el.getAttribute('data-phone-fit') !== '1') {
      return;
    }
    const saved = el.getAttribute('data-cal-style');
    if (saved != null) {
      if (saved === '') {
        el.removeAttribute('style');
      } else {
        el.setAttribute('style', saved);
      }
    }
    el.classList.remove('is-phone-hidden');
    el.removeAttribute('data-phone-fit');
    el.removeAttribute('data-cal-style');
  }

  function calendarMarkPhoneFit(el) {
    if (!el || el.getAttribute('data-phone-fit') === '1') {
      return;
    }
    el.setAttribute('data-phone-fit', '1');
    el.setAttribute('data-cal-style', el.getAttribute('style') || '');
  }

  function fitCalendarPhone() {
    const page = document.querySelector('[data-js="cal-page"]');
    if (!page) {
      return;
    }
    page.querySelectorAll('.wg-lane-more').forEach((node) => node.remove());
    const grid = page.querySelector('.week-grid');
    const narrow = !!(window.matchMedia && window.matchMedia('(max-width: 768px)').matches);
    const adjusted = page.querySelectorAll('.wg-item[data-phone-fit="1"]');
    adjusted.forEach(calendarRestorePhoneFit);
    if (grid) {
      grid.querySelectorAll('.wg-item').forEach(calendarItemTitle);
    }
    if (!narrow || !grid || grid.hidden || grid.classList.contains('is-day')) {
      return;
    }
    const heads = Array.from(grid.querySelectorAll('.wg-head .wg-day')).filter((el) => window.getComputedStyle(el).display !== 'none');
    const cols = Array.from(grid.querySelectorAll('.wg-day-col')).filter((el) => window.getComputedStyle(el).display !== 'none');
    cols.forEach((col, index) => {
      let width = col.getBoundingClientRect ? col.getBoundingClientRect().width : 0;
      if (!(width >= 40)) {
        const view = window.innerWidth || 0;
        const pad = 32;
        const gutter = 36;
        const gaps = 16;
        width = view > 0 ? Math.max(0, (view - pad - gutter - gaps) / 5) : 200;
      }
      const cap = width / 2 < 70 ? 1 : 2;
      let hiddenCount = 0;
      col.querySelectorAll('.wg-item:not(.wg-ghost)').forEach((el) => {
        const parts = calendarLaneParts(el.getAttribute('style') || '');
        if (parts.n <= cap) {
          return;
        }
        if (parts.i >= cap) {
          calendarMarkPhoneFit(el);
          el.classList.add('is-phone-hidden');
          hiddenCount += 1;
          return;
        }
        calendarMarkPhoneFit(el);
        el.style.setProperty('--lane-n', String(cap));
      });
      const head = heads[index];
      if (!hiddenCount || !head || !col.dataset.day) {
        return;
      }
      const link = document.createElement('a');
      link.className = 'wg-lane-more';
      link.setAttribute('data-js', 'cal-nav');
      link.href = calendarDayHref(col.dataset.day);
      link.textContent = '+' + hiddenCount;
      link.title = hiddenCount + ' till i dagvyn';
      head.appendChild(link);
    });
  }

  function applyCalFrame(frame) {
    const page = document.querySelector('[data-js="cal-page"]');
    if (!page || !frame) {
      return;
    }
    page.querySelectorAll('a.week-nav-prev:not(.cal-phone-prev)').forEach((prev) => {
      if (frame.prev) {
        prev.href = frame.prev.href;
        prev.setAttribute('aria-label', frame.prev.aria || '');
      }
    });
    page.querySelectorAll('a.week-nav-next:not(.cal-phone-next)').forEach((next) => {
      if (frame.next) {
        next.href = frame.next.href;
        next.setAttribute('aria-label', frame.next.aria || '');
      }
    });
    const phonePrev = page.querySelector('a.cal-phone-prev');
    const phoneNext = page.querySelector('a.cal-phone-next');
    if (phonePrev && frame.phonePrev) {
      phonePrev.href = frame.phonePrev.href;
      phonePrev.setAttribute('aria-label', frame.phonePrev.aria || '');
    }
    if (phoneNext && frame.phoneNext) {
      phoneNext.href = frame.phoneNext.href;
      phoneNext.setAttribute('aria-label', frame.phoneNext.aria || '');
    }
    const label = page.querySelector('.week-label');
    if (label) {
      label.textContent = frame.label || '';
    }
    const phoneLabel = page.querySelector('[data-js="cal-phone-label"]');
    if (phoneLabel && frame.phoneLabel) {
      phoneLabel.textContent = frame.phoneLabel;
    }
    const todayJump = page.querySelector('a.week-today');
    if (todayJump && frame.todayHref) {
      todayJump.href = frame.todayHref;
    }
    const count = page.querySelector('[data-js="cal-filter-count"]');
    if (count && frame.filterCount != null) {
      count.textContent = String(frame.filterCount);
    }
    const mini = document.querySelector('[data-js="cal-mini"]');
    if (mini && typeof frame.mini === 'string') {
      mini.innerHTML = frame.mini;
    }
    const box = page.querySelector('.week-pick-box');
    if (box && frame.pick) {
      box.dataset.base = frame.pick.base || '';
      box.dataset.who = frame.pick.who || '';
      box.dataset.job = frame.pick.job || '';
      box.dataset.view = frame.pick.view || '';
    }
    const weeks = page.querySelector('.week-weeks');
    if (weeks) {
      weeks.textContent = '';
      (frame.chips || []).forEach((chip) => {
        const link = document.createElement('a');
        link.className = 'week-chip' + (chip.on ? ' is-on' : '');
        link.href = chip.href || '#';
        const nr = document.createElement('span');
        nr.className = 'week-chip-nr';
        nr.textContent = chip.nr || '';
        const range = document.createElement('span');
        range.className = 'week-chip-range';
        range.textContent = chip.range || '';
        link.append(nr, range);
        weeks.appendChild(link);
      });
    }
    const now = page.querySelector('a.week-now');
    if (now && frame.nowHref) {
      now.href = frame.nowHref;
    }
    const views = frame.views || {};
    document.querySelectorAll('.cal-views a.chip').forEach((link) => {
      const spec = views[link.getAttribute('data-view')];
      if (!spec) {
        return;
      }
      link.href = spec.href;
      link.classList.toggle('is-on', !!spec.on);
      if (spec.on) {
        link.setAttribute('aria-current', 'page');
      } else {
        link.removeAttribute('aria-current');
      }
    });
    const people = document.querySelector('.cal-filter-people');
    if (people && typeof frame.staff === 'string') {
      people.innerHTML = frame.staff;
    }
    const jobs = document.querySelector('.cal-filter-products');
    if (jobs && typeof frame.jobs === 'string') {
      jobs.innerHTML = frame.jobs;
    }
    if (frame.formAction && bookingForm) {
      bookingForm.setAttribute('action', frame.formAction);
    }
    const list = page.querySelector('[data-js="cal-list"]');
    const rangesNav = page.querySelector('[data-js="cal-list-ranges"]');
    page.classList.toggle('is-list', frame.view === 'list');
    ['week', 'day', 'month', 'list'].forEach((name) => {
      page.classList.toggle('is-' + name, frame.view === name);
    });
    const liveGrid = page.querySelector('.week-grid');
    if (liveGrid && frame.phoneFrom != null) {
      liveGrid.dataset.phoneFrom = String(frame.phoneFrom);
    }
    if (frame.view === 'list') {
      const grid = page.querySelector('.week-grid');
      const month = page.querySelector('.month-cal');
      if (grid) {
        grid.hidden = true;
      }
      if (month) {
        month.hidden = true;
      }
      if (list) {
        list.hidden = false;
      }
      if (rangesNav) {
        rangesNav.hidden = false;
        paintCalRanges(rangesNav, frame.ranges);
      }
    } else {
      if (list) {
        list.hidden = true;
        list.replaceChildren();
      }
      if (rangesNav) {
        rangesNav.hidden = true;
      }
      if (frame.view === 'month' && frame.month) {
        paintMonthFrame(page, frame);
      } else {
        paintWeekFrame(page, frame);
      }
    }
    const bootEl = document.getElementById('flow-cal-boot');
    if (bootEl && frame.boot) {
      bootEl.textContent = JSON.stringify(frame.boot);
    }
    if (frame.title) {
      document.title = frame.title;
    }
    rebindCalendarCells();
    const grid = page.querySelector('.week-grid');
    if (grid && !grid.hidden && typeof bindGridPeek === 'function') {
      bindGridPeek(grid);
    }
    if (grid && !grid.hidden && typeof bindGridSwipe === 'function') {
      bindGridSwipe(grid);
    }
    fitCalendarPhone();
  }

  let calPendingOpen = '';

  function calOpenPainted(id) {
    id = String(id || '').trim();
    if (!id) {
      return false;
    }
    const el = document.querySelector('[data-js="cal-page"] [data-js="edit-booking"][data-id="' + id + '"]');
    if (!el) {
      return false;
    }
    el.classList.add('is-cal-hit');
    if (calIsPhone()) {
      openRead(el);
    } else {
      openEdit(el);
    }
    return true;
  }

  function calListNav(href, push) {
    const page = document.querySelector('[data-js="cal-page"]');
    if (!page) {
      window.location.href = href;
      return Promise.resolve();
    }
    const gen = ++calJsonGen;
    calNavGen += 1;
    calWaveGen += 1;
    if (calNavAbort) {
      calNavAbort.abort();
      calNavAbort = null;
    }
    if (calWaveAbort) {
      calWaveAbort.abort();
      calWaveAbort = null;
    }
    if (window.flowBackground) {
      window.flowBackground.abort();
    }
    if (sheet && sheet.open) {
      closeBookingSheet();
    }
    page.classList.add('is-loading');
    calWaitBegin(page);
    calNavBusy = true;
    if (push) {
      const next = calPageHref(href);
      const here = window.location.pathname + window.location.search + window.location.hash;
      if (next !== here) {
        try {
          history.pushState({ cal: 1, flowShell: 1 }, '', next);
        } catch {
          // ignore
        }
      }
    }
    const listUrl = calListHref(window.location.href);
    const ctrl = new AbortController();
    calNavAbort = ctrl;
    return fetch(listUrl, {
      credentials: 'same-origin',
      signal: ctrl.signal,
      headers: calJsonHeaders(),
    }).then((res) => {
      if (!res.ok) {
        throw new Error('list');
      }
      return res.json();
    }).then((data) => {
      if (gen !== calJsonGen) {
        return;
      }
      if (!data || !data.ok) {
        calWaitEnd();
        window.location.href = calPageHref(href);
        return;
      }
      paintCalList(data);
      page.classList.remove('is-loading');
      calWaitEnd();
      if (calPendingOpen) {
        calOpenPainted(calPendingOpen);
        calPendingOpen = '';
      }
    }).catch((err) => {
      if (err && err.name === 'AbortError') {
        if (gen === calJsonGen) {
          page.classList.remove('is-loading');
          calWaitEnd();
        }
        return;
      }
      if (gen !== calJsonGen) {
        return;
      }
      calWaitEnd();
      window.location.href = calPageHref(href);
    }).finally(() => {
      if (gen === calJsonGen) {
        calNavBusy = false;
      }
    });
  }

  /* «Ladda fler»: nästa 20 från servern läggs under listan. En dag som
     redan har rubrik fylls på i stället för att få en till. */
  function calListMore(list, btn) {
    const holder = btn.closest('.cal-list-more') || btn;
    const offset = Math.max(0, Number(btn.getAttribute('data-offset') || '0'));
    const u = new URL(calListHref(window.location.href), window.location.href);
    u.searchParams.set('offset', String(offset));
    u.searchParams.set('chunk', '1');
    const gen = calJsonGen;
    btn.disabled = true;
    btn.textContent = 'Laddar…';
    return fetch(u.pathname + u.search, {
      credentials: 'same-origin',
      headers: calJsonHeaders(),
    }).then((res) => {
      if (!res.ok) {
        throw new Error('more');
      }
      return res.json();
    }).then((data) => {
      if (gen !== calJsonGen || !list.isConnected) {
        return;
      }
      if (!data || !data.ok) {
        throw new Error('more');
      }
      const box = document.createElement('div');
      box.innerHTML = typeof data.html === 'string' ? data.html : '';
      Array.from(box.children).forEach((node) => {
        if (node.matches('article.cal-list-day')) {
          const days = list.querySelectorAll('article.cal-list-day');
          const last = days.length ? days[days.length - 1] : null;
          if (last && last.dataset.date && last.dataset.date === node.dataset.date) {
            Array.from(node.children).forEach((child) => {
              if (!child.matches('h3')) {
                last.appendChild(child);
              }
            });
            return;
          }
        }
        list.insertBefore(node, holder);
      });
      holder.remove();
      bindPaintedCalendarItems(list);
    }).catch(() => {
      if (btn.isConnected) {
        btn.disabled = false;
        btn.textContent = 'Ladda fler';
      }
    });
  }

  function calJsonNav(href, push) {
    if (!href) {
      return Promise.resolve();
    }
    const page = document.querySelector('[data-js="cal-page"]');
    if (!page || !calSameCompanyHref(href)) {
      window.location.href = href;
      return Promise.resolve();
    }
    let dest;
    try {
      dest = new URL(href, window.location.href);
    } catch {
      window.location.href = href;
      return Promise.resolve();
    }
    if ((dest.searchParams.get('view') || '') === 'list') {
      return calListNav(href, push);
    }
    const gen = ++calJsonGen;
    calNavGen += 1;
    calWaveGen += 1;
    if (calNavAbort) {
      calNavAbort.abort();
      calNavAbort = null;
    }
    if (calWaveAbort) {
      calWaveAbort.abort();
      calWaveAbort = null;
    }
    if (window.flowBackground) {
      window.flowBackground.abort();
    }
    if (sheet && sheet.open) {
      closeBookingSheet();
    }
    page.classList.add('is-loading');
    calWaitBegin(page);
    calNavBusy = true;
    if (push) {
      const next = calPageHref(href);
      const here = window.location.pathname + window.location.search + window.location.hash;
      if (next !== here) {
        try {
          history.pushState({ cal: 1, flowShell: 1 }, '', next);
        } catch {
          // ignore
        }
      }
    }
    const bookingsUrl = calBookingsHref(window.location.href);
    calDropExcept(bookingsUrl);
    return calBookingsLoad(bookingsUrl, false).then((data) => {
      if (gen !== calJsonGen) {
        return;
      }
      if (!data || !data.ok || !data.frame) {
        calWaitEnd();
        window.location.href = calPageHref(href);
        return;
      }
      applyCalFrame(data.frame);
      fillCalendarWaves(data);
      page.classList.remove('is-loading');
      calWaitEnd();
      if (calPendingOpen) {
        calOpenPainted(calPendingOpen);
        calPendingOpen = '';
      }
    }).catch((err) => {
      if (err && err.name === 'AbortError') {
        if (gen === calJsonGen) {
          page.classList.remove('is-loading');
          calWaitEnd();
        }
        return;
      }
      if (gen !== calJsonGen) {
        return;
      }
      calWaitEnd();
      window.location.href = calPageHref(href);
    }).finally(() => {
      if (gen === calJsonGen) {
        calNavBusy = false;
      }
    });
  }

  function calSoftNav(href, push) {
    calJsonNav(href, push);
  }
  window.flowCalSoftNav = calSoftNav;

  function calBootData() {
    const bootEl = document.getElementById('flow-cal-boot');
    if (!bootEl) {
      return { view: '', day: '', today: '' };
    }
    try {
      const boot = JSON.parse(bootEl.textContent || 'null') || {};
      return {
        view: String(boot.view || ''),
        day: String(boot.day || ''),
        today: String(boot.today || ''),
      };
    } catch {
      return { view: '', day: '', today: '' };
    }
  }

  function calTodayTarget(link) {
    try {
      return new URL(link.href, window.location.origin).searchParams.get('d') || '';
    } catch {
      return '';
    }
  }

  function calOpenCardWhen() {
    if (sheet && sheet.open && startDay) {
      return {
        day: String(startDay.value || ''),
        time: startTime ? String(startTime.value || '') : '',
        kind: 'sheet',
        el: null,
      };
    }
    if (readBox && readBox.open && readEl && readEl.dataset && readEl.dataset.starts) {
      const raw = String(readEl.dataset.starts || '');
      const match = raw.match(/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/);
      if (match) {
        return { day: match[1], time: match[2], kind: 'read', el: readEl };
      }
    }
    return { day: '', time: '', kind: '', el: null };
  }

  function flashCalToday(day, cardEl) {
    const col = day ? document.querySelector('.wg-day-col[data-day="' + day + '"]') : null;
    const nodes = [document.querySelector('a.week-today'), col, cardEl];
    nodes.forEach((el) => {
      if (!el) {
        return;
      }
      el.classList.remove('is-today-ping');
      void el.offsetWidth;
      el.classList.add('is-today-ping');
      window.setTimeout(() => {
        el.classList.remove('is-today-ping');
      }, 1000);
    });
    const hour = String(new Date().getHours()).padStart(2, '0');
    const slot = col ? col.querySelector('[data-js="slot"][data-starts="' + day + 'T' + hour + ':00"]') : null;
    const scrollEl = cardEl || slot || col;
    if (scrollEl && typeof scrollEl.scrollIntoView === 'function') {
      try {
        scrollEl.scrollIntoView({ block: 'center', inline: 'nearest' });
      } catch {
        scrollEl.scrollIntoView();
      }
    }
  }

  function applyCalToday(plan, card) {
    if (plan.action === 'set-today' && card && card.kind === 'sheet' && startDay && plan.day && plan.time) {
      startDay.value = plan.day;
      if (startTime) {
        startTime.value = plan.time;
      }
      syncWhenFromTimes();
      paintSvDay();
    }
    flashCalToday(plan.day, card && card.el);
    const sv = document.getElementById('booking-start-day-sv');
    if (sv && sheet && sheet.open) {
      sv.classList.add('is-today-ping');
      window.setTimeout(() => sv.classList.remove('is-today-ping'), 1000);
    }
  }

  if (!window.__flowCalNavBound) {
    window.__flowCalNavBound = true;
    document.addEventListener('click', (event) => {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      const link = event.target.closest ? event.target.closest('a[href]') : null;
      if (!link || !document.querySelector('[data-js="cal-page"]')) {
        return;
      }
      if (link.closest('.chrome-company')) {
        return;
      }
      const inCal = link.matches('[data-js="cal-nav"], .cal-page .cal-filter-main a.chip, .cal-page .cal-filter-products a.chip, .cal-page a.week-chip, .cal-page a.week-now');
      if (!inCal || !calSameCompanyHref(link.href)) {
        return;
      }
      event.preventDefault();
      event.stopPropagation();
      event.stopImmediatePropagation();
      const pick = link.closest('details.week-pick');
      if (pick) {
        pick.open = false;
      }
      if (link.classList.contains('week-today')) {
        const boot = calBootData();
        const card = calOpenCardWhen();
        const target = calTodayTarget(link) || boot.today;
        const plan = (typeof flowCalTodayPlan === 'function')
          ? flowCalTodayPlan(boot.view, boot.day || boot.today, target, card.day, card.time, card.kind)
          : { action: 'navigate', day: target, time: '' };
        if (plan.action === 'feedback' || plan.action === 'set-today') {
          applyCalToday(plan, card);
          return;
        }
      }
      calJsonNav(link.href, true);
    }, true);
    document.addEventListener('click', (event) => {
      const btn = event.target && event.target.closest ? event.target.closest('[data-js="cal-list-more"]') : null;
      const list = btn ? btn.closest('[data-js="cal-list"]') : null;
      if (!btn || !list || btn.disabled) {
        return;
      }
      event.preventDefault();
      calListMore(list, btn);
    });
    window.addEventListener('popstate', (event) => {
      if (!document.querySelector('[data-js="cal-page"]')) {
        return;
      }
      if (!calSameCompanyHref(window.location.href)) {
        return;
      }
      if (event && typeof event.stopImmediatePropagation === 'function') {
        event.stopImmediatePropagation();
      }
      calJsonNav(window.location.href, false).then(() => {
        if (typeof window.flowCalSearchSync === 'function') {
          window.flowCalSearchSync();
        }
      });
    });
  }

  document.querySelectorAll('[data-js="close-sheet"]').forEach((el) => {
    el.addEventListener('click', () => requestCloseBookingSheet());
  });
  const sheetRead = bookingForm.querySelector('[data-js="sheet-read"]');
  if (sheetRead) {
    sheetRead.addEventListener('click', () => {
      if (sheetEditEl) {
        openRead(sheetEditEl);
      }
    });
  }
  sheet.addEventListener('click', (event) => {
    if (event.target !== sheet) {
      return;
    }
    if (performance.now() < ignoreCloseUntil) {
      return;
    }
    const under = elementUnderDialog(sheet, event.clientX, event.clientY);
    const todayLink = under && under.closest ? under.closest('a.week-today') : null;
    if (todayLink && sheetEditEl) {
      const raw = String(sheetEditEl.dataset.starts || '');
      const match = raw.match(/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/);
      const boot = calBootData();
      const plan = (typeof flowCalPopupToday === 'function')
        ? flowCalPopupToday(match ? match[1] : '', match ? match[2] : '', String(boot.today || ''))
        : { action: 'close', day: '', time: '' };
      if (plan.action === 'feedback') {
        const card = sheetEditEl;
        closeBookingSheet();
        requestAnimationFrame(() => flashCalToday(plan.day, card));
        return;
      }
    }
    requestCloseBookingSheet();
  });

  function calSearchInit() {
    const box = document.querySelector('[data-js="cal-search"]');
    if (!box || box._flowBound) {
      return;
    }
    box._flowBound = true;
    const input = box.querySelector('[data-js="cal-search-q"]');
    const hitsEl = box.querySelector('[data-js="cal-search-hits"]');
    const toggle = box.querySelector('[data-js="cal-search-toggle"]');
    if (!input || !hitsEl) {
      return;
    }
    let timer = 0;
    let gen = 0;
    let abort = null;
    let pushed = false;
    const scopeBox = box.querySelector('[data-js="cal-search-scope"]');
    const SCOPES = ['auto', 'mina', 'alla', 'allt'];
    let scope = new URLSearchParams(window.location.search).get('scope') || (window.FlowSearch ? window.FlowSearch.readScope('kalender') : '') || 'auto';
    if (SCOPES.indexOf(scope) === -1) {
      scope = 'auto';
    }
    if (scopeBox && window.FlowSearch) {
      window.FlowSearch.scopeChips(scopeBox, SCOPES, scope, (s) => {
        scope = s;
        window.FlowSearch.writeScope('kalender', s);
        const q = input.value.trim();
        setUrlQ(q.length >= 2 ? q : '', false);
        if (q.length >= 2) {
          run(input.value);
        }
      });
    }

    function setUrlQ(q, push) {
      try {
        const u = new URL(window.location.href);
        if (q) {
          u.searchParams.set('q', q);
        } else {
          u.searchParams.delete('q');
        }
        // scope i URL:en bara när det avviker från auto.
        u.searchParams.delete('scope');
        if (scope !== 'auto') {
          u.searchParams.set('scope', scope);
        }
        const next = u.pathname + u.search + u.hash;
        const here = window.location.pathname + window.location.search + window.location.hash;
        if (next === here) {
          return;
        }
        if (push && !pushed) {
          history.pushState({ cal: 1, flowShell: 1, calSearch: 1 }, '', next);
          pushed = true;
        } else {
          history.replaceState({ cal: 1, flowShell: 1, calSearch: 1 }, '', next);
        }
      } catch {
        // ignore
      }
    }

    function renderHits(items, q) {
      hitsEl.textContent = '';
      if (!q || q.length < 2) {
        hitsEl.hidden = true;
        return;
      }
      hitsEl.hidden = false;
      if (!items.length) {
        const empty = document.createElement('p');
        empty.className = 'cal-search-empty';
        empty.textContent = 'Inga träffar.';
        hitsEl.appendChild(empty);
        // Steg 3: 0 träffar i kalendern → kontakter i valt bolag med modulchip.
        if (window.FlowSearch) {
          const s3 = document.createElement('div');
          s3.className = 'flow-step3-box';
          hitsEl.appendChild(s3);
          const p3 = window.FlowSearch.step3(s3, q, 'kalender');
          if (p3) {
            p3.catch(() => {});
          }
        }
        return;
      }
      items.forEach((hit) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'cal-search-hit';
        const date = document.createElement('span');
        date.className = 'cal-search-hit-date';
        date.textContent = String(hit.date_label || '');
        const title = document.createElement('span');
        title.className = 'cal-search-hit-title';
        title.textContent = String(hit.title || '');
        const meta = document.createElement('span');
        meta.className = 'cal-search-hit-meta';
        const bits = [];
        if (hit.time) {
          bits.push(hit.time);
        }
        if (hit.address) {
          bits.push(hit.address);
        }
        meta.textContent = bits.join(' · ');
        btn.append(date, title, meta);
        if (hit.label) {
          const tag = document.createElement('span');
          tag.className = 'flow-step3-tag';
          tag.textContent = String(hit.label);
          btn.appendChild(tag);
        }
        btn.addEventListener('click', () => {
          let dest;
          try {
            dest = new URL(String(hit.href || ''), window.location.href);
          } catch {
            return;
          }
          const openId = dest.searchParams.get('open') || String(hit.id || '');
          dest.searchParams.delete('open');
          dest.searchParams.delete('q');
          dest.searchParams.delete('id');
          hitsEl.hidden = true;
          box.classList.remove('is-open');
          calPendingOpen = openId;
          calJsonNav(dest.pathname + dest.search + dest.hash, true).then(() => {
            if (calPendingOpen) {
              calOpenPainted(calPendingOpen);
              calPendingOpen = '';
            }
          });
        });
        hitsEl.appendChild(btn);
      });
    }

    function run(q) {
      q = String(q || '').trim();
      if (q.length < 2) {
        renderHits([], q);
        if (!q) {
          setUrlQ('', false);
        }
        return;
      }
      const my = ++gen;
      if (abort) {
        abort.abort();
      }
      abort = new AbortController();
      let searchUrl;
      try {
        const boot = calBoot();
        searchUrl = new URL(String(boot.search || window.location.href), window.location.href);
        searchUrl.searchParams.set('intent', 'calendar-search');
        searchUrl.searchParams.set('q', q);
        searchUrl.searchParams.set('scope', scope);
        searchUrl.searchParams.delete('open');
      } catch {
        return;
      }
      fetch(searchUrl.pathname + searchUrl.search, {
        credentials: 'same-origin',
        signal: abort.signal,
        headers: calJsonHeaders(),
      }).then((res) => res.json()).then((data) => {
        if (my !== gen) {
          return;
        }
        renderHits(Array.isArray(data && data.hits) ? data.hits : [], q);
      }).catch((err) => {
        if (err && err.name === 'AbortError') {
          return;
        }
      });
    }

    input.addEventListener('input', () => {
      const q = input.value.trim();
      setUrlQ(q.length >= 2 ? q : '', q.length >= 2);
      window.clearTimeout(timer);
      timer = window.setTimeout(() => run(input.value), 220);
    });
    input.addEventListener('focus', () => {
      box.classList.add('is-open');
      if (toggle) {
        toggle.setAttribute('aria-expanded', 'true');
      }
      if (input.value.trim().length >= 2 && hitsEl.childNodes.length) {
        hitsEl.hidden = false;
      }
    });
    if (toggle) {
      toggle.addEventListener('click', () => {
        box.classList.add('is-open');
        toggle.setAttribute('aria-expanded', 'true');
        input.focus();
      });
    }
    document.addEventListener('click', (event) => {
      if (!box.contains(event.target)) {
        hitsEl.hidden = true;
        box.classList.remove('is-open');
        if (toggle) {
          toggle.setAttribute('aria-expanded', 'false');
        }
      }
    });
    window.flowCalSearchSync = function () {
      const q = new URLSearchParams(window.location.search).get('q') || '';
      if (input.value !== q) {
        input.value = q;
      }
      if (q.length >= 2) {
        box.classList.add('is-open');
        run(q);
      } else {
        hitsEl.hidden = true;
      }
    };
    const startQ = input.value.trim() || (new URLSearchParams(window.location.search).get('q') || '');
    if (startQ.length >= 2) {
      input.value = startQ;
      box.classList.add('is-open');
      run(startQ);
    }
  }
  calSearchInit();

  function calFilterSheetInit() {
    const side = document.querySelector('[data-js="cal-side"]');
    const scrim = document.querySelector('.cal-scrim');
    const openBtn = document.querySelector('[data-js="cal-filter-open"]');
    if (!side || side._flowFilterBound) {
      return;
    }
    side._flowFilterBound = true;
    const setOpen = (on) => {
      side.classList.toggle('is-open', on);
      if (scrim) {
        scrim.hidden = !on;
      }
      if (openBtn) {
        openBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
      }
    };
    if (openBtn) {
      openBtn.addEventListener('click', () => setOpen(true));
    }
    document.querySelectorAll('[data-js="cal-filter-close"]').forEach((el) => {
      el.addEventListener('click', (event) => {
        if (el.tagName === 'A') {
          return;
        }
        event.preventDefault();
        setOpen(false);
      });
    });
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && side.classList.contains('is-open')) {
        setOpen(false);
      }
    });
  }
  calFilterSheetInit();
  fitCalendarPhone();
  if (window.matchMedia) {
    const phoneLanesMq = window.matchMedia('(max-width: 768px)');
    const onPhoneLanes = () => fitCalendarPhone();
    if (phoneLanesMq.addEventListener) {
      phoneLanesMq.addEventListener('change', onPhoneLanes);
    } else if (phoneLanesMq.addListener) {
      phoneLanesMq.addListener(onPhoneLanes);
    }
  }

  window.flowRebindCalendar = rebindCalendarCells;
  window.flowFillCalendar = fillCalendarWaves;
  document.addEventListener('toggle', (event) => {
    const box = event.target;
    if (!box || !box.classList || !box.classList.contains('cal-week-log') || !box.open) {
      return;
    }
    if (box.getAttribute('data-loaded') === '1') {
      return;
    }
    const boot = calBoot();
    const logUrl = String(boot.log || '');
    const body = box.querySelector('[data-cal-log-body]');
    if (logUrl === '' || !body) {
      return;
    }
    box.setAttribute('data-loaded', '1');
    fetch(logUrl, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json, text/html' },
    }).then((res) => res.json()).then((data) => {
      const lines = data && Array.isArray(data.lines) ? data.lines : [];
      body.textContent = '';
      if (lines.length === 0) {
        const empty = document.createElement('p');
        empty.textContent = 'Inget den här veckan.';
        body.appendChild(empty);
        return;
      }
      lines.forEach((line) => {
        const p = document.createElement('p');
        p.textContent = String(line);
        body.appendChild(p);
      });
    }).catch(() => {
      box.removeAttribute('data-loaded');
    });
  }, true);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
      if (calWaveAbort) {
        calWaveAbort.abort();
        calWaveAbort = null;
      }
      return;
    }
    if (document.getElementById('flow-cal-boot')) {
      fillCalendarWaves();
    }
  });
  window.flowFitCalendarPhone = fitCalendarPhone;
  window.flowApplyTimedVisual = applyTimedVisual;
  window.flowOpenFromReminder = openFromReminderSeed;
  try {
    openFromReminderSeed();
  } catch {
    // Förifylld bokning får inte lämna kalendern utan klick.
  }
  }
  window.flowBootCalendar = flowBootCalendar;
  flowBootCalendar();
})();

/* uppdelning: app-datumvaljare.js app-sigen-kalkyl.js app-offert-ev.js app-offert-spara.js app-kalender-konton.js app-rot.js app-mall.js */
