/* Del 4 av app.js (filuppdelning, KOM-124): Offert, elbilsladdare (data-js="offert-ev"). Fristående toppnivå-IIFE, laddas direkt efter app-sigen-kalkyl.js, i den här ordningen. */
(() => {
  function flowBootOffertEv() {
  const root = document.querySelector('[data-js="offert-ev"]');
  if (!root) {
    return;
  }
  if (root.dataset.flowBoot === '1') {
    return;
  }
  if (window.__flowOffertEvBound) {
    window.__flowShellFallback = true;
    return;
  }
  window.__flowOffertEvBound = true;
  root.dataset.flowBoot = '1';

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

  function formatKr(value) {
    return new Intl.NumberFormat('sv-SE', { maximumFractionDigits: 0 }).format(Math.round(value));
  }

  function formatHours(value) {
    return new Intl.NumberFormat('sv-SE', { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(value);
  }

  function formatHoursCell(value) {
    const n = Math.round(value * 100) / 100;
    let digits = 2;
    if (Math.abs(n - Math.round(n)) < 1e-9) {
      digits = 0;
    } else if (Math.abs((n * 10) - Math.round(n * 10)) < 1e-9) {
      digits = 1;
    }
    return new Intl.NumberFormat('sv-SE', { minimumFractionDigits: digits, maximumFractionDigits: digits }).format(n);
  }

  function hoursLine(low, high) {
    return `Estimerad tid låg ${formatHours(low)} h · hög ${formatHours(high)} h`;
  }

  function read() {
    return {
      c4: num(root.querySelector('[data-in="ev_c4"]'), 120),
      c5: num(root.querySelector('[data-in="ev_c5"]'), 120),
      c6: num(root.querySelector('[data-in="ev_c6"]'), 33),
      c7: num(root.querySelector('[data-in="ev_c7"]'), 66),
      c8: num(root.querySelector('[data-in="ev_c8"]'), 0),
      c9: num(root.querySelector('[data-in="ev_c9"]'), 1),
      c10: num(root.querySelector('[data-in="ev_c10"]'), 0),
      c11: num(root.querySelector('[data-in="ev_c11"]'), 0),
      c12: num(root.querySelector('[data-in="ev_c12"]'), 0),
      d4: num(root.querySelector('[data-in="ev_d4"]'), 80),
      d5: num(root.querySelector('[data-in="ev_d5"]'), 180),
      d6: num(root.querySelector('[data-in="ev_d6"]'), 580),
      d7: num(root.querySelector('[data-in="ev_d7"]'), 7800),
      d8: num(root.querySelector('[data-in="ev_d8"]'), 1000),
      d9: num(root.querySelector('[data-in="ev_d9"]'), 10000),
      hourly_extra: num(root.querySelector('[data-in="ev_hourly_extra"]'), 600),
      hour_low: num(root.querySelector('[data-in="ev_hour_low"]'), 750),
      hour_high: num(root.querySelector('[data-in="ev_hour_high"]'), 1000),
      mat_base: num(root.querySelector('[data-in="ev_mat_base"]'), 5000),
      mat_per_low: num(root.querySelector('[data-in="ev_mat_per_low"]'), 200),
      mat_per_high: num(root.querySelector('[data-in="ev_mat_per_high"]'), 500),
      c21: num(root.querySelector('[data-in="ev_c21"]'), 3),
      d21: num(root.querySelector('[data-in="ev_d21"]'), 5),
    };
  }

  function calc(input) {
    const c4 = input.c4;
    const c5 = input.c5;
    const c6 = input.c6;
    const c7 = input.c7;
    const c8 = input.c8;
    const c9 = input.c9;
    const c10 = input.c10;
    const c11 = input.c11;
    const c12 = input.c12;
    const d4 = input.d4;
    const d5 = input.d5;
    const d6 = input.d6;
    const d7 = input.d7;
    const d8 = input.d8;
    const d9 = input.d9;
    const hourlyExtra = input.hourly_extra;
    const hourLow = input.hour_low;
    const hourHigh = input.hour_high;
    const matBase = input.mat_base;
    const matPerLow = input.mat_per_low;
    const matPerHigh = input.mat_per_high;
    const c21 = input.c21;
    const d21 = input.d21;
    const e4 = c4 * d4;
    const e5 = c5 * d5;
    const e6 = c6 * d6;
    const e7 = c7 * d7;
    const e8 = c8 * d8;
    const e9 = c9 * d9;
    const e10 = c10;
    const e11 = c11 * hourlyExtra;
    const e12 = c12;
    const e13 = e4 + e5 + e6 + e7 + e8 + e9 + e10 + e11 + e12;
    const f13 = e13 * 1.25;
    const c16 = matBase + (c7 * matPerLow);
    const d16 = matBase + (c7 * matPerHigh);
    const e16 = c16;
    const f16 = d16;
    const c17 = 2 + ((c4 + c5) * 0.12);
    const d17 = 4 + ((c4 + c5) * 0.14);
    const e17 = c17 * hourLow;
    const f17 = d17 * hourHigh;
    const c18 = c6 * 1;
    const d18 = c6 * 2;
    const e18 = c18 * hourLow;
    const f18 = d18 * hourHigh;
    const c19 = c7 * 2;
    const d19 = c7 * 3;
    const e19 = c19 * hourLow;
    const f19 = d19 * hourHigh;
    const c20 = 4 + (c7 * 0.3);
    const d20 = 4 + (c7 * 0.65);
    const e20 = c20 * hourLow;
    const f20 = d20 * hourHigh;
    const e21 = c21 * hourLow;
    const f21 = d21 * hourHigh;
    const e23 = e16 + e17 + e18 + e19 + e20 + e21;
    const f23 = f16 + f17 + f18 + f19 + f20 + f21;
    const hours_low = c17 + c18 + c19 + c20 + c21;
    const hours_high = d17 + d18 + d19 + d20 + d21;
    const hours_sjalv = hours_low + c11;
    const hours_list = hours_high + c11;
    const hours_rek = ((hours_low + hours_high) / 2) + c11;
    const hardware_ex = e4 + e5 + e6 + e7 + e8 + e9 + e10 + e12;
    const hardware_inkl = hardware_ex * 1.25;
    // Övrigt elmaterial: lågt→självkostnad, högt→list, medel→rekommenderat (inkl moms).
    const mat_low_inkl = c16 * 1.25;
    const mat_high_inkl = d16 * 1.25;
    const mat_rek_inkl = (mat_low_inkl + mat_high_inkl) / 2;
    const labor_low = e23 - e16;
    const labor_high = f23 - f16;
    const labor_rek = (labor_low + labor_high) / 2;
    const rek_inkl = f13 + labor_rek + mat_rek_inkl;
    const sjalv_inkl = f13 + labor_low + mat_low_inkl;
    const list_inkl = f13 + labor_high + mat_high_inkl;
    const rek_ex = rek_inkl * 0.8;
    const sjalv_ex = sjalv_inkl * 0.8;
    const list_ex = list_inkl * 0.8;
    return {
      c16,
      d16,
      e16,
      f16,
      c17,
      d17,
      e17,
      f17,
      c18,
      d18,
      e18,
      f18,
      c19,
      d19,
      e19,
      f19,
      c20,
      d20,
      e20,
      f20,
      c21,
      d21,
      e21,
      f21,
      e13,
      f13,
      e23,
      f23,
      hours_low,
      hours_high,
      hours_rek,
      hours_sjalv,
      hours_list,
      hours: hoursLine(hours_sjalv, hours_list),
      hardware_ex,
      hardware_inkl,
      rek_inkl,
      sjalv_inkl,
      list_inkl,
      rek_ex,
      sjalv_ex,
      list_ex,
      labor_rek,
      inkop_sjalv: hardware_inkl + mat_low_inkl,
      inkop_rek: hardware_inkl + mat_rek_inkl,
      inkop_list: hardware_inkl + mat_high_inkl,
      // Vinst ex moms = (kundpris inkl − inköp inkl inkl övrigt) × 0,8
      vinst_rek: (rek_inkl - (hardware_inkl + mat_rek_inkl)) * 0.8,
      vinst_sjalv: (sjalv_inkl - (hardware_inkl + mat_low_inkl)) * 0.8,
      vinst_list: (list_inkl - (hardware_inkl + mat_high_inkl)) * 0.8,
    };
  }

  function paint() {
    const out = calc(read());
    root.querySelectorAll('[data-out]').forEach((el) => {
      const key = el.dataset.out;
      if (!key || !Object.prototype.hasOwnProperty.call(out, key)) {
        return;
      }
      if (el.dataset.fmt === 'h') {
        el.textContent = formatHoursCell(out[key]);
        return;
      }
      if (key === 'hours') {
        el.textContent = out.hours;
        return;
      }
      if (key.startsWith('hours_')) {
        el.textContent = formatHours(out[key]) + ' h';
        return;
      }
      el.textContent = formatKr(out[key]);
    });
  }

  root.querySelectorAll('input[data-in][type="text"]').forEach((el) => {
    el.addEventListener('blur', () => {
      const n = num(el, NaN);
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
  root.querySelectorAll('input[data-in][type="text"]').forEach((el) => {
    const n = num(el, NaN);
    if (Number.isFinite(n)) {
      el.value = formatKr(n);
    }
  });
  paint();
  }
  window.flowBootOffertEv = flowBootOffertEv;
  flowBootOffertEv();
})();
