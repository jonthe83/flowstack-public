/* Del 7 av app.js (filuppdelning, KOM-124): ROT-sidan (page-rot). Fristående toppnivå-IIFE, laddas direkt efter app-kalender-konton.js, i den här ordningen. */
(function () {
  function flowBootRot() {
  if (!document.body.classList.contains('page-rot')) {
    return;
  }
  const root = document.querySelector('.rot-app') || document.querySelector('main.main');
  if (!root) {
    return;
  }
  if (root.dataset.flowBoot === '1') {
    return;
  }
  if (window.__flowRotBound) {
    window.__flowShellFallback = true;
    return;
  }
  window.__flowRotBound = true;
  root.dataset.flowBoot = '1';
  const spinner = root.querySelector('.loading-spinner');
  let hideTimer = 0;
  function setSearching(on) {
    root.classList.toggle('is-searching', on);
    if (spinner) {
      spinner.classList.toggle('is-on', on);
      spinner.setAttribute('aria-busy', on ? 'true' : 'false');
      spinner.hidden = !on;
      spinner.style.display = on ? '' : 'none';
    }
    window.clearTimeout(hideTimer);
    if (on) {
      hideTimer = window.setTimeout(() => setSearching(false), 20000);
    }
  }
  setSearching(false);
  function controlLabel(el) {
    return `${el.textContent || el.value || ''} ${el.getAttribute('aria-label') || ''}`.replace(/\s+/g, ' ').trim();
  }
  function isDetailsToggle(el) {
    const label = controlLabel(el);
    return /detaljer/i.test(label) && /visa mer|dölj/i.test(label);
  }
  function isSearchControl(el) {
    if (!(el instanceof HTMLElement)) {
      return false;
    }
    const label = controlLabel(el);
    if (isDetailsToggle(el) || /importera|laga/i.test(label)) {
      return false;
    }
    return /sök/i.test(label) || el.matches('button[type="submit"], input[type="submit"]');
  }
  function detailsTargets(btn) {
    const scope = btn.closest('.response-card') || root;
    const wraps = [...scope.querySelectorAll('.extra-details, .extra-info, .extra-wrap, [data-extra], #extra-details, #more-details')];
    if (wraps.length) {
      return wraps;
    }
    return [...scope.querySelectorAll('.extra-table')];
  }
  function isShown(el) {
    if (el.hasAttribute('hidden') || el.classList.contains('hidden') || el.classList.contains('is-hidden')) {
      return false;
    }
    if (el.style.display === 'none') {
      return false;
    }
    if (!el.classList.contains('is-open') && el.matches('.extra-details, .extra-info, .extra-wrap')) {
      return false;
    }
    const css = window.getComputedStyle(el);
    if (css.display === 'none' || css.visibility === 'hidden') {
      return false;
    }
    return el.getClientRects().length > 0;
  }
  function showEl(el) {
    el.removeAttribute('hidden');
    el.classList.remove('hidden', 'is-hidden', 'd-none');
    el.classList.add('is-open');
    el.style.display = '';
  }
  function hideEl(el) {
    el.classList.remove('is-open', 'open');
    el.removeAttribute('hidden');
    el.style.display = '';
  }
  function setDetailsLabel(btn, open) {
    const icon = btn.querySelector('svg, i, .icon, .ico');
    const text = open ? 'Dölj detaljer' : 'Visa mer detaljer';
    const current = controlLabel(btn);
    if (/detaljer/i.test(current) && (open ? /dölj/i.test(current) : /visa mer/i.test(current)) && btn.getAttribute('aria-expanded') === (open ? 'true' : 'false')) {
      return;
    }
    if (icon && btn.childNodes.length) {
      [...btn.childNodes].forEach((node) => {
        if (node.nodeType === Node.TEXT_NODE && node.textContent.trim()) {
          node.textContent = ` ${text}`;
        }
      });
      if (![...btn.childNodes].some((node) => node.nodeType === Node.TEXT_NODE && /detaljer/i.test(node.textContent))) {
        btn.append(` ${text}`);
      }
    } else {
      btn.textContent = text;
    }
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  }
  function toggleDetails(btn) {
    const card = btn.closest('.response-card') || root;
    const targets = detailsTargets(btn);
    if (!targets.length) {
      return;
    }
    const open = targets.some((el) => !isShown(el));
    targets.forEach((el) => {
      const chain = [];
      let node = el;
      while (node && node !== card && node !== root) {
        chain.unshift(node);
        node = node.parentElement;
      }
      chain.forEach(open ? showEl : hideEl);
    });
    setDetailsLabel(btn, open);
  }
  function closeDetailsOnLoad() {
    root.querySelectorAll('.extra-details, .extra-info, .extra-wrap').forEach((el) => {
      if (!el.classList.contains('is-open')) {
        el.style.display = '';
        el.classList.remove('open');
      }
    });
    root.querySelectorAll('button, a, [role="button"]').forEach((btn) => {
      if (isDetailsToggle(btn) && !/dölj/i.test(controlLabel(btn))) {
        setDetailsLabel(btn, false);
      }
    });
  }
  closeDetailsOnLoad();
  function titleCaseSv(text) {
    return String(text).replace(/[A-ZÅÄÖa-zåäö]+/g, (word) => {
      if (/^\d/.test(word)) {
        return word;
      }
      return word.charAt(0).toUpperCase() + word.slice(1).toLowerCase();
    });
  }
  function formatMatchedAddress(raw) {
    let text = String(raw).replace(/^(?:Matchad\s+adress|Adress):\s*/i, '').replace(/\s+/g, ' ').trim();
    const tokens = text.split(' ').filter(Boolean);
    const dedup = [];
    tokens.forEach((token) => {
      if (!dedup.length || dedup[dedup.length - 1].toLowerCase() !== token.toLowerCase()) {
        dedup.push(token);
      }
    });
    text = dedup.join(' ');
    const post = text.match(/\b(\d{3})\s?(\d{2})\b/);
    const postnr = post ? `${post[1]} ${post[2]}` : '';
    if (post) {
      text = text.replace(post[0], ' ').replace(/\s+/g, ' ').trim();
    }
    let street = '';
    const suffix = 'vägen|gatan|gränden|gränd|allén|allé|backen|backe|leden|torget|torg|planen|plan|stigen|stig|väg|gata';
    const streetRe = new RegExp('((?:[A-ZÅÄÖa-zåäö][\\wåäö.\'’-]*\\s+)*)([A-ZÅÄÖa-zåäö][\\wåäö.\'’-]*(?:' + suffix + '))\\s+(\\d+)(?:\\s*[-–—]\\s*(\\d+))?\\s*(\\p{L})?(?!\\p{L})', 'giu');
    const found = [...text.matchAll(streetRe)].pop();
    if (found && found.index !== undefined) {
      const leading = (found[1] || '').trim().split(/\s+/).filter(Boolean);
      const core = found[2] || '';
      const house = `${found[3] || ''}${found[4] ? `-${found[4]}` : ''}${found[5] || ''}`;
      const rest = `${text.slice(0, found.index)} ${text.slice(found.index + found[0].length)}`.replace(/\s+/g, ' ').trim();
      const restKeys = new Set(rest.split(/\s+/).filter(Boolean).map((word) => word.toLowerCase()));
      const municipalities = new Set(['huvudkontor', 'stockholm', 'botkyrka', 'huddinge', 'haninge', 'nacka', 'värmdö', 'österåker', 'täby', 'danderyd', 'sollentuna', 'sigtuna', 'salem', 'södertälje', 'filial', 'burlöv']);
      const isPlace = (word) => {
        const key = word.toLowerCase();
        const tail = key.split('-').pop();
        return municipalities.has(key) || restKeys.has(key) || (tail && tail !== key && (restKeys.has(tail) || municipalities.has(tail)));
      };
      const generic = /^(?:by|strand)(?:väg|vägen|gata|gatan)$/i.test(core);
      const kept = [];
      let immediate = true;
      for (let i = leading.length - 1; i >= 0; i -= 1) {
        const word = leading[i];
        const left = i > 0 ? leading[i - 1] : '';
        if (isPlace(word)) {
          break;
        }
        if (immediate && !generic && left && isPlace(left)) {
          break;
        }
        kept.unshift(word);
        immediate = false;
      }
      street = [...kept, core, house].filter(Boolean).join(' ');
      text = rest;
    } else {
      const loose = text.match(/([A-ZÅÄÖa-zåäö][\wåäö.-]+\s+\d+(?:\s*[-–—]\s*\d+)?[A-Za-z]?)/);
      if (loose) {
        street = loose[1].replace(/(\d+)\s*[-–—]\s*(\d+)/, '$1-$2').replace(/(\d+)\s+([A-Za-z])\b/, '$1$2');
        text = text.replace(loose[1], ' ').replace(/\s+/g, ' ').trim();
      }
    }
    text = text.replace(/[,\s]+/g, ' ').trim();
    const city = [...new Set(text.split(' ').filter(Boolean).map((w) => w))].filter((word, index, arr) => (
      arr.findIndex((other) => other.toLowerCase() === word.toLowerCase()) === index
    )).join(' ');
    return [titleCaseSv(street), [postnr, titleCaseSv(city)].filter(Boolean).join(' ')].filter(Boolean).join(', ');
  }
  function looksLikeRawDump(text) {
    const t = String(text).replace(/\s+/g, ' ').trim();
    if (!t || t.length > 180) {
      return false;
    }
    const tokens = t.split(' ');
    const hasDupCity = tokens.length >= 3 && tokens[0].toLowerCase() === tokens[1].toLowerCase();
    const hasStreet = /(vägen|gatan|väg|gränd|torg|plan|stig|allén|allé|backe|leden)\s+\d/i.test(t);
    const gluedPost = /\b\d{5}\b/.test(t);
    return hasStreet && (hasDupCity || gluedPost || /^[A-ZÅÄÖ]{3,}/.test(t));
  }
  function isSearchWireField(input) {
    if (!(input instanceof HTMLInputElement)) {
      return true;
    }
    if (input.type === 'hidden' || input.hidden || input.hasAttribute('hidden')) {
      return true;
    }
    const name = `${input.name || ''} ${input.id || ''}`.toLowerCase();
    if (/(\bid\b|uuid|objekt|fastighet|designation|beteckning|lmv|token|key|ref)/.test(name)) {
      return true;
    }
    return false;
  }
  function visibleSearchInput() {
    const wrap = root.querySelector('.address-wrapper');
    if (!wrap) {
      return null;
    }
    return [...wrap.querySelectorAll('input')].find((input) => {
      if (isSearchWireField(input)) {
        return false;
      }
      if (input.type && input.type !== 'text' && input.type !== 'search') {
        return false;
      }
      const css = window.getComputedStyle(input);
      if (css.display === 'none' || css.visibility === 'hidden') {
        return false;
      }
      return true;
    }) || null;
  }
  function tidySearchInputs() {
    // Keep the query as typed. Rewriting to "Exempelvägen 38, 111 11 Testköping"
    // makes Lantmäteriet return not_found.
  }
  function rotSuggestList() {
    let list = root.querySelector('#rot-suggest, ul.rot-suggest');
    if (list instanceof HTMLElement) {
      return list;
    }
    const wrap = root.querySelector('.address-wrapper');
    if (!wrap) {
      return null;
    }
    list = document.createElement('ul');
    list.id = 'rot-suggest';
    list.className = 'rot-suggest';
    list.hidden = true;
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', 'Adresser');
    wrap.appendChild(list);
    return list;
  }
  function clearRawLookup() {
    const rawField = root.querySelector('#search-form [name="q_raw"]');
    if (rawField instanceof HTMLInputElement) {
      rawField.value = '';
    }
    const idField = root.querySelector('#search-form [name="q_id"]');
    if (idField instanceof HTMLInputElement) {
      idField.value = '';
    }
  }
  function hideSuggestions() {
    const list = rotSuggestList();
    if (!list) {
      return;
    }
    list.innerHTML = '';
    list.hidden = true;
  }
  function showSuggestions(items) {
    const list = rotSuggestList();
    if (!list) {
      return;
    }
    list.innerHTML = '';
    if (!items.length) {
      list.hidden = true;
      return;
    }
    items.forEach((item) => {
      const li = document.createElement('li');
      li.setAttribute('role', 'option');
      li.dataset.rawAddress = item.raw || '';
      li.dataset.tidyAddress = item.label || '';
      li.dataset.lmId = item.id || '';
      li.textContent = item.label || item.raw || '';
      list.appendChild(li);
    });
    list.hidden = false;
    placeSuggestList(list);
  }
  let suggestTimer = 0;
  let suggestGen = 0;
  function requestSuggestions(q) {
    const query = String(q || '').replace(/,/g, ' ').replace(/\s+/g, ' ').trim();
    window.clearTimeout(suggestTimer);
    if (query.length < 3) {
      hideSuggestions();
      setSearching(false);
      return;
    }
    suggestTimer = window.setTimeout(() => {
      const gen = ++suggestGen;
      const form = root.querySelector('#search-form');
      const action = form instanceof HTMLFormElement ? (form.getAttribute('action') || window.location.pathname) : window.location.pathname;
      const url = new URL(action, window.location.origin);
      url.searchParams.set('intent', 'suggest');
      url.searchParams.set('q', query);
      const coInput = form instanceof HTMLFormElement ? form.querySelector('[name="co"]') : null;
      const co = coInput instanceof HTMLInputElement ? coInput.value : '';
      if (co) {
        url.searchParams.set('co', co);
      }
      const kommun = co === 'branch' ? 'Filial' : (co === 'hq' ? 'Huvudkontor' : '');
      if (kommun) {
        url.searchParams.set('kommun', kommun);
      }
      setSearching(true);
      fetch(url.toString(), {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      }).then((res) => {
        if (!res.ok) {
          throw new Error('suggest');
        }
        return res.json();
      }).then((data) => {
        if (gen !== suggestGen) {
          return;
        }
        setSearching(false);
        showSuggestions(Array.isArray(data.suggestions) ? data.suggestions : []);
      }).catch(() => {
        if (gen === suggestGen) {
          setSearching(false);
        }
      });
    }, 220);
  }
  function suggestRowHasNumber(text) {
    let line = String(text || '').replace(/[,;]/g, ' ').replace(/\s+/g, ' ').trim();
    line = line.replace(/\b\d{3}\s?\d{2}\b/g, ' ').replace(/\s+/g, ' ').trim();
    if (!line) {
      return false;
    }
    const tokens = line.split(' ');
    let numAt = -1;
    for (let i = 0; i < tokens.length; i += 1) {
      if (/\d/.test(tokens[i])) {
        numAt = i;
        break;
      }
    }
    if (numAt < 0) {
      return false;
    }
    let end = numAt;
    const next = tokens[numAt + 1] || '';
    if (/^\p{L}$/u.test(next)) {
      end = numAt + 1;
    }
    const street = tokens.slice(0, end + 1).join(' ');
    return /^(.*?)(\d+)(?:\s*[-–—]\s*\d+)?\s*(\p{L})?$/u.test(street);
  }
  function applyPickedAddress(item) {
    const raw = String(item.dataset.rawAddress || '').trim();
    const tidy = (item.dataset.tidyAddress || formatMatchedAddress(item.textContent) || item.textContent.replace(/\s+/g, ' ').trim());
    if (!raw && !tidy) {
      return;
    }
    const picked = tidy || raw;
    if (!suggestRowHasNumber(picked) && !suggestRowHasNumber(raw)) {
      const input = visibleSearchInput();
      if (input) {
        input.value = picked;
      }
      clearRawLookup();
      hideSuggestions();
      requestSuggestions(picked);
      return;
    }
    const input = visibleSearchInput();
    const rawField = root.querySelector('#search-form [name="q_raw"]');
    if (rawField instanceof HTMLInputElement && raw) {
      rawField.value = raw;
    }
    const idField = root.querySelector('#search-form [name="q_id"]');
    if (idField instanceof HTMLInputElement) {
      idField.value = String(item.dataset.lmId || '').trim();
    }
    if (input && picked) {
      input.value = picked;
    }
    hideSuggestions();
    const form = root.querySelector('#search-form');
    if (form instanceof HTMLFormElement && suggestRowHasNumber(picked)) {
      window.setTimeout(() => form.requestSubmit(), 0);
    }
  }
  function tidyMatchedAddresses(scope) {
    const area = scope || root;
    area.querySelectorAll('p, div, span, li, dd, td, strong, small, label').forEach((el) => {
      if (el.childElementCount) {
        return;
      }
      const raw = el.textContent.trim();
      if (!/^Matchad\s+adress:/i.test(raw)) {
        return;
      }
      const next = formatMatchedAddress(raw);
      if (next) {
        el.textContent = next;
      }
    });
    const walk = document.createTreeWalker(area, NodeFilter.SHOW_TEXT);
    const nodes = [];
    let node = walk.nextNode();
    while (node) {
      if (/Matchad\s+adress:/i.test(node.textContent)) {
        nodes.push(node);
      }
      node = walk.nextNode();
    }
    nodes.forEach((textNode) => {
      const next = formatMatchedAddress(textNode.textContent);
      if (next) {
        textNode.textContent = textNode.textContent.replace(/Matchad\s+adress:\s*.*/i, next);
      }
    });
  }
  function looksLikeRawSuggestion(text) {
    const t = String(text).replace(/\s+/g, ' ').trim();
    if (!t || t.length > 160 || t.includes(',') || /^Matchad\s+adress:/i.test(t)) {
      return false;
    }
    const tokens = t.split(' ');
    const hasDupCity = tokens.length >= 3 && tokens[0].toLowerCase() === tokens[1].toLowerCase();
    const hasStreet = /(vägen|gatan|väg|gränd|torg|plan|stig|allén|allé|backe|leden)\s+\d/i.test(t);
    return hasDupCity && hasStreet;
  }
  function isSuggestionHost(el) {
    if (!(el instanceof HTMLElement) || el.closest('.response-card, .tabs, .chrome')) {
      return false;
    }
    const id = (el.id || '').toLowerCase();
    const cls = String(el.className || '').toLowerCase();
    const role = (el.getAttribute('role') || '').toLowerCase();
    if (role === 'listbox' || role === 'menu') {
      return true;
    }
    return /auto.?complete|suggest|typeahead|address.?list|search.?list|ui-menu|pac-container/.test(`${id} ${cls}`);
  }
  function setSuggestionLabel(el, next) {
    if (el.childElementCount === 0) {
      el.textContent = next;
      return;
    }
    const hidden = [...el.querySelectorAll('input[type="hidden"]')];
    el.textContent = next;
    hidden.forEach((input) => el.appendChild(input));
  }
  function tidySuggestionItem(el, inHost) {
    if (!(el instanceof HTMLElement) || el.closest('.response-card, .tabs, .chrome')) {
      return;
    }
    const raw = el.textContent.replace(/\s+/g, ' ').trim();
    if (inHost) {
      if (!looksLikeRawSuggestion(raw) && !/(vägen|gatan|väg|gränd|torg|plan|stig|allén|allé|backe|leden)\s+\d/i.test(raw)) {
        return;
      }
      if (raw.includes(',') && !looksLikeRawSuggestion(raw)) {
        return;
      }
    } else if (!looksLikeRawSuggestion(raw)) {
      return;
    }
    const next = formatMatchedAddress(raw);
    if (!next || next === raw) {
      return;
    }
    if (!el.dataset.rawAddress) {
      el.dataset.rawAddress = raw;
    }
    el.dataset.tidyAddress = next;
    setSuggestionLabel(el, next);
  }
  function collectSuggestionHosts(scope) {
    const area = scope instanceof Element ? scope : document;
    const hosts = [];
    const seen = new Set();
    const add = (el) => {
      if (el instanceof HTMLElement && !seen.has(el) && isSuggestionHost(el)) {
        seen.add(el);
        hosts.push(el);
      }
    };
    area.querySelectorAll('ul, ol, div, nav, [role="listbox"], [role="menu"]').forEach(add);
    root.querySelectorAll('.address-wrapper').forEach((wrap) => {
      wrap.querySelectorAll('ul, ol, [role="listbox"]').forEach(add);
      let sib = wrap.nextElementSibling;
      for (let i = 0; i < 4 && sib; i += 1) {
        if (sib.classList.contains('response-card') || sib.classList.contains('loading-spinner')) {
          sib = sib.nextElementSibling;
          continue;
        }
        if (sib.matches('[role="listbox"], ul, ol') || isSuggestionHost(sib)) {
          seen.add(sib);
          hosts.push(sib);
        } else if (sib.matches('div') && sib.children.length && [...sib.children].every((child) => {
          const t = child.textContent.replace(/\s+/g, ' ').trim();
          return looksLikeRawSuggestion(t) || /(vägen|gatan|väg|gränd|torg|plan|stig|allén|allé|backe|leden)\s+\d/i.test(t);
        })) {
          seen.add(sib);
          hosts.push(sib);
        }
        sib = sib.nextElementSibling;
      }
    });
    return hosts;
  }
  function tidySuggestionRows(scope) {
    const hosts = collectSuggestionHosts(scope);
    hosts.forEach((host) => {
      const items = host.querySelectorAll('li, button, a, [role="option"], [role="menuitem"], .autocomplete-item, .suggestion, .ui-menu-item, .pac-item');
      if (items.length) {
        items.forEach((item) => tidySuggestionItem(item, true));
        return;
      }
      [...host.children].forEach((child) => tidySuggestionItem(child, true));
    });
    const scan = scope instanceof Element ? scope : root;
    scan.querySelectorAll('li, button, a, [role="option"], [role="menuitem"]').forEach((el) => {
      tidySuggestionItem(el, false);
    });
  }
  function isCopyControl(el) {
    if (!(el instanceof HTMLElement)) {
      return false;
    }
    if (el.classList.contains('copy-button') || el.classList.contains('copy-btn') || el.classList.contains('copy') || el.classList.contains('rot-copy')) {
      return true;
    }
    if (el.hasAttribute('data-copy') || el.hasAttribute('data-clipboard') || el.hasAttribute('data-clipboard-text')) {
      return true;
    }
    return /kopiera|\bcopy\b/i.test(controlLabel(el)) || !!el.querySelector('.glyphicon-copy, .glyphicon-duplicate, .glyphicon-clipboard, .fa-copy, .fa-clipboard');
  }
  function labelCopyControl(el) {
    el.classList.add('rot-copy');
    if (!el.querySelector('.rot-copy-ico')) {
      el.innerHTML = '<svg class="rot-copy-ico" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><rect x="5.2" y="5.2" width="8.3" height="8.3" rx="1.4" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10.6 5.2V3.6A1.4 1.4 0 0 0 9.2 2.2H3.6A1.4 1.4 0 0 0 2.2 3.6v5.6A1.4 1.4 0 0 0 3.6 10.6H5.2" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
    }
    el.setAttribute('aria-label', 'Kopiera');
    if (el.tagName === 'BUTTON' && !el.getAttribute('type')) {
      el.type = 'button';
    }
    syncCopyAttrs(el, copyTargetText(el));
  }
  function visibleCopyValue(btn) {
    const cell = btn.closest('td, dd, p, div, li') || btn.parentElement;
    if (!cell) {
      return '';
    }
    const field = cell.querySelector('.rot-field-value');
    if (field && field.textContent.trim()) {
      return field.textContent.replace(/\s+/g, ' ').trim();
    }
    const clone = cell.cloneNode(true);
    clone.querySelectorAll('button, a, [role="button"], .rot-copy, .copy-button, .copy-btn, .rot-field-label').forEach((node) => node.remove());
    let text = clone.textContent.replace(/\s+/g, ' ').trim();
    if (!text || /^(Namn|Personnummer|Adress|Mailadress|E-post|Telefonnummer|Telefon|Mobilnummer|Mobil):?$/i.test(text)) {
      const prev = cell.previousElementSibling;
      if (prev) {
        const prevClone = prev.cloneNode(true);
        prevClone.querySelectorAll('button, a, [role="button"], .rot-copy, .copy-button, .rot-field-label').forEach((node) => node.remove());
        text = prevClone.textContent.replace(/\s+/g, ' ').trim();
      }
    }
    return text.replace(/^(Namn|Personnummer|Adress|Mailadress|E-post|Telefonnummer|Telefon|Mobilnummer|Mobil):\s*/i, '').trim();
  }
  function copyTargetText(btn) {
    let text = visibleCopyValue(btn);
    if (!text) {
      text = (btn.getAttribute('data-copy') || btn.getAttribute('data-clipboard-text') || btn.getAttribute('data-clipboard') || '').trim();
      text = text.replace(/^(Namn|Personnummer|Adress|Mailadress|E-post|Telefonnummer|Telefon|Mobilnummer|Mobil):\s*/i, '').trim();
    }
    if (text && (needsAddressTidy(text) || looksLikeCardAddress(text))) {
      text = formatMatchedAddress(text) || text;
    }
    return text;
  }
  function syncCopyAttrs(btn, text) {
    if (!text) {
      return;
    }
    ['data-copy', 'data-clipboard', 'data-clipboard-text'].forEach((name) => {
      if (btn.hasAttribute(name)) {
        btn.setAttribute(name, text);
      }
    });
  }
  function fallbackCopy(text) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    ta.select();
    try {
      document.execCommand('copy');
    } catch {
      // Safari/old WebKit without clipboard API.
    }
    ta.remove();
  }
  function writeClipboard(text) {
    if (!text) {
      return;
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).catch(() => fallbackCopy(text));
      return;
    }
    fallbackCopy(text);
  }
  function markRole(el) {
    const label = el.textContent.replace(/\s+/g, ' ').trim();
    el.classList.add('rot-role');
    el.setAttribute('role', 'button');
    if (!el.getAttribute('data-role')) {
      el.setAttribute('data-role', label === 'Huvudsökande' ? 'huvudsokande' : 'medsokande');
    }
    if (el.tagName !== 'BUTTON' && !el.hasAttribute('tabindex')) {
      el.setAttribute('tabindex', '0');
    }
    const twoWay = !!el.closest('.rot-owner-pills');
    const selected = twoWay
      ? el.classList.contains('is-selected') || el.getAttribute('aria-pressed') === 'true'
      : (label === 'Huvudsökande' || el.classList.contains('active') || el.getAttribute('aria-pressed') === 'true');
    el.classList.toggle('is-selected', selected);
    el.setAttribute('aria-pressed', selected ? 'true' : 'false');
    if (el.parentElement && !el.closest('.rot-owner-pills')) {
      el.parentElement.classList.add('rot-owner-line');
    }
  }
  const ownerFieldMap = [
    { key: 'name', input: 'owner_name[]', label: 'Namn' },
    { key: 'pnr', input: 'owner_pnr[]', label: 'Personnummer' },
    { key: 'address', input: 'owner_address[]', label: 'Adress' },
    { key: 'andel', input: 'owner_andel[]', label: 'Andel' },
    { key: 'lagfart', input: 'owner_lagfart[]', label: 'Lagfart' },
  ];
  function ownerCards(fromEl) {
    const scope = fromEl.closest('.rot-order, form, .rot-app') || root;
    const named = [...scope.querySelectorAll('.rot-owner')];
    if (named.length) {
      return named;
    }
    return [...scope.querySelectorAll('.response-card')].filter((card) => card.querySelector('.rot-role, .owner-badge'));
  }
  function ownerValueEl(card, field) {
    const byData = card.querySelector('[data-field="' + field.key + '"]');
    if (byData) {
      return byData;
    }
    return [...card.querySelectorAll('.rot-field-row')].reduce((found, row) => {
      if (found) {
        return found;
      }
      const lbl = row.querySelector('.rot-field-label');
      if (!lbl || lbl.textContent.replace(/\s+/g, ' ').trim() !== field.label) {
        return null;
      }
      return row.querySelector('.rot-field-value');
    }, null);
  }
  function readOwnerCard(card) {
    const data = {};
    ownerFieldMap.forEach((field) => {
      const hidden = card.querySelector('input[name="' + field.input + '"]');
      const vis = ownerValueEl(card, field);
      data[field.key] = hidden ? String(hidden.value || '') : (vis ? String(vis.textContent || '') : '');
    });
    return data;
  }
  function writeOwnerCard(card, data) {
    ownerFieldMap.forEach((field) => {
      const value = data[field.key] || '';
      const hidden = card.querySelector('input[name="' + field.input + '"]');
      if (hidden) {
        hidden.value = value;
      }
      const vis = ownerValueEl(card, field);
      if (vis) {
        vis.textContent = value;
      }
      const row = vis ? vis.closest('.rot-field-row') : null;
      if (row && (field.key === 'andel' || field.key === 'lagfart')) {
        if (value) {
          row.removeAttribute('hidden');
        } else {
          row.setAttribute('hidden', '');
        }
      }
    });
  }
  function paintOwnerRole(card, isHuvud) {
    const pills = [...card.querySelectorAll('.rot-role, .owner-badge')];
    if (!pills.length) {
      return;
    }
    if (pills.length === 1) {
      const pill = pills[0];
      pill.textContent = isHuvud ? 'Huvudsökande' : 'Medsökande';
      pill.setAttribute('data-role', isHuvud ? 'huvudsokande' : 'medsokande');
      pill.classList.toggle('is-selected', isHuvud);
      pill.setAttribute('aria-pressed', isHuvud ? 'true' : 'false');
      return;
    }
    pills.forEach((pill) => {
      const huvud = pill.getAttribute('data-role') === 'huvudsokande'
        || pill.textContent.replace(/\s+/g, ' ').trim() === 'Huvudsökande';
      const selected = isHuvud ? huvud : !huvud;
      pill.classList.toggle('is-selected', selected);
      pill.setAttribute('aria-pressed', selected ? 'true' : 'false');
    });
  }
  function writeOwnerRole(card, isHuvud) {
    const hidden = card.querySelector('input[name="owner_role[]"]');
    if (hidden) {
      hidden.value = isHuvud ? 'huvudsokande' : 'medsokande';
    }
  }
  function applyHuvudCard(huvudCard) {
    const cards = ownerCards(huvudCard);
    cards.forEach((card) => {
      const isHuvud = card === huvudCard;
      paintOwnerRole(card, isHuvud);
      writeOwnerRole(card, isHuvud);
    });
  }
  function selectRole(el) {
    const cards = ownerCards(el);
    const card = el.closest('.rot-owner, .response-card');
    if (!card || !cards.length) {
      return;
    }
    const role = (el.getAttribute('data-role') || el.textContent || '').replace(/\s+/g, ' ').trim();
    const wantsHuvud = role === 'huvudsokande' || role === 'Huvudsökande';
    let huvudCard = card;
    if (!wantsHuvud) {
      if (cards.length < 2) {
        applyHuvudCard(card);
        return;
      }
      huvudCard = cards.find((item) => item !== card) || cards[0];
    }
    applyHuvudCard(huvudCard);
  }
  function syncOwnerRoles(scope) {
    const cards = ownerCards(scope);
    if (!cards.length) {
      return;
    }
    const huvudCard = cards.find((card) => {
      const pill = card.querySelector('.rot-role[data-role="huvudsokande"], .owner-badge[data-role="huvudsokande"]');
      return !!(pill && (pill.classList.contains('is-selected') || pill.getAttribute('aria-pressed') === 'true'));
    }) || cards[0];
    applyHuvudCard(huvudCard);
  }
  function markImportActions(area) {
    const buttons = [...area.querySelectorAll('button, a, [role="button"]')].filter((el) => /importera/i.test(controlLabel(el)));
    buttons.forEach((el) => {
      el.classList.add('rot-action');
      const secondary = /filial|branch/i.test(controlLabel(el));
      el.classList.toggle('is-secondary', secondary);
    });
    const groups = [];
    buttons.forEach((btn) => {
      const lastGroup = groups[groups.length - 1];
      const prev = lastGroup ? lastGroup[lastGroup.length - 1] : null;
      if (prev && prev.parentElement === btn.parentElement && (prev.nextElementSibling === btn || prev.parentElement.classList.contains('rot-import-row'))) {
        lastGroup.push(btn);
      } else {
        groups.push([btn]);
      }
    });
    groups.forEach((group) => {
      if (!group.length || group[0].parentElement.classList.contains('rot-import-row')) {
        return;
      }
      const wrap = document.createElement('div');
      wrap.className = 'rot-import-row';
      group[0].parentElement.insertBefore(wrap, group[0]);
      group.forEach((btn) => wrap.appendChild(btn));
    });
  }
  function placeSuggestList(host) {
    if (!(host instanceof HTMLElement) || host.closest('.response-card, .tabs, .chrome')) {
      return;
    }
    host.classList.add('rot-suggest');
    const wrap = root.querySelector('.address-wrapper');
    const inside = !!(wrap && (host.parentElement === wrap || wrap.contains(host)));
    host.style.listStyle = 'none';
    host.style.float = 'none';
    host.style.display = 'block';
    host.style.width = '100%';
    host.style.maxWidth = '100%';
    host.style.left = '0';
    host.style.right = '0';
    if (inside) {
      host.style.position = 'absolute';
      host.style.top = 'calc(100% + 4px)';
    } else {
      host.style.position = 'relative';
      host.style.top = 'auto';
    }
  }
  const FIELD_LABEL = /^(Namn|Personnummer|Adress|Mailadress|E-post|Telefonnummer|Telefon|Mobilnummer|Mobil)\s*:/i;
  function normalizeFieldLabel(name) {
    const key = name.replace(/:$/, '');
    const map = {
      namn: 'Namn',
      personnummer: 'Personnummer',
      adress: 'Adress',
      mailadress: 'Mailadress',
      'e-post': 'E-post',
      telefonnummer: 'Telefonnummer',
      telefon: 'Telefon',
      mobilnummer: 'Mobilnummer',
      mobil: 'Mobil',
    };
    return `${map[key.toLowerCase()] || key}:`;
  }
  function splitFieldRow(el) {
    if (!(el instanceof HTMLElement) || el.classList.contains('rot-field-row') || el.classList.contains('rot-field-label') || el.classList.contains('rot-field-value') || el.closest('.rot-field-label, .rot-field-value, .rot-copy, button, .rot-suggest, .address-wrapper')) {
      return;
    }
    if (el.querySelector('.rot-field-label, .rot-field-value')) {
      el.classList.add('rot-field-row');
      return;
    }
    const nodes = [...el.childNodes];
    const textNode = nodes.find((node) => node.nodeType === 3 && FIELD_LABEL.test(node.textContent.trim()));
    if (!textNode) {
      return;
    }
    const match = textNode.textContent.match(/^\s*(Namn|Personnummer|Adress|Mailadress|E-post|Telefonnummer|Telefon|Mobilnummer|Mobil)\s*:\s*(.*)$/i);
    if (!match) {
      return;
    }
    const label = document.createElement('span');
    label.className = 'rot-field-label';
    label.textContent = normalizeFieldLabel(match[1]);
    const value = document.createElement('span');
    value.className = 'rot-field-value';
    let val = match[2].trim();
    if (!val) {
      return;
    }
    if (/^adress$/i.test(match[1])) {
      const next = formatMatchedAddress(val);
      if (next) {
        val = next;
      }
    }
    value.textContent = val;
    el.insertBefore(label, textNode);
    el.insertBefore(value, textNode);
    textNode.remove();
    el.classList.add('rot-field-row');
  }
  function looksLikeCardAddress(text) {
    const t = String(text).replace(/\s+/g, ' ').trim();
    return /(vägen|gatan|väg|gränd|torg|plan|stig|allén|allé|backe|leden)\s+\d/i.test(t) && /\d{3}\s?\d{2}/.test(t);
  }
  function needsAddressTidy(text) {
    const t = String(text).replace(/\s+/g, ' ').trim();
    if (!looksLikeCardAddress(t) && !/(vägen|gatan|väg|gränd|torg|plan|stig|allén|allé|backe|leden)/i.test(t)) {
      return false;
    }
    if (!looksLikeCardAddress(t) && !/\b\d{5}\b/.test(t)) {
      return false;
    }
    return /\b\d{5}\b/.test(t) || (/[A-ZÅÄÖ]{3,}/.test(t) && t === t.toUpperCase());
  }
  function formatAddressInText(raw) {
    const labeled = String(raw).match(/^(.*?\bAdress:\s*)(.+)$/i);
    if (labeled && needsAddressTidy(labeled[2])) {
      const next = formatMatchedAddress(labeled[2]);
      return next ? `${labeled[1]}${next}` : null;
    }
    if (!needsAddressTidy(raw)) {
      return null;
    }
    return formatMatchedAddress(raw) || null;
  }
  function tidyCardFields(scope) {
    const area = scope || root;
    area.querySelectorAll('.response-card').forEach((card) => {
      const walk = document.createTreeWalker(card, NodeFilter.SHOW_TEXT);
      const nodes = [];
      let node = walk.nextNode();
      while (node) {
        const parent = node.parentElement;
        if (parent && parent.closest('button, .rot-copy, .rot-suggest, .address-wrapper, .tabs, .chrome')) {
          node = walk.nextNode();
          continue;
        }
        if (needsAddressTidy(node.textContent)) {
          nodes.push(node);
        }
        node = walk.nextNode();
      }
      nodes.forEach((textNode) => {
        const next = formatAddressInText(textNode.textContent);
        if (next && next !== textNode.textContent) {
          textNode.textContent = next;
        }
      });
      card.querySelectorAll('p, div, dd, td, li').forEach((el) => {
        splitFieldRow(el);
      });
      card.querySelectorAll('dt, th, label, strong, .rot-field-label').forEach((el) => {
        if (FIELD_LABEL.test(`${el.textContent.trim()}:`) || /^(Namn|Personnummer|Adress|Mailadress|E-post|Telefonnummer|Telefon|Mobilnummer|Mobil):?$/i.test(el.textContent.trim())) {
          el.classList.add('rot-field-label');
        }
      });
    });
  }
  function ownText(el) {
    return [...el.childNodes]
      .filter((node) => node.nodeType === 3)
      .map((node) => node.textContent)
      .join(' ')
      .replace(/\s+/g, ' ')
      .trim();
  }
  function contactLabelText(text) {
    return String(text || '').replace(/\s+/g, ' ').replace(/:$/, '').trim();
  }
  function isMailLabel(text) {
    return /^(Mailadress|E-post|Epost|Email)$/i.test(contactLabelText(text));
  }
  function isMobileLabel(text) {
    return /^(Telefonnummer|Telefon|Mobilnummer|Mobil)$/i.test(contactLabelText(text));
  }
  function isContactLabel(text) {
    return isMailLabel(text) || isMobileLabel(text);
  }
  function fieldBits(input) {
    return `${input.name || ''} ${input.id || ''} ${input.placeholder || ''} ${input.getAttribute('aria-label') || ''}`.toLowerCase();
  }
  function escapeSel(value) {
    if (window.CSS && typeof CSS.escape === 'function') {
      return CSS.escape(value);
    }
    return String(value).replace(/([^a-zA-Z0-9_-])/g, '\\$1');
  }
  function labeledFor(input) {
    if (input.id) {
      const byFor = root.querySelector(`label[for="${escapeSel(input.id)}"]`);
      if (byFor) {
        return byFor.textContent.replace(/\s+/g, ' ').trim();
      }
    }
    const wrap = input.closest('label');
    if (wrap) {
      return wrap.textContent.replace(/\s+/g, ' ').trim();
    }
    const prev = input.previousElementSibling;
    if (prev && /^(LABEL|DT|TH|STRONG|SPAN)$/.test(prev.tagName)) {
      return prev.textContent.replace(/\s+/g, ' ').trim();
    }
    return '';
  }
  function isRotSearchField(input) {
    if (!(input instanceof HTMLInputElement) || isSearchWireField(input)) {
      return true;
    }
    if (input.closest('.address-wrapper, #search-form, .rot-suggest')) {
      return true;
    }
    return input === visibleSearchInput();
  }
  function isMailField(input) {
    if (!(input instanceof HTMLInputElement) || isRotSearchField(input)) {
      return false;
    }
    if (input.type === 'email' || /mail|e-?post|email/.test(fieldBits(input))) {
      return true;
    }
    return isMailLabel(labeledFor(input));
  }
  function isMobileField(input) {
    if (!(input instanceof HTMLInputElement) || isRotSearchField(input) || isMailField(input)) {
      return false;
    }
    if (input.type === 'tel' || input.dataset.rotMobile === '1') {
      return true;
    }
    if (/(mobil|telefon)/.test(fieldBits(input))) {
      return true;
    }
    return isMobileLabel(labeledFor(input));
  }
  function isContactField(input) {
    return isMailField(input) || isMobileField(input);
  }
  function normalizeMobile(raw) {
    const digits = String(raw).replace(/\D+/g, '');
    const idx = digits.indexOf('7');
    if (idx === -1) {
      return digits;
    }
    return `+46${digits.slice(idx)}`;
  }
  function applyMobileValue(input) {
    const next = normalizeMobile(input.value);
    if (input.value !== next) {
      input.value = next;
    }
  }
  function findContactLabel(input) {
    if (input.id) {
      const byFor = root.querySelector(`label[for="${escapeSel(input.id)}"]`);
      if (byFor) {
        return byFor;
      }
    }
    const wrap = input.closest('label');
    if (wrap && wrap !== input.parentElement) {
      return wrap;
    }
    const prev = input.previousElementSibling;
    if (prev && isContactLabel(prev.textContent) && !prev.querySelector('input')) {
      return prev;
    }
    return null;
  }
  function markContactRows(area) {
    area.querySelectorAll('.response-card input').forEach((input) => {
      if (!isContactField(input) || input.closest('.rot-contact-row')) {
        return;
      }
      input.style.maxWidth = '';
      input.style.width = '';
      const parent = input.parentElement;
      if (!parent || parent.classList.contains('rot-contact-row')) {
        return;
      }
      if (parent.matches('td, th')) {
        const cell = parent.previousElementSibling;
        if (cell && isContactLabel(cell.textContent)) {
          cell.classList.add('rot-field-label');
        }
        return;
      }
      const label = findContactLabel(input);
      const row = document.createElement('div');
      row.className = 'rot-contact-row';
      if (label && label.parentElement === parent) {
        parent.insertBefore(row, label);
        row.appendChild(label);
        row.appendChild(input);
      } else {
        parent.insertBefore(row, input);
        if (label && !row.contains(label) && !label.contains(input)) {
          row.appendChild(label);
        }
        row.appendChild(input);
      }
      if (label) {
        label.classList.add('rot-field-label');
      }
    });
  }
  function hideValfriBoxes(area) {
    const doomed = new Set();
    const mark = (el) => {
      if (!(el instanceof HTMLElement)) {
        return;
      }
      if (el.matches('#search-form, form, .response-card, .rot-app, .main, .address-wrapper, body, html')) {
        return;
      }
      doomed.add(el);
    };
    area.querySelectorAll('#optional-check, input[name="optional-check"], input[id="optional-check"]').forEach((input) => {
      const label = input.id ? area.querySelector(`label[for="${escapeSel(input.id)}"]`) : null;
      mark(input);
      if (label) {
        mark(label);
      }
      const wrap = input.closest('label');
      if (wrap) {
        mark(wrap);
      }
      const parent = input.parentElement;
      if (parent) {
        const parentText = parent.textContent.replace(/\s+/g, ' ').trim();
        if (parent.childElementCount <= 4 && parentText.length <= 80 && /valfri/i.test(parentText)) {
          mark(parent);
        }
      }
    });
    area.querySelectorAll('label, p, div, span, small, legend, strong, li').forEach((el) => {
      if (el.closest('.address-wrapper, .rot-suggest, .chrome, .tabs, .rot-contact-row')) {
        return;
      }
      const text = (ownText(el) || el.textContent.replace(/\s+/g, ' ').trim());
      if (!text || text.length > 64 || !/valfri/i.test(text) || !/(telefon|mail)/i.test(text)) {
        return;
      }
      mark(el);
      const parent = el.parentElement;
      if (parent) {
        const parentText = parent.textContent.replace(/\s+/g, ' ').trim();
        if (parent.childElementCount <= 4 && parentText.length <= 80 && /valfri/i.test(parentText)) {
          mark(parent);
        }
      }
    });
    doomed.forEach((el) => {
      el.querySelectorAll('input, select, textarea').forEach((field) => {
        field.required = false;
        field.removeAttribute('required');
        field.removeAttribute('aria-required');
      });
      el.remove();
    });
  }
  function isContactRequiredAlert(msg) {
    const text = String(msg || '');
    if (/valfri/i.test(text) && /(telefon|mail)/i.test(text)) {
      return true;
    }
    return /(telefon|mail|e-?post)/i.test(text) && /(ange|fyll|obligator|måste|required|saknas|behöver|krävs|minst en)/i.test(text);
  }
  function stripContactGateHandlers(area) {
    area.querySelectorAll('[onclick], [onsubmit]').forEach((el) => {
      ['onclick', 'onsubmit'].forEach((attr) => {
        const raw = el.getAttribute(attr);
        if (!raw || !/(telefon|mail|valfri|e-?post|phone|email)/i.test(raw)) {
          return;
        }
        el.setAttribute(attr, raw.replace(/if\s*\([^;]{0,240}?(telefon|mail|valfri|phone|email|e-?post)[^;]{0,240}?\)\s*\{[\s\S]*?\}/i, ''));
      });
    });
    area.querySelectorAll('form').forEach((form) => {
      form.noValidate = true;
    });
    area.querySelectorAll('input, select, textarea').forEach((field) => {
      if (!(field instanceof HTMLInputElement) && !(field instanceof HTMLSelectElement) && !(field instanceof HTMLTextAreaElement)) {
        return;
      }
      if (field instanceof HTMLInputElement && isRotSearchField(field)) {
        return;
      }
      if (field instanceof HTMLInputElement && !isContactField(field) && !/valfri/i.test(`${field.name || ''} ${field.id || ''}`)) {
        return;
      }
      field.required = false;
      field.removeAttribute('required');
      field.removeAttribute('aria-required');
    });
  }
  function wireMobileInputs(area) {
    area.querySelectorAll('input').forEach((input) => {
      if (!isMobileField(input)) {
        return;
      }
      if (input.type === 'tel') {
        input.type = 'text';
      }
      input.setAttribute('inputmode', 'text');
      input.removeAttribute('pattern');
      input.dataset.rotMobile = '1';
      applyMobileValue(input);
    });
  }
  if (!window.__flowRotAlertPatched) {
    window.__flowRotAlertPatched = true;
    const nativeAlert = window.alert;
    window.alert = function rotAlert(msg) {
      if (isContactRequiredAlert(msg)) {
        return undefined;
      }
      return nativeAlert.apply(this, arguments);
    };
  }
  let chromeLock = false;
  function isOurChromeNode(node) {
    return node.nodeType === 1 && (
      node.classList.contains('rot-field-label')
      || node.classList.contains('rot-field-value')
      || node.classList.contains('rot-field-row')
      || node.classList.contains('rot-contact-row')
      || node.classList.contains('rot-optional-box')
      || node.classList.contains('rot-import-row')
      || node.classList.contains('rot-copy')
      || node.classList.contains('rot-role')
      || node.classList.contains('rot-action')
    );
  }
  function markOrderChrome(scope) {
    if (chromeLock) {
      return;
    }
    chromeLock = true;
    try {
      const area = scope || root;
      area.querySelectorAll('button, a, [role="button"]').forEach((el) => {
        const label = controlLabel(el);
        if (/importera/i.test(label)) {
          el.classList.add('rot-action');
        }
        if (isDetailsToggle(el)) {
          el.classList.add('rot-details');
        }
        if (isCopyControl(el) || el.querySelector('.glyphicon-copy, .glyphicon-duplicate, .glyphicon-clipboard')) {
          labelCopyControl(el);
        }
      });
      area.querySelectorAll('span, small, em, strong, button, div, p, li, td, label, .owner-badge').forEach((el) => {
        const label = el.textContent.replace(/\s+/g, ' ').trim();
        if (label !== 'Huvudsökande' && label !== 'Medsökande' && !el.classList.contains('owner-badge')) {
          return;
        }
        if (el.childElementCount > 1) {
          return;
        }
        markRole(el);
      });
      markImportActions(area);
      tidyMatchedAddresses(area);
      tidyCardFields(area);
      hideValfriBoxes(area);
      stripContactGateHandlers(area);
      markContactRows(area);
      wireMobileInputs(area);
      tidySuggestionRows(area);
      collectSuggestionHosts(document).forEach(placeSuggestList);
    } finally {
      chromeLock = false;
    }
  }
  markOrderChrome();
  tidySuggestionRows(document);
  const startQ = visibleSearchInput();
  if (startQ && startQ.value.trim().length >= 3 && !root.querySelector('.response-card')) {
    requestSuggestions(startQ.value);
  }
  root.addEventListener('input', (event) => {
    const field = event.target;
    if (field instanceof HTMLInputElement && isMobileField(field)) {
      applyMobileValue(field);
    }
    if (field instanceof HTMLInputElement && field.name === 'q' && field.closest('#search-form .address-wrapper')) {
      clearRawLookup();
      requestSuggestions(field.value);
    }
    window.setTimeout(() => {
      tidySuggestionRows(document);
    }, 0);
  }, true);
  root.addEventListener('invalid', (event) => {
    const field = event.target;
    if (field instanceof HTMLInputElement && isContactField(field)) {
      event.preventDefault();
      event.stopPropagation();
    }
  }, true);
  root.addEventListener('submit', (event) => {
    const form = event.target;
    if (form instanceof HTMLFormElement && form.classList.contains('rot-order')) {
      syncOwnerRoles(form);
    }
    hideValfriBoxes(root);
    stripContactGateHandlers(root);
    setSearching(true);
  }, true);
  function onSuggestPick(event) {
    const suggestItem = event.target && event.target.closest && event.target.closest('.rot-suggest li, .rot-suggest [role="option"], .ui-menu-item, .autocomplete-item, [role="option"]');
    if (suggestItem && !suggestItem.closest('.response-card, .tabs, .chrome')) {
      applyPickedAddress(suggestItem);
    }
  }
  root.addEventListener('mousedown', onSuggestPick, true);
  root.addEventListener('mousedown', (event) => {
    const btn = event.target && event.target.closest && event.target.closest('button, a, [role="button"]');
    if (btn && (isCopyControl(btn) || btn.classList.contains('rot-copy'))) {
      syncCopyAttrs(btn, copyTargetText(btn));
    }
  }, true);
  root.addEventListener('click', (event) => {
    onSuggestPick(event);
    const roleEl = event.target && event.target.closest && event.target.closest('.rot-role, .owner-badge');
    if (roleEl && root.contains(roleEl)) {
      event.preventDefault();
      event.stopPropagation();
      event.stopImmediatePropagation();
      selectRole(roleEl);
      return;
    }
    const btn = event.target && event.target.closest && event.target.closest('button, a, [role="button"], input[type="submit"]');
    if (!btn) {
      return;
    }
    if (/importera/i.test(controlLabel(btn))) {
      hideValfriBoxes(root);
      stripContactGateHandlers(root);
    }
    if (isCopyControl(btn) || btn.classList.contains('rot-copy')) {
      const text = copyTargetText(btn);
      syncCopyAttrs(btn, text);
      event.preventDefault();
      event.stopPropagation();
      event.stopImmediatePropagation();
      writeClipboard(text);
      return;
    }
    if (isDetailsToggle(btn)) {
      event.preventDefault();
      event.stopPropagation();
      event.stopImmediatePropagation();
      toggleDetails(btn);
      return;
    }
    if (isSearchControl(btn)) {
      setSearching(true);
    }
  }, true);
  const watch = new MutationObserver((records) => {
    if (chromeLock) {
      return;
    }
    if (root.classList.contains('is-searching') && root.querySelector('.response-card')) {
      setSearching(false);
    }
    const added = records.some((record) => [...record.addedNodes].some((node) => node.nodeType === 1 && !isOurChromeNode(node)));
    if (added) {
      closeDetailsOnLoad();
      markOrderChrome();
    }
  });
  watch.observe(root, { childList: true, subtree: true });
  const watchBody = new MutationObserver((records) => {
    const added = records.some((record) => [...record.addedNodes].some((node) => node.nodeType === 1));
    if (added) {
      tidySuggestionRows(document);
    }
  });
  watchBody.observe(document.body, { childList: true, subtree: true });
  }
  window.flowBootRot = flowBootRot;
  flowBootRot();
})();
