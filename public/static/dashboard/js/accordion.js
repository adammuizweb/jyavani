(function () {
  'use strict';
  window.ADIWIRA = window.ADIWIRA || {};
  const selector = '[data-adiwira-accordion], #theme-meta-accordion';
  const mounted = new WeakSet();

  function bind(root) {
    if (mounted.has(root)) return;
    const toggle = root.querySelector(':scope > button[aria-controls]');
    const body = root.querySelector(':scope > .adam-accordion-body, :scope > .cat-accordion-body');
    if (!toggle || !body || !body.id || toggle.getAttribute('aria-controls') !== body.id) return;
    mounted.add(root);
    const key = root.dataset.storageKey || (root.id === 'theme-meta-accordion' ? 'adiwira.theme.meta.open' : '');

    function setOpen(open) {
      root.dataset.open = open ? '1' : '0';
      body.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
    }

    let open = root.dataset.open !== '0';
    if (key) {
      try {
        const saved = localStorage.getItem(key);
        if (saved === '0' || saved === '1') open = saved === '1';
      } catch (_) { /* Storage is optional. */ }
    }
    setOpen(open);
    toggle.addEventListener('click', function () {
      setOpen(body.hidden);
      if (key) {
        try { localStorage.setItem(key, root.dataset.open); } catch (_) {}
      }
    });
    // Expose invalid required fields before the browser tries to focus them.
    body.addEventListener('invalid', function () { setOpen(true); }, true);
  }

  function mountAccordions(scope = document) {
    if (scope.matches && scope.matches(selector)) bind(scope);
    scope.querySelectorAll(selector).forEach(bind);
  }
  window.ADIWIRA.mountAccordions = mountAccordions;
  mountAccordions();
})();
