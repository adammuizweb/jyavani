<?php
if (!defined('PUBLIC_PATH')) exit;
global $pdo;
if (empty($body)) {require __DIR__.'/list/post.php';return;}
$doc=new DOMDocument;
$doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>'.$body.'</body></html>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
$xp=new DOMXPath($doc);
$rules=[
 'sccr-slides'=>['.'=>'hero','div'=>'sliderold-sccr-slides','div/div'=>'sliderold-sccr-slide'],
 'sccr-profile'=>['.'=>'sccrprofile-row','div[1]'=>'sccrprofile-col-image','div[1]/div'=>'sccrprofile-image-box sccrprofile-show','div[1]/div/div'=>'sccrprofile-overlay','div[1]/div/div/div'=>'sccrprofile-social','div[2]'=>'sccrprofile-col-text sccrprofile-show'],
 'sccr-partners'=>['.'=>'sliderx-container','div'=>'swiper myLogoSlider','div/div'=>'swiper-wrapper','div/div/div'=>'swiper-slide','div/div/div/div'=>'logo-box'],
 'sccr-building'=>['.'=>'sccrgd-section show','h2'=>'sccrgd-title','div'=>'sccrgd-gallery'],
 'sccr-stats'=>['.'=>'countsccr-wrapper countsccr-visible','div'=>'countsccr-inner','div/h2'=>'countsccr-title','div/div'=>'countsccr-grid','div/div/div'=>'countsccr-item','div/div/div/div[1]'=>'countsccr-number','div/div/div/div[2]'=>'countsccr-label']
];
$feeds=[
 'sccr-news'=>['recent-activity','ra',3,'ra-section-bg','ra-recent-wrapper ra-visible','ra-recent-grid'],
 'sccr-equipment'=>['core-facilities','facilities',3,'','facilities-wrapper facilities-visible','facilities-grid'],
 'sccr-research'=>['original-articles','puboa',4,'puboa-section-bg','puboa-wrapper puboa-visible','puboa-grid']
];
echo '<div class="sc-home"><h1 class="sr-only">'.sc_e($post['title']).'</h1>';
foreach ($xp->query('//body/*') as $node) {
    $name=$node->getAttribute('class');
    if (isset($feeds[$name])) {
        [$slug,$kind,$limit,$bg,$wrapper,$grid]=$feeds[$name];
        $q=$pdo->prepare("SELECT p.* FROM posts p JOIN post_categories pc ON pc.post_id=p.id JOIN categories c ON c.id=pc.category_id
        WHERE c.slug=? AND c.is_deleted=0 AND p.status='published' AND p.is_deleted=0 AND p.type='article'
        ORDER BY p.created_at DESC,p.id DESC LIMIT ".$limit);
        $q->execute([$slug]);
        $posts=$q->fetchAll(PDO::FETCH_ASSOC);
        if (function_exists('jy_cache_add_dependency')) jy_cache_add_dependency('posts');
        $heading=$xp->query('.//h2',$node)->item(0);
        $link=$xp->query('.//a',$node)->item(0);
        if ($bg) echo '<div class="'.$bg.'">';
        echo '<section class="'.$wrapper.'"><div class="'.$kind.'-header"><h2 class="'.$kind.'-heading">'.sc_e($heading?->textContent??$slug).'</h2>';
        if ($link && str_starts_with($link->getAttribute('href'),'/')) echo '<a class="'.$kind.($kind==='facilities'?'-btn':'-btn-more').'" href="'.sc_e($link->getAttribute('href')).'">'.sc_e($link->textContent).'</a>';
        echo '</div><div class="'.$grid.'">';
        foreach ($posts as $card) sc_card($card,$kind);
        echo '</div>';
        echo '</section>';
        if ($bg) echo '</div>';
        continue;
    }
    foreach ($rules[$name]??[] as $selector=>$class) {
        foreach ($xp->query($selector,$node) as $el) $el->setAttribute('class',$class);
    }
    $add=static function($parent,$tag,$class,$text='') use ($doc) {
        $el=$doc->createElement($tag,$text);
        $el->setAttribute('class',$class);
        $parent->appendChild($el);
        return $el;
    };
    if ($name==='sccr-slides') {
        $node->setAttribute('id','sliderold-sccr');
        $node->setAttribute('aria-label','SCCR Indonesia');
        $node->setAttribute('role','region');
        $node->setAttribute('aria-roledescription','carousel');
        $cover=$xp->query('div/div/img',$node)->item(0);
        if ($cover && str_ends_with($cover->getAttribute('src'),'/wp-3415-gedung-sccr_11zon.jpg')) {
            $cover->setAttribute('srcset',$cover->getAttribute('src').' 400w, /static/img/2025/10/wp-3369-gedung-sccr.webp 1200w');
            $cover->setAttribute('sizes','100vw');
            $cover->setAttribute('fetchpriority','high');
        }
        $copy=$add($node,'div','sc-hero-copy');
        $add($copy,'div','sc-hero-label','SCCR Indonesia');
        $title=$add($copy,'div','sc-hero-title','Advanced ');
        $add($title,'span','sc-hero-line','Stem Cell');
        $social=$add($copy,'div','sc-hero-social');
        $channels=[
            ['LinkedIn','https://www.linkedin.com/company/pt-stem-cell-and-cancer-research-indonesia/','linkedin.svg'],
            ['Instagram','https://www.instagram.com/sccr.id/?hl=id','instagram-2022.svg'],
            ['TikTok','https://www.tiktok.com/@sccr.id','tiktok.svg'],
        ];
        foreach ($channels as [$label,$url,$file]) {
            $link=$add($social,'a','sc-hero-link');
            $link->setAttribute('href',$url);
            $icon=$add($link,'img','sc-hero-icon');
            $icon->setAttribute('src','/views/themes/sccr/assets/'.$file);
            $icon->setAttribute('alt',$label);
        }
        foreach (['prev'=>'❮','next'=>'❯'] as $dir=>$glyph)
            $add($node,'button','sliderold-sccr-nav-btn sliderold-sccr-'.$dir,$glyph)->setAttribute('aria-label',$dir==='prev'?'Previous slide':'Next slide');
        $add($node,'div','sliderold-sccr-dots');
    } elseif ($name==='sccr-profile' && ($text=$xp->query('div[2]',$node)->item(0))) {
        $add($text,'a','more','READ MORE')->setAttribute('href','/who-we-are-about/');
    } elseif ($name==='sccr-partners' && ($slider=$xp->query('div',$node)->item(0))) {
        foreach (['button-prev','button-next','pagination'] as $part) $add($slider,'div','swiper-'.$part);
    }
    echo $doc->saveHTML($node);
}
echo '</div>';
