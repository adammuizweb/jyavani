(function () {
  try {
    var KEY = 'site-theme'; // 'light' | 'dark'
    var COLOR_MODE = window.THEME_COLOR_MODE || 'both'; // 'light' | 'dark' | 'both'
    var saved = null;

    function syncColorScheme(theme) {
      var scheme = theme === 'dark' ? 'dark' : (theme === 'light' ? 'only light' : 'light dark');
      var root = document.documentElement;
      root.style.colorScheme = scheme;
      var meta = document.querySelector('meta[name="color-scheme"]');
      if (meta) meta.setAttribute('content', scheme);
    }

    // The default theme script reuses this when the selector changes after load.
    window.JYAVANI_SYNC_COLOR_SCHEME = syncColorScheme;

    try { saved = localStorage.getItem(KEY); } catch(e) {}

    // Use the server-rendered class when this browser has no saved preference.
    // This keeps the cookie-selected Light mode authoritative on first load.
    if (saved !== 'light' && saved !== 'dark') {
      var serverRoot = document.documentElement;
      if (serverRoot.classList.contains('theme-dark')) saved = 'dark';
      else if (serverRoot.classList.contains('theme-light')) saved = 'light';
    }

    // normalisasi + migrasi dari value lama 'system' -> treat as empty
    if (saved !== 'light' && saved !== 'dark') saved = null;

    // Respect theme's color_mode — override saved preference if incompatible
    if (COLOR_MODE === 'light') saved = 'light';
    else if (COLOR_MODE === 'dark') saved = 'dark';

    var prefersDark = false;
    try {
      prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    } catch(e) {}

    // first visit: pakai preferensi device jika ada, kalau tidak => light
    // But for single-mode themes, always use that mode
    var theme;
    if (COLOR_MODE === 'light') theme = 'light';
    else if (COLOR_MODE === 'dark') theme = 'dark';
    else theme = saved ? saved : (prefersDark ? 'dark' : 'light');

    // apply class secepat mungkin (anti FOUC)
    var html = document.documentElement;
    html.classList.remove('theme-dark','theme-light');
    html.classList.add(theme === 'dark' ? 'theme-dark' : 'theme-light');
    html.setAttribute('data-current-theme', theme);
    syncColorScheme(theme);

    // persist supaya request berikutnya server bisa set class via cookie
    try { localStorage.setItem(KEY, theme); } catch(e) {}
    try { document.cookie = KEY + '=' + encodeURIComponent(theme) + '; path=/; max-age=' + (60*60*24*365); } catch(e) {}
  } catch (e) {}
})();
