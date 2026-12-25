/* Del 6 av app.js (filuppdelning, KOM-124): Kalender, konton (data-js="cal-accounts"). Fristående toppnivå-IIFE, laddas direkt efter app-offert-spara.js, i den här ordningen. */
(function () {
  function flowBootCalAccounts() {
  const root = document.querySelector('[data-js="cal-accounts"]');
  if (!root || root._flowBound) {
    return;
  }
  root._flowBound = true;
  root.addEventListener('toggle', (event) => {
    const target = event.target;
    if (!(target instanceof HTMLDetailsElement) || !target.classList.contains('cal-accounts-person') || !target.open) {
      return;
    }
    root.querySelectorAll('.cal-accounts-person').forEach((el) => {
      if (el !== target) {
        el.open = false;
      }
    });
  }, true);
  }
  window.flowBootCalAccounts = flowBootCalAccounts;
  flowBootCalAccounts();
})();
