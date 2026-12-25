/* Del 2 av app.js (filuppdelning, KOM-124): Gå till datum i veckoväljaren (Kalender). Fristående toppnivå-IIFE, laddas direkt efter app.js, i den här ordningen. */
(() => {
  /* Gå till datum i veckoväljaren. Tar «5 okt», «5 oktober 2027», «5/10» och ISO.
     Delegerat så att det fungerar efter byte av vecka och efter skalbyte. */
  const MONTHS = { jan: 1, feb: 2, mar: 3, apr: 4, maj: 5, jun: 6, jul: 7, aug: 8, sep: 9, okt: 10, nov: 11, dec: 12 };

  function parseDay(raw) {
    const text = String(raw || '').trim().toLowerCase();
    let y;
    let m;
    let d;
    let hit = text.match(/^(\d{4})-(\d{1,2})-(\d{1,2})$/);
    if (hit) {
      [y, m, d] = [Number(hit[1]), Number(hit[2]), Number(hit[3])];
    } else if ((hit = text.match(/^(\d{1,2})\s*([a-zåäö]{3})[a-zåäö]*\.?(?:\s+(\d{4}))?$/))) {
      d = Number(hit[1]);
      m = MONTHS[hit[2]];
      y = hit[3] ? Number(hit[3]) : 0;
    } else if ((hit = text.match(/^(\d{1,2})\/(\d{1,2})(?:\s+(\d{4}))?$/))) {
      d = Number(hit[1]);
      m = Number(hit[2]);
      y = hit[3] ? Number(hit[3]) : 0;
    }
    if (!m || !d) {
      return null;
    }
    const now = new Date();
    if (!y) {
      y = now.getFullYear();
      const guess = new Date(y, m - 1, d);
      if (guess < new Date(now.getFullYear(), now.getMonth() - 2, 1)) {
        y += 1;
      }
    }
    const dt = new Date(y, m - 1, d);
    if (dt.getFullYear() !== y || dt.getMonth() !== m - 1 || dt.getDate() !== d) {
      return null;
    }
    return dt;
  }

  function hrefForMonday(box, monday) {
    const base = new Date(`${box.dataset.base}T00:00:00`);
    const days = Math.round((monday - base) / 86400000);
    const w = Math.trunc(days / 7);
    const params = new URLSearchParams(window.location.search);
    params.set('p', 'bookings');
    if (w === 0) {
      params.delete('w');
    } else {
      params.set('w', String(w));
    }
    params.delete('monday');
    params.delete('id');
    if (box.dataset.who) {
      params.set('who', box.dataset.who);
    } else if (params.get('who') !== 'all') {
      params.delete('who');
    }
    if (box.dataset.job) {
      params.set('job', box.dataset.job);
    } else if (params.get('job') !== 'all') {
      params.delete('job');
    }
    params.delete('d');
    if (box.dataset.view === 'month') {
      params.set('view', 'month');
    } else {
      params.delete('view');
    }
    return `index.php?${params.toString()}`;
  }

  function hrefForDay(box, dt) {
    const params = new URLSearchParams(window.location.search);
    const pad = (n) => String(n).padStart(2, '0');
    params.set('p', 'bookings');
    params.set('view', 'day');
    params.set('d', `${dt.getFullYear()}-${pad(dt.getMonth() + 1)}-${pad(dt.getDate())}`);
    params.delete('w');
    params.delete('monday');
    params.delete('id');
    return `index.php?${params.toString()}`;
  }

  function jump(field) {
    const box = field.closest('.week-pick-box');
    const dt = box ? parseDay(field.value) : null;
    if (!dt) {
      return false;
    }
    let href;
    if (box.dataset.view === 'day') {
      href = hrefForDay(box, dt);
    } else {
      const n = dt.getDay() || 7;
      dt.setDate(dt.getDate() - (n - 1));
      dt.setHours(0, 0, 0, 0);
      href = hrefForMonday(box, dt);
    }
    const pick = field.closest('details');
    if (pick) {
      pick.open = false;
    }
    if (typeof window.flowCalSoftNav === 'function') {
      window.flowCalSoftNav(new URL(href, window.location.href).href, true);
    } else {
      window.location.href = href;
    }
    return true;
  }

  document.addEventListener('keydown', (event) => {
    const field = event.target && event.target.closest ? event.target.closest('.week-date') : null;
    if (field && event.key === 'Enter') {
      event.preventDefault();
      jump(field);
    }
  });
  document.addEventListener('change', (event) => {
    const field = event.target && event.target.closest ? event.target.closest('.week-date') : null;
    if (field && field.type === 'date') {
      jump(field);
    }
  });
  document.addEventListener('click', (event) => {
    document.querySelectorAll('details.week-pick[open]').forEach((pick) => {
      if (!pick.contains(event.target)) {
        pick.open = false;
      }
    });
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
      return;
    }
    document.querySelectorAll('details.week-pick[open]').forEach((pick) => {
      pick.open = false;
    });
  });
  document.addEventListener('input', (event) => {
    const field = event.target && event.target.closest ? event.target.closest('.week-date') : null;
    if (field && /^\d{4}-\d{2}-\d{2}$/.test(field.value.trim())) {
      jump(field);
    }
  });
})();
