(() => {
  'use strict';
  if (window.JyavaniMediaDetail) return;

  function refreshPreview(form, media) {
    const root = form.closest('.asset-detail');
    if (!root || !media || String(media.id) !== form.dataset.mediaId) return;
    const heading = root.querySelector('.asset-detail-title');
    const preview = root.querySelector('[data-media-preview]');
    if (heading) heading.textContent = media.title || media.filename || '';
    if (preview) preview.alt = media.alt || '';
    if (!media.url) return;
    const url = new URL(media.url, document.baseURI);
    if (!['https:', 'http:'].includes(url.protocol)) return;
    const open = root.querySelector('.asset-detail-open');
    const copy = form.querySelector('[data-media-url]');
    if (open) open.href = url.href;
    if (copy) copy.value = url.href;
    if (preview && preview.src !== url.href) preview.src = url.href;
    if (form.elements.url) form.elements.url.value = url.href;
  }

  async function save(button, endpoint) {
    const form = button.form;
    if (!form?.isConnected || form.dataset.mediaDetail !== 'library' || button.disabled || !form.reportValidity()) return;
    button.disabled = true;
    try {
      const guard = window.ADIWIRA?.unsavedGuard;
      const submittedSnapshot = guard?.capture(form);
      const response = await fetch(endpoint, { method: 'POST', credentials: 'include', body: new FormData(form) });
      const result = await response.json().catch(() => null);
      if (!response.ok || !result?.ok) {
        throw new Error(result?.errors?.join?.('\n') || result?.error || `HTTP ${response.status}`);
      }
      if (form.isConnected) {
        guard?.markSaved(submittedSnapshot, null, form);
        refreshPreview(form, result.media);
        form.dispatchEvent(new CustomEvent('jyavani:media:saved', { detail: result }));
      }
      return result;
    } finally {
      button.disabled = false;
    }
  }

  window.JyavaniMediaDetail = Object.freeze({ save });
})();
