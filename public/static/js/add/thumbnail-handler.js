// Compatibility entrypoint for existing dashboard integrations.
(function () {
  if (window.ADIWIRA?.thumbnail?.initThumbnail) {
    window.ADIWIRA.thumbnail.initThumbnail();
    return;
  }
  const script = document.createElement('script');
  script.src = '/static/js/edit/thumbnail.js';
  document.head.appendChild(script);
})();
