(function () {
  'use strict';
  const grid = document.querySelector('#pluginStoreGrid, #themeStoreGrid');
  if (!grid) return;

  // Removing a broken image reveals the server-rendered initial beside it.
  // Capture also covers lazy images and cards appended by live search.
  grid.addEventListener('error', function (event) {
    if (event.target.matches('img[data-store-artwork]')) event.target.remove();
  }, true);
  grid.querySelectorAll('img[data-store-artwork]').forEach(function (image) {
    if (image.complete && !image.naturalWidth) image.remove();
  });
})();
