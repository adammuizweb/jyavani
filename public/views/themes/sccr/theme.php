<?php
declare(strict_types=1);
if (!defined('PUBLIC_PATH')) exit;
require_once __DIR__.'/inner.php';
function sc_e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function sc_zone(string $zone,string $pos): string {
    global $pdo;
    return theme_zone_has_position($pdo,$zone,$pos) ? theme_zone_render_position($pdo,$zone,$pos) : '';
}
function sc_contact(string $key): string {
    return sc_e(theme_mod($key, ['phone2'=>'+62 811 7622 223','phone3'=>'+62 811 2877 766','email'=>'info@sccr.id'][$key]));
}
function sc_display_label(string $title): string {
    return match ($title) {
        'news' => 'News', 'Book' => 'Books', 'Nasional Research' => 'National Research',
        'Doctoral-Student' => 'Doctoral Students', 'Master-Student' => 'Master Students',
        default => $title,
    };
}
// Render only published destinations and groups that still contain links.
function sc_menu(array $items, int $depth=0): string {
    global $pdo;
    if ($depth>5) return '';
    $html='';
    foreach ($items as $row) {
        if (!empty($row['hidden'])) continue;
        $url=trim((string)menu_resolve_url($pdo,$row));
        $sub=sc_menu($row['children']??[],$depth+1);
        $group=$url==='' || $url==='#';
        if ($group && $sub==='') continue;
        $label=sc_e(sc_display_label($row['label']));
        $html.=$sub!==''?'<li class="has-sub">':'<li>';
        if ($group) {
            $html.='<button type="button" class="sc-group" aria-expanded="false">'.$label.'<span class="arrow"></span></button>';
        } else {
            $active=parse_url($url,PHP_URL_PATH)===parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
            $html.='<a href="'.sc_e($url).'"'.($active?' aria-current="page"':'').'>'.$label.'</a>';
        }
        if ($sub!=='') {
            if (!$group) $html.='<button type="button" class="sub-expander" aria-label="Submenu '.$label.'" aria-expanded="false"><span class="arrow"></span></button>';
            $html.='<ul>'.$sub.'</ul>';
        }
        $html.='</li>';
    }
    return $html;
}
function sc_card(array $p,string $kind): void {
    $wp=json_decode($p['meta']??'',true)['wordpress']??[];
    $title=$p['title'];
    if (isset($wp['original_title']) && mb_strlen($wp['original_title'])>191 && mb_substr($wp['original_title'],0,191)===$title) $title=$wp['original_title'];
    $url=sc_e(($p['type']??'article')==='page'?get_page_permalink($p):get_post_permalink($p));
    $thumb=media_post_display_url($p);
    $text=trim(preg_replace('/\s+/u',' ',html_entity_decode(strip_tags($p['content']??''),ENT_QUOTES,'UTF-8')));
    $excerpt=mb_strimwidth($text,0,190,'...');
    if ($kind==='ra') {
        $words=explode(' ',$text,26);
        $excerpt=implode(' ',array_slice($words,0,25)).(count($words)>25?'...':'');
    }
    echo '<article class="'.$kind.'-card">';
    if ($thumb) echo '<a class="'.$kind.'-thumb-link" href="'.$url.'"><img loading="lazy" class="'.$kind.'-thumb" src="'.sc_e($thumb).'" alt="'.sc_e(media_post_image_alt($p,$title)?:$title).'"></a>';
    if ($kind!=='facilities') echo '<div class="'.$kind.'-card-body">';
    echo '<h3 class="'.$kind.'-title"><a href="'.$url.'">'.sc_e($title).'</a></h3>';
    if ($kind!=='puboa') echo '<div class="'.$kind.'-excerpt">'.sc_e($excerpt).'</div>';
    if ($kind==='ra') echo '<a class="ra-readmore" href="'.$url.'">READ MORE »</a>';
    if ($kind!=='facilities') {
        $author=sc_byline($p);
        echo '<div class="'.$kind.'-meta">'.($author?sc_e($author).' • ':'').date('F j, Y',strtotime($p['created_at'])).'</div></div>';
    }
    echo '</article>';
}
