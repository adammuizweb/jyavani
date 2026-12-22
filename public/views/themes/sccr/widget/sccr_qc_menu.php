<?php
if (!defined('PUBLIC_PATH') || !isset($__pdo) || !($__pdo instanceof PDO)) return;
require_once dirname(__DIR__).'/qc-helpers.php';
$slug=theme_mod('nav_menu','sccr-main') ?: 'sccr-main';
$menu=is_numeric($slug) ? (int)$slug : (int)(menu_get_by_slug($__pdo,$slug)['id']??0);
sccr_qc_menu(sccr_qc_links(menu_build_tree($__pdo,$menu)));
