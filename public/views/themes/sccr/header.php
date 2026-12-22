<?php
if (!defined('PUBLIC_PATH')) exit;
global $pdo;
$slug=theme_mod('nav_menu','sccr-main') ?: 'sccr-main';
$menu=is_numeric($slug)?(int)$slug:(int)(menu_get_by_slug($pdo,$slug)['id']??0);
$defaultLogo='/static/img/2026/12/logo-sccr-square-9de9594d.png';
$logo=theme_mod('logo')?:$defaultLogo;
?>
<a href="#site-main" class="skip">Skip to content</a>
<?php if (($controls=sc_zone('header','controls')) || theme_mod('show_search',false)): ?>
<div class="top-bar-container"><div class="top-bar-inner">
 <?php if ($controls): echo $controls; else: ?>
 <div class="search-container"><form method="get" action="/" role="search" class="search-form">
 <input type="search" name="s" class="search-input" placeholder="Search..." aria-label="Search" required>
 <button class="search-button" aria-label="Search" type="submit">🔍</button>
 </form></div>
 <?php endif ?>
</div></div>
<?php endif ?>
<nav class="navigation-wrapper" aria-label="Main" id="main-navigation">
 <div class="navigation-inner-container">
 <div class="logo-container"><?php if ($custom=sc_zone('header','logo')): echo $custom; else: ?><a href="/"><img src="<?=sc_e($logo)?>"<?= $logo === $defaultLogo ? ' class="sc-header-logo"' : '' ?> width="124" height="82" alt="SCCR Indonesia"></a><?php endif ?></div>
 <button class="burger-menu-toggle" aria-label="Menu" aria-controls="primary-menu-list" aria-expanded="false"><span class="burger-line line-1"></span><span class="burger-line line-2"></span><span class="burger-line line-3"></span></button>
 <ul class="navigation-menu" id="primary-menu-list"><?php if ($custom=sc_zone('header','nav')): echo '<li>'.$custom.'</li>'; else: echo sc_menu(menu_build_tree($pdo,$menu)); endif; ?></ul>
 <a class="sc-nav-contact" href="/kontak/"<?= parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)==='/kontak/' ? ' aria-current="page"' : '' ?>>Contact
   <svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" fill="currentColor"><path d="M21.6 2.5 2.9 9.7c-.9.4-.9 1.1-.1 1.4l4.8 1.5 1.9 5.7c.2.7.6.8 1.1.4l2.7-2.6 4.7 3.5c.8.5 1.3.2 1.5-.7l3.1-15.4c.2-1-.2-1.4-1-1ZM9.1 12.1l10-6.4-8 8-.4 2.7-1.6-4.3Z"/></svg>
 </a>
 </div>
</nav>
