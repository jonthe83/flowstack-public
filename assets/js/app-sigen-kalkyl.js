/* Del 3 av app.js (filuppdelning, KOM-124): Sigen-kalkylen (kW-nyckel och val). Fristående toppnivå-IIFE, laddas direkt efter app-datumvaljare.js, i den här ordningen. */
(() => {
  function sigenKwKey(raw) {
    const n = Number(String(raw || '').replace(/\s/g, '').replace(',', '.'));
    if (!Number.isFinite(n)) {
      return '';
    }
    return n.toFixed(1);
  }

  function applySigenPrices(input, catalog) {
    const type = String(input.sigen_typ || '').trim().toLowerCase();
    const row = catalog && catalog[type];
    if (!row || !row.sizes) {
      return input;
    }
    const kw = sigenKwKey(input.sigen_kw);
    const size = row.sizes[kw];
    if (!size) {
      return input;
    }
    const savedPrice = (key, fallback) => {
      if (key && Object.prototype.hasOwnProperty.call(input, key) && input[key] !== null && input[key] !== '') {
        const n = Number(input[key]);
        if (Number.isFinite(n)) {
          return n;
        }
      }
      return Number(fallback) || 0;
    };
    const next = Object.assign({}, input);
    const panels = input.b14;
    next.b3 = Math.max(0, Math.round(Number(input.b3) || 0));
    next.b15 = type === 'tp2' ? 1 : 0;
    next.c27 = savedPrice(row.battery && row.battery.priceKey, row.battery && row.battery.purchase);
    next.c4 = savedPrice(row.plate && row.plate.priceKey, row.plate && row.plate.purchase);
    next.sigen_surcharge = type === 'tp2' ? savedPrice(row.surchargeKey, row.surcharge) : 0;
    if (type === 'tp2') {
      next.tp2_unit = savedPrice(size.priceKey, size.purchase);
      if (!Number.isFinite(Number(next.not_tp2_unit))) {
        next.not_tp2_unit = 22700;
      }
    } else {
      next.not_tp2_unit = savedPrice(size.priceKey, size.purchase);
      if (!Number.isFinite(Number(next.tp2_unit))) {
        next.tp2_unit = 9580;
      }
    }
    next.b14 = panels;
    next.sigen_typ = type;
    next.sigen_kw = kw;
    return next;
  }

  function num(el, fallback) {
    if (!el) {
      return fallback;
    }
    const raw = String(el.value || '').replace(/\s/g, '').replace(',', '.');
    if (raw === '') {
      return fallback;
    }
    const n = Number(raw);
    return Number.isFinite(n) ? n : fallback;
  }

  function money(value) {
    return formatKr(value);
  }

  function formatKr(value) {
    return new Intl.NumberFormat('sv-SE', { maximumFractionDigits: 0 }).format(Math.round(value));
  }

  function percent(value) {
    return `${new Intl.NumberFormat('sv-SE', { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(value)} %`;
  }

  function neoKundpris(modules, kw, spec, laddbox) {
    if (!spec || typeof spec !== 'object' || !spec.kw || typeof spec.kw !== 'object') {
      return null;
    }
    const max = Number(spec.max_modules) > 0 ? Number(spec.max_modules) : 6;
    const n = Math.round(Number(modules) || 0);
    if (n <= 0) {
      return 0;
    }
    if (n > max) {
      return false;
    }
    const key = sigenKwKey(kw);
    const step = Object.prototype.hasOwnProperty.call(spec.kw, key) ? Number(spec.kw[key]) : 0;
    let extra = 0;
    if (n >= 2) {
      extra += Number(spec.module_2) || 0;
    }
    if (n >= 3) {
      extra += (n - 2) * (Number(spec.module_extra) || 0);
    }
    const box = laddbox ? (Number(spec.laddbox) || 0) : 0;
    const price = (Number(spec.base) || 0) + (Number(spec.inverter_replace) || 0) + extra + (Number.isFinite(step) ? step : 0) + box;
    return Number.isFinite(price) ? price : null;
  }

  // Rekommenderat batteripris för TP2/EC. Samma formel som
  // flow_offert_battery_recommended_price i src/offert.php:
  // g27 = ceil500(0,515 × 1,25 × (referensvinst NEO 8 kW + g27_cost)).
  // Returnerar null när NEO-referensen är blank (över 6 moduler).
  function recommendedBatteryPrice(input, b3, laddare, g27Cost) {
    if (Math.round(Number(b3) || 0) <= 0) {
      return 0;
    }
    const ref = {
      sigen_typ: 'neo',
      sigen_kw: '8.0',
      b3: b3,
      b14: 0,
      b15: 0,
      laddare: laddare,
      laddare_unit: input.laddare_unit,
      laddare_hours: input.laddare_hours,
      sigen_catalog: input.sigen_catalog,
      neo_ladder: input.neo_ladder,
    };
    const neo = calc(ref);
    if (neo.g27_blank) {
      return null;
    }
    if (!Number.isFinite(neo.g27_vinst) || !Number.isFinite(g27Cost)) {
      return NaN;
    }
    const raw = 0.515 * 1.25 * (neo.g27_vinst + g27Cost);
    return Math.ceil((raw / 500) - 1e-9) * 500;
  }

  function calc(input) {
    if (input.sigen_catalog) {
      input = applySigenPrices(input, input.sigen_catalog);
    }
    const b3 = input.b3;
    const b14 = input.b14;
    const b15 = input.b15 ? 1 : 0;
    const b16 = b15 === 1 ? 0 : 1;
    const laddare = input.laddare ? 1 : 0;
    let g27 = input.g27;
    let g27Blank = false;
    if (g27 === null || g27 === undefined || g27 === '') {
      if (String(input.sigen_typ || '') === 'neo') {
        const priced = neoKundpris(b3, input.sigen_kw, input.neo_ladder, laddare === 1);
        if (priced === false) {
          g27Blank = true;
          g27 = 0;
        } else {
          g27 = priced === null ? 70000 : priced;
        }
      } else if (String(input.sigen_typ || '') === 'tp2' || String(input.sigen_typ || '') === 'ec') {
        const rtp2 = Number.isFinite(input.tp2_unit) ? input.tp2_unit : 9580;
        const rnot = Number.isFinite(input.not_tp2_unit) ? input.not_tp2_unit : 22700;
        const runit = Number.isFinite(input.laddare_unit) ? input.laddare_unit : 6793;
        const rcost = (b15 ? rtp2 : rnot) + (input.c27 * b3) + input.c4 + (laddare * runit)
          + (Number.isFinite(input.sigen_surcharge) ? input.sigen_surcharge : 0);
        const rec = recommendedBatteryPrice(input, b3, laddare, rcost);
        if (rec === null) {
          g27Blank = true;
          g27 = 0;
        } else {
          // Saknad katalog eller okänd storlek (NaN): som före ändringen, 70 000.
          g27 = Number.isFinite(rec) ? rec : 70000;
        }
      } else {
        g27 = 70000;
      }
    }
    g27 = Number(g27);
    if (!Number.isFinite(g27)) {
      g27 = 70000;
    }
    const c4 = input.c4;
    const b5 = input.b5;
    const c13 = input.c13;
    const b17 = input.b17;
    const c27 = input.c27;
    const c28 = input.c28;
    const tp2 = Number.isFinite(input.tp2_unit) ? input.tp2_unit : 9580;
    const notTp2 = Number.isFinite(input.not_tp2_unit) ? input.not_tp2_unit : 22700;
    const laddareUnit = Number.isFinite(input.laddare_unit) ? input.laddare_unit : 6793;
    const laddareHours = Number.isFinite(input.laddare_hours) ? input.laddare_hours : 8;
    const hourly = input.hourly;
    const sigenSurcharge = Number.isFinite(input.sigen_surcharge) ? input.sigen_surcharge : 0;
    const sokande = Math.max(1, Math.round(input.sokande || 2));
    const gtCap = sokande * 50000;
    const laddareHw = laddare * laddareUnit;
    const laddareLabor = laddare * laddareHours * hourly;
    const c3 = (b3 * c27) + 1543 + 1179;
    const c5 = b5 * hourly;
    const c6 = (c3 + c4 + c5) * 1.25;
    const cL = (laddareHw + laddareLabor) * 1.25;
    const c14 = b14 * c28;
    const c15 = b15 * tp2;
    const c16 = b16 * notTp2;
    const c17 = b17 * hourly;
    const c18 = (c13 + c14 + c15 + c16 + c17) * 1.25;
    const al21 = (c13 + c3 + c14 + c4 + c15 + c16 + laddareHw) * 1.25;
    const profitBase = Number.isFinite(input.sol_profit_base) ? input.sol_profit_base : 54000;
    const profitPer = Number.isFinite(input.sol_profit_per_panel) ? input.sol_profit_per_panel : 500;
    const profitFrom = Number.isFinite(input.sol_profit_from) ? input.sol_profit_from : 10;
    const profitBox = Number.isFinite(input.sol_profit_laddbox) ? input.sol_profit_laddbox : 3000;
    const profitTp2 = Number.isFinite(input.sol_profit_tp2) ? input.sol_profit_tp2 : 1500;
    const solProfit = profitBase + profitPer * Math.max(0, b14 - profitFrom) + (laddare ? profitBox : 0) + (b15 ? profitTp2 : 0);
    const ratio = c18 > 0 ? (c6 + cL) / c18 : 0;
    const denom = 0.8545 + 0.515 * ratio;
    const gtFactor = 0.1455 + 0.485 * ratio;
    const uncapK = denom !== 0 ? gtFactor / denom : 0;
    const need = solProfit / 0.8 + al21;
    const uncapped = need / (1 + uncapK);
    const c24 = c18 > 0 ? (uncapped * uncapK <= gtCap ? uncapped : need - gtCap) : al21 + solProfit;
    const c23 = input.c23 === null || input.c23 === undefined ? c24 : input.c23;
    const al1 = c18;
    const al2 = c6 + cL;
    const al3 = c23;
    const batteryOnly = b14 <= 0 || al1 <= 0;
    let al5;
    let al11;
    if (al1 > 0) {
      al5 = al3 / (0.8545 + (0.515 * al2 / al1));
      al11 = (al2 * al5) / al1;
    } else {
      al5 = 0;
      al11 = g27;
    }
    const al6 = 0.03 * al5;
    const al7 = 0.97 * al5;
    const al8 = 0.1455 * al5;
    const al9 = 0.8545 * al5;
    const al12 = 0.03 * al11;
    const al13 = 0.97 * al11;
    const al14 = 0.485 * al11;
    const al15 = al11 - al14;
    const al17 = al8 + al14;
    const c9 = al11;
    let batteryList = al11;
    let chargerList = 0;
    if (al2 > 0) {
      batteryList = c6 * al11 / al2;
      chargerList = cL * al11 / al2;
    }
    const c10 = batteryList !== 0 ? (batteryList - c6) / batteryList : 0;
    const laddare_margin = chargerList !== 0 ? (chargerList - cL) / chargerList : 0;
    const c20 = al5;
    const c21 = c20 !== 0 ? (c20 - c18) / c20 : 0;
    const al18kr = al5 - c18;
    const h3 = 0.485 * c9;
    const h4 = 0.1455 * c20;
    const h5 = h3 + h4;
    const i5 = Math.min(h5, gtCap);
    const i6 = h5 - i5;
    let i10 = c9 * 0.97;
    let i11 = c20 * 0.97;
    const i19 = (c9 * 0.03) + (c20 * 0.03);
    let i12 = i19 + i6;
    const i16 = i5;
    let i18 = i10 + i12 + i11 - i16;
    let i17 = c23 - i18;
    let i13 = i17;
    if (i6 > 0 && (c9 + c20) > 0) {
      // Taket binder: samma fördelning som flow_offert_calc i src/offert.php.
      const iTotal = Math.round(c23 + i5);
      const iScale = iTotal / (c9 + c20);
      i10 = Math.round(c9 * 0.97 * iScale);
      i11 = Math.round(c20 * 0.97 * iScale);
      i12 = iTotal - i10 - i11;
      i18 = iTotal - i16;
      i17 = c23 - i18;
      i13 = i17;
    }
    const i14 = i10 + i11 + i12 - i16 + i13;
    const i15 = i10 + i11 + i12 + i13;
    const g21 = i15 - al21;
    const al20 = (i15 - al21) * 0.8;
    const h31 = g27 / 0.515;
    const h29Base = h31 * 0.03;
    const h28 = h31 - h29Base;
    const h30Theo = h28 * 0.5;
    const h30 = Math.min(h30Theo, gtCap);
    const h29 = h29Base + (h30Theo - h30);
    const h33 = g27;
    const g27_cost = (b15 ? tp2 : notTp2) + (c27 * b3) + c4 + laddareHw + sigenSurcharge;
    const g27_vinst = (h31 / 1.25) - g27_cost;
    const al20pct = i15 !== 0 ? (al20 / i15) * 100 : 0;
    let margins = `Marginal sol ${percent(c21 * 100)} · batteri ${percent(c10 * 100)}`;
    if (laddare) {
      margins += ` · laddbox ${percent(laddare_margin * 100)}`;
    }
    return {
      c6, c18, c23, c24, sol_profit: solProfit, al5, al6, al7, al8, al9, al11, al12, al13, al14, al15, al17, al18kr, al20, al20pct, al21, g21,
      h3, h4, h5, i5, i6, i10, i11, i12, i13, i14, i15, i16, h28, h29, h30, h31, h33, g27, g27_blank: g27Blank, g27_cost, g27_vinst,
      c10, c21, laddare_margin, margins, batteryOnly,
    };
  }

  if (typeof globalThis !== 'undefined') {
    globalThis.flowOffertLive = { calc, applySigenPrices };
  }

  function flowBootOffertDom() {
  // Shell byter ut orderkortet. Flaggan från förra sidan får inte lämna den nya
  // kalkylen obunden (då gör Paneler + ingenting och skalet laddar om i onödan).
  const root = document.querySelector('[data-js="offert"]:not([data-flow-boot="1"])');
  if (!root) {
    return;
  }
  window.__flowOffertBound = true;
  root.dataset.flowBoot = '1';

  const offered = root.querySelector('[data-in="c23"]');

  function sigenCatalog() {
    const box = root.querySelector('[data-sigen]');
    if (!box) {
      return null;
    }
    if (!Object.prototype.hasOwnProperty.call(box, '_flowCatalog')) {
      try {
        box._flowCatalog = JSON.parse(box.getAttribute('data-sigen') || '{}');
      } catch (err) {
        box._flowCatalog = {};
      }
    }
    return box._flowCatalog;
  }

  function neoLadder() {
    if (!Object.prototype.hasOwnProperty.call(root, '_flowNeoLadder')) {
      try {
        root._flowNeoLadder = JSON.parse(root.getAttribute('data-neo-kundpris') || '{}');
      } catch (err) {
        root._flowNeoLadder = {};
      }
    }
    return root._flowNeoLadder;
  }

  function read() {
    const tp2 = root.querySelector('[data-in="b15"]');
    const laddare = root.querySelector('[data-in="laddare"]');
    const typ = root.querySelector('input[name="sigen_typ"]:checked');
    const kw = root.querySelector('input[name="sigen_kw"]:not(:disabled):checked');
    const g27el = root.querySelector('[data-in="g27"]');
    let b15 = 0;
    if (tp2) {
      b15 = tp2.type === 'checkbox' ? (tp2.checked ? 1 : 0) : (Number(tp2.value) ? 1 : 0);
    }
    const values = {
      b3: num(root.querySelector('[data-in="b3"]'), 2),
      b14: num(root.querySelector('[data-in="b14"]'), 12),
      b15,
      laddare: laddare && laddare.checked ? 1 : 0,
      sigen_typ: typ ? typ.value : '',
      sigen_kw: kw ? kw.value : '',
      sigen_catalog: sigenCatalog(),
      c23: offered && offered.dataset.auto === '1' ? null : num(offered, null),
      g27: g27el && g27el.dataset.auto === '1' ? null : num(g27el, 70000),
      neo_ladder: neoLadder(),
      c4: num(root.querySelector('[data-in="c4"]'), 3000),
      b5: num(root.querySelector('[data-in="b5"]'), 24),
      c13: num(root.querySelector('[data-in="c13"]'), 2000),
      b17: num(root.querySelector('[data-in="b17"]'), 16),
      c27: num(root.querySelector('[data-in="c27"]'), 26362),
      c28: num(root.querySelector('[data-in="c28"]'), 1558),
      tp2_unit: num(root.querySelector('[data-in="tp2_unit"]'), 9580),
      not_tp2_unit: num(root.querySelector('[data-in="not_tp2_unit"]'), 22700),
      laddare_unit: num(root.querySelector('[data-in="laddare_unit"]'), 6793),
      laddare_hours: num(root.querySelector('[data-in="laddare_hours"]'), 8),
      hourly: num(root.querySelector('[data-in="hourly"]'), 750),
      sokande: Math.max(1, Math.round(num(root.querySelector('[data-in="sokande"]'), 2))),
      sigen_surcharge: num(root.querySelector('[data-in="sigen_surcharge"]'), 0),
      sol_profit_base: num(root.querySelector('[data-in="sol_profit_base"]'), 54000),
      sol_profit_per_panel: num(root.querySelector('[data-in="sol_profit_per_panel"]'), 500),
      sol_profit_from: num(root.querySelector('[data-in="sol_profit_from"]'), 10),
      sol_profit_laddbox: num(root.querySelector('[data-in="sol_profit_laddbox"]'), 3000),
      sol_profit_tp2: num(root.querySelector('[data-in="sol_profit_tp2"]'), 1500),
    };
    root.querySelectorAll('[data-in^="sigen_"]').forEach((el) => {
      const key = el.dataset.in || '';
      if (!key || key === 'sigen_surcharge') {
        return;
      }
      values[key] = num(el, 0);
    });
    return values;
  }

  function writeNum(key, value) {
    const el = root.querySelector(`[data-in="${key}"]`);
    if (!el || document.activeElement === el) {
      return;
    }
    el.value = key === 'b15' ? String(value ? 1 : 0) : formatKr(value);
  }

  function sigenKwLabel(kw) {
    return String(kw).replace(/0+$/, '').replace(/\.$/, '') + ' kW';
  }

  function syncSigen() {
    const typ = root.querySelector('input[name="sigen_typ"]:checked');
    const type = typ ? typ.value : 'neo';
    const catalog = sigenCatalog() || {};
    const row = catalog[type] && catalog[type].sizes ? catalog[type].sizes : {};
    const keys = Object.keys(row);
    const wrap = root.querySelector('[data-sigen-sizes]');
    const group = wrap ? wrap.querySelector('.offert-seg') : null;
    const previous = root.querySelector('input[name="sigen_kw"]:checked');
    const previousKey = previous ? sigenKwKey(previous.value) : '';
    if (group) {
      group.replaceChildren();
      keys.forEach((kw) => {
        const label = document.createElement('label');
        label.className = 'offert-seg-opt';
        const input = document.createElement('input');
        input.type = 'radio';
        input.name = 'sigen_kw';
        input.value = kw;
        const text = document.createElement('span');
        text.textContent = sigenKwLabel(kw);
        label.append(input, text);
        group.appendChild(label);
      });
      const match = Array.from(group.querySelectorAll('input')).find((input) => sigenKwKey(input.value) === previousKey);
      const pick = match || group.querySelector('input');
      if (pick) {
        pick.checked = true;
      }
    }
    if (wrap) {
      wrap.hidden = keys.length < 2;
    }
    root.querySelectorAll('.offert-seg-opt').forEach((label) => {
      const input = label.querySelector('input');
      label.classList.toggle('is-on', !!(input && input.checked));
    });
    const b15 = root.querySelector('[data-in="b15"]');
    if (b15 && b15.type !== 'checkbox') {
      b15.value = type === 'tp2' ? '1' : '0';
    }
  }

  function paint() {
    let input = read();
    if (input.sigen_catalog && input.sigen_typ) {
      input = applySigenPrices(input, input.sigen_catalog);
      writeNum('c4', input.c4);
      writeNum('c27', input.c27);
      writeNum('tp2_unit', input.tp2_unit);
      writeNum('not_tp2_unit', input.not_tp2_unit);
      writeNum('sigen_surcharge', input.sigen_surcharge);
      writeNum('b15', input.b15);
    }
    const out = calc(input);
    root.querySelectorAll('[data-out]').forEach((el) => {
      const key = el.dataset.out;
      if (!key || !Object.prototype.hasOwnProperty.call(out, key)) {
        return;
      }
      if (key === 'margins' || key === 'al20pct') {
        el.textContent = key === 'margins' ? out.margins : percent(out[key]);
        return;
      }
      el.textContent = money(out[key]);
    });
    if (offered && offered.dataset.auto === '1' && document.activeElement !== offered) {
      offered.value = formatKr(out.c24);
    }
    const batteryPrice = root.querySelector('[data-in="g27"]');
    if (batteryPrice && batteryPrice.dataset.auto === '1' && document.activeElement !== batteryPrice) {
      batteryPrice.value = out.g27_blank ? '' : formatKr(out.g27);
      batteryPrice.dataset.blank = out.g27_blank ? '1' : '0';
    }
    const modulePlus = root.querySelector('[data-js="offert-step"][data-for="b3"][data-delta="1"]');
    if (modulePlus) {
      const typNow = root.querySelector('input[name="sigen_typ"]:checked');
      const modulesNow = Math.round(num(root.querySelector('[data-in="b3"]'), 0));
      modulePlus.disabled = !!(typNow && typNow.value === 'neo' && modulesNow >= 6);
    }
    syncOrderPris(out);
  }

  function syncOrderPris(out) {
    if (root.hidden) {
      return;
    }
    const form = root.closest('form');
    if (!form || !offered || offered.dataset.auto !== '1') {
      return;
    }
    const pris = form.querySelector('input[name="pris"]');
    if (!pris || document.activeElement === pris) {
      return;
    }
    pris.value = formatKr(out.c24);
  }

  function stepField(key, delta) {
    const el = root.querySelector(`[data-in="${key}"]`);
    if (!el) {
      return;
    }
    const fallback = key === 'sokande' ? 2 : 0;
    let n = Math.round(num(el, fallback));
    const before = n;
    n += delta;
    if (key === 'sokande') {
      n = Math.max(1, n);
    } else if (key === 'b3') {
      const typNow = root.querySelector('input[name="sigen_typ"]:checked');
      if (typNow && typNow.value === 'neo' && delta > 0 && n > 6) {
        n = before;
      }
      n = Math.max(0, n);
    } else {
      n = Math.max(0, n);
    }
    el.value = formatKr(n);
    paint();
  }

  root.addEventListener('click', (event) => {
    const btn = event.target.closest('[data-js="offert-step"]');
    if (!btn || !root.contains(btn) || btn.disabled) {
      return;
    }
    event.preventDefault();
    stepField(btn.dataset.for || '', Number(btn.dataset.delta) || 0);
  });
  if (offered) {
    offered.addEventListener('input', () => {
      offered.dataset.auto = offered.value.trim() === '' ? '1' : '0';
    });
  }
  const batteryPrice = root.querySelector('[data-in="g27"]');
  if (batteryPrice) {
    batteryPrice.addEventListener('input', () => {
      batteryPrice.dataset.auto = batteryPrice.value.trim() === '' ? '1' : '0';
    });
  }
  const orderForm = root.closest('form');
  const orderPris = orderForm ? orderForm.querySelector('input[name="pris"]') : null;
  if (orderPris && offered && orderPris !== offered) {
    orderPris.addEventListener('input', () => {
      offered.dataset.auto = orderPris.value.trim() === '' ? '1' : '0';
      if (offered.dataset.auto === '0') {
        offered.value = orderPris.value;
      }
      paint();
    });
    orderPris.addEventListener('blur', () => {
      if (orderPris.value.trim() === '') {
        offered.dataset.auto = '1';
        paint();
      }
    });
  }
  root.querySelectorAll('input[data-in][type="text"]').forEach((el) => {
    el.addEventListener('blur', () => {
      let n = num(el, NaN);
      if (el.dataset.in === 'sokande') {
        n = Math.max(1, Math.round(Number.isFinite(n) ? n : 2));
      }
      if (Number.isFinite(n)) {
        el.value = formatKr(n);
      }
    });
  });
  root.addEventListener('input', (event) => {
    if (event.target.matches('[data-in]')) {
      paint();
    }
  });
  root.addEventListener('change', (event) => {
    const target = event.target;
    if (!target.matches('[data-in], input[name="sigen_typ"], input[name="sigen_kw"]')) {
      return;
    }
    if (target.closest('.offert-check')) {
      const label = target.closest('.offert-check');
      if (label) {
        label.classList.toggle('is-on', target.checked);
      }
    }
    if (target.name === 'sigen_typ') {
      syncSigen();
    } else if (target.name === 'sigen_kw') {
      root.querySelectorAll('.offert-sigen-size .offert-seg-opt').forEach((label) => {
        const input = label.querySelector('input');
        label.classList.toggle('is-on', !!(input && input.checked));
      });
    }
    paint();
  });
  root.querySelectorAll('input[data-in][type="text"]').forEach((el) => {
    const n = num(el, NaN);
    if (Number.isFinite(n)) {
      el.value = formatKr(n);
    }
  });
  paint();
  }
  window.flowBootOffert = flowBootOffertDom;
  flowBootOffertDom();
})();
