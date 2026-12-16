(function () {
  'use strict';
  const header = document.getElementById('adam-header');
  const app = header?.closest('.adam-app');
  if (!app) return;

  const desktop = window.matchMedia('(min-width: 901px)');
  const updates = header.querySelector('#adam-update-dropdown');
  let anchor = window.scrollY;

  function reveal() {
    anchor = window.scrollY;
    app.classList.remove('adam-header-hidden');
  }

  function onScroll() {
    if (!desktop.matches) return;
    const y = Math.max(0, window.scrollY);
    if (y <= header.offsetHeight || header.contains(document.activeElement) || updates?.getClientRects().length) {
      reveal();
      return;
    }
    // Accumulate small wheel/trackpad movements without flickering on jitter.
    if (Math.abs(y - anchor) < 8) return;
    app.classList.toggle('adam-header-hidden', y > anchor);
    anchor = y;
  }

  header.addEventListener('focusin', reveal);
  desktop.addEventListener('change', reveal);
  window.addEventListener('pageshow', reveal);
  window.addEventListener('scroll', onScroll, { passive: true });
})();
