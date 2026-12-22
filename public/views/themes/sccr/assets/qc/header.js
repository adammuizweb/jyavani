(() => {
  const header = document.querySelector('.sc-header');
  const burger = document.getElementById('sc-toggle');
  const panel = document.getElementById('sc-nav');
  const small = matchMedia('(max-width: 1100px)');
  function show(button, open) {
    const target = document.getElementById(button.getAttribute('aria-controls'));
    button.setAttribute('aria-expanded', String(open));
    if (button === burger) panel.classList.toggle('is-open', open);
    else target.hidden = !open;
    if (!open) target.querySelectorAll('.sc-menu button[aria-expanded=true]').forEach(b => show(b, false));
  }
  if (burger && panel) {
    const reset = () => show(burger, false);
    burger.onclick = e => {
      const open = burger.getAttribute('aria-expanded') !== 'true';
      show(burger, open);
      if (open && e.detail === 0) panel.querySelector('a,button')?.focus();
    };
    panel.querySelectorAll('.sc-menu button[aria-controls]').forEach(btn => {
      btn.onclick = () => {
        const open = btn.getAttribute('aria-expanded') !== 'true';
        btn.closest('ul').querySelectorAll(':scope > li > button[aria-expanded=true]').forEach(b => show(b, false));
        show(btn, open);
      };
    });
    for (const event of ['click','focusin']) document.addEventListener(event, e => {
      if (!header.contains(e.target)) reset();
    });
    header.addEventListener('keydown', e => {
      if (e.key !== 'Escape') return;
      const active = e.target.closest('li:has(> button[aria-expanded=true])')?.querySelector(':scope > button');
      if (active) { show(active, false); active.focus(); }
      else { reset(); if (small.matches) burger.focus(); }
    });
    small.addEventListener('change', reset);
    const dialog = document.getElementById('sc-find');
    if (dialog) {
      header.querySelector('.sc-search').onclick = () => {reset(); dialog.showModal();};
      dialog.querySelector('button').onclick = () => dialog.close();
      dialog.onclick = e => {
        if (e.target !== dialog) return;
        const rect = dialog.getBoundingClientRect();
        if (e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom) dialog.close();
      };
    }
  }
})();
