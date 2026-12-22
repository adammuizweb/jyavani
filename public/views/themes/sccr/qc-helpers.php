<?php
if (!defined('PUBLIC_PATH')) exit;
function sccr_qc_icon(string $name='arrow'): string {
    $paths=[
        'arrow'=>'M4 12h16m-7-7 7 7-7 7',
        'up'=>'M5 19 19 5M6 5h13v13',
        'down'=>'m6 9 6 6 6-6',
        'search'=>'M18 10a7.5 7.5 0 1 1-15 0 7.5 7.5 0 1 1 15 0Zm-2 5.5 5.5 6',
        'menu'=>'M2 5h20M2 12h20M2 19h20',
        'close'=>'m5 5 14 14M19 5 5 19',
        'pin'=>'M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Zm-5 0a3 3 0 1 1-6 0 3 3 0 1 1 6 0Z',
        'mail'=>'M2 5h20v14H2ZM2 6l10 7L22 6',
    ];
    return '<svg class="sc-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="'.$paths[$name].'"/></svg>';
}
// Keep the hierarchy from Menu Manager. Empty groups and unpublished destinations stay out of the navigation.
function sccr_qc_links(array $rows,int $depth=0): array {
    global $pdo;
    if ($depth>5) return [];
    $links=[];
    foreach ($rows as $row) {
        if (!empty($row['hidden'])) continue;
        $url=menu_resolve_url($pdo,$row);
        $children=sccr_qc_links($row['children']??[],$depth+1);
        if (!$children && (!$url || $url==='#')) continue;
        $label=trim($row['label']);
        if (mb_strtoupper($label)===$label && !str_contains($label,'SCCR')) $label=mb_convert_case($label,MB_CASE_TITLE);
        $links[]=[$label,$url,$children];
    }
    return $links;
}
function sccr_qc_menu(array $links,int $depth=0): void {
    static $index=0;
    $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
    foreach ($links as [$label,$url,$children]) {
        $id='sc-sub-'.++$index;
        $link=$url && $url!=='#';
        echo '<li>';
        if ($link) {
            $current=$url===$path && ($path!=='/' || empty($_GET['s']));
            echo '<a href="'.sc_e($url).'"'.($current?' aria-current="page"':'').'>'.sc_e($label).'</a>';
        }
        if ($children) {
            echo '<button type="button" aria-expanded="false" aria-controls="'.$id.'"'.($link?' aria-label="Submenu '.sc_e($label).'"':'').'>'.($link?'':sc_e($label)).sccr_qc_icon('down').'</button><ul hidden id="'.$id.'">';
            sccr_qc_menu($children,$depth+1);
            echo '</ul>';
        }
        echo '</li>';
    }
}
function sccr_qc_card(array $item,string $kind='news'): void {
    $title=sc_fulltitle($item);
    $href=($item['type']??'article')==='page'?get_page_permalink($item):get_post_permalink($item);
    $image=media_post_display_url($item);
    ?>
    <article class="sc-card sc-card-<?=sc_e($kind)?>">
      <a href="<?=sc_e($href)?>">
      <?php if ($kind!=='paper'): ?>
        <div class="sc-thumb"><?php if ($image): ?><img loading="lazy" src="<?=sc_e($image)?>" alt=""><?php else: ?><img class="sc-placeholder" loading="lazy" src="<?=sc_e(theme_mod('logo') ?: '/static/img/2025/12/wp-3490-logo-sccr-digital.png')?>" alt=""><?php endif ?></div>
      <?php endif ?>
      <?php if ($kind!=='facility'): ?><?=sc_date($item)?><?php endif ?>
      <h3><?=sc_e($title)?> <?=sccr_qc_icon('up')?></h3>
      </a>
    </article>
    <?php
}
