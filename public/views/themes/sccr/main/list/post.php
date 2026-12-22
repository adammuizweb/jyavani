<?php
if (!defined('PUBLIC_PATH')) exit;
global $pdo;
$items=$posts??$results??[];
$now=max(1,(int)($page??1));
$end=(int)($totalPages??$pages_total??$pages??1);
$title=!empty($is_search)?'Search results for “'.($q??'').'”':($category['name']??$page_title??'Articles');
$category??=null; $q??=""; $base??=null; $is_search??=false;
$hrefFor=static function(int $n) use ($pdo,$category,$q,$base,$is_search) {
    if (isset($category)) return get_category_permalink($pdo,$category,$n,$q??'');
    if (!empty($is_search)) return '/?'.http_build_query(['s'=>$q,'page'=>$n]);
    return collection_paginated_url($base??get_posts_list_base($pdo),$n,$q??'');
};
?>
<section class="sc-list">
<h1><?=sc_e($title)?></h1>
<?php if (!empty($category['description'])): ?><p><?=sc_e(strip_tags($category['description']))?></p><?php endif ?>
<div class="ra-recent-grid">
<?php foreach ($items as $card) sc_card($card,"ra"); if (!$items) echo '<p>No results found.</p>'; ?>
</div>
<?php if ($end>1): ?><nav class="pagination" aria-label="Pages">
<?php if ($now>1): ?><a rel="prev" aria-label="Previous" href="<?=sc_e($hrefFor($now-1))?>">←</a><?php endif ?>
<?php for ($n=1;$n<=$end;$n++): ?>
<a <?=$n===$now?'aria-current="page"':''?> href="<?=sc_e($hrefFor($n))?>"><?=$n?></a>
<?php endfor ?>
<?php if ($now<$end): ?><a rel="next" aria-label="Next" href="<?=sc_e($hrefFor($now+1))?>">→</a><?php endif ?>
</nav><?php endif ?>
</section>
