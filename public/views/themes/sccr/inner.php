<?php
declare(strict_types=1);
if (!defined('PUBLIC_PATH')) exit;

function sc_fulltitle(array $p): string {
    $original=json_decode($p['meta']??'',true)['wordpress']['original_title']??'';
    return mb_strlen($original)>191 && mb_substr($original,0,191)===$p['title'] ? $original : $p['title'];
}
function sc_author_profile(array $post): array {
    global $pdo;
    static $users=[];
    $id=(int)($post['created_by']??$post['author_id']??0);
    if (!$id) return [];
    if (!isset($users[$id])) {
        $q=$pdo->prepare('SELECT id,username,name,is_site_owner,is_locked FROM users WHERE id=? AND is_deleted=0');
        $q->execute([$id]);
        $users[$id]=$q->fetch(PDO::FETCH_ASSOC)?:[];
    }
    return $users[$id];
}
function sc_byline(array $p): string {
    $user=sc_author_profile($p);
    $legacy=json_decode($p['meta']??'',true)['wordpress']['byline']??'';
    if ($legacy!=='' && (!$user || (($p['type']??'')==='page' && !empty($user['is_site_owner'])))) return $legacy;
    return trim((string)($user['name']??'')) ?: ($p['author_name']??$legacy);
}
function sc_date(array $p): string {
    $stamp=strtotime($p['created_at']);
    return '<time datetime="'.date('Y-m-d',$stamp).'">'.date('F j, Y',$stamp).'</time>';
}
function sc_feed(string $slug,int $limit=5): array {
    global $pdo;
    if (function_exists('jy_cache_add_dependency')) jy_cache_add_dependency('posts');
    $query=$pdo->prepare("SELECT p.id,p.title,p.slug,p.created_at,p.created_by,p.thumbnail,p.thumbnail_media_id,p.youtube,p.meta,p.type
        FROM posts p JOIN post_categories pc ON pc.post_id=p.id JOIN categories c ON c.id=pc.category_id
        WHERE c.slug=? AND c.is_deleted=0 AND p.status='published' AND p.is_deleted=0 AND p.type='article'
        ORDER BY p.created_at DESC,p.id DESC LIMIT ".$limit);
    $query->execute([$slug]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}
function sc_terms(array $post): void {
    global $pdo;
    $query=$pdo->prepare('SELECT c.* FROM categories c JOIN post_categories pc ON pc.category_id=c.id WHERE pc.post_id=? AND c.is_deleted=0 ORDER BY c.name');
    $query->execute([$post['id']]);
    $links=[];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $url=get_category_permalink($pdo,$c);
        if (!str_starts_with((string)parse_url($url,PHP_URL_PATH),'/tag/')) $links[]='<a href="'.sc_e($url).'">'.sc_e(sc_display_label($c['name'])).'</a>';
    }
    if ($links) echo '<span class="sc-term">'.implode(', ',$links).'</span>';
}
function sc_feed_block(string $heading,string $slug,string $style='plain',int $limit=5): void {
    echo '<section class="sc-feed sc-'.sc_e($style).'"><h2>'.sc_e($heading).'</h2><div>';
    foreach(sc_feed($slug,$limit) as $p) {
        $link=sc_e(get_post_permalink($p));
        echo '<article><a href="'.$link.'">';
        if ($style!=='plain' && ($image=media_post_display_url($p))) echo '<img loading="lazy" src="'.sc_e($image).'" alt="">';
        if ($style==='publications') echo '<span>Original Articles</span>';
        echo '<h3>'.sc_e(sc_fulltitle($p)).'</h3></a>';
        if ($style!=='equipment') echo '<small>'.sc_e(sc_byline($p)).' - '.sc_date($p).'</small>';
        echo '</article>';
    }
    echo '</div></section>';
}
function sc_classic_side(): void {
    echo '<aside class="sc-side" aria-label="Recent articles">';
    sc_feed_block('RECENT ACTIVITY','recent-activity');
    sc_feed_block('ORIGINAL ARTICLES','original-articles');
    echo '</aside>';
}
function sc_modern_side(): void { ?>
    <aside class="sc-side" aria-label="More information">
    <div class="sc-contact"><h2>HUBUNGI KAMI</h2><p>untuk informasi lebih lanjut dan ajukan pertanyaan</p><a href="/kontak/">Kontak</a></div>
    <?php sc_feed_block('Kabar Terbaru','recent-activity','news',3);
    sc_feed_block('Core Facilities','core-facilities','equipment');
    ?><h2 class="sc-new-heading">Artikel Baru</h2>
    </aside>
<?php }
require_once __DIR__.'/profiles.php';
