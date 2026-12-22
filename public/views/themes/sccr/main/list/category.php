<?php
if (!defined('PUBLIC_PATH')) exit;
global $pdo;
$GLOBALS['sc_inner_kind']='archive';
$items=$posts??$results??[];
$now=max(1,(int)($page??1));
$end=(int)($totalPages??$pages??1);
$term=sc_display_label($category['name']??$page_title??'Articles');
// Migrated WordPress tags share the category template.
$isTag=str_starts_with((string)parse_url($category_url??$_SERVER['REQUEST_URI']??'',PHP_URL_PATH),'/tag/');
?>
<div class="sc-inner sc-archive">
 <header class="sc-wave<?=$isTag?'':' sc-category-wave'?>"><div class="sc-frame sc-archive-head">
  <h1><?=sc_e($term)?></h1>
 </div></header>
 <div class="sc-frame sc-columns">
  <section aria-label="<?=sc_e($term)?>">
   <div class="sc-cards">
   <?php foreach ($items as $card):
      $title=sc_e(sc_fulltitle($card));
      $link=sc_e(get_post_permalink($card));
      $img=media_post_display_url($card); ?>
    <article class="sc-tile">
     <?php if ($img): ?><a href="<?=$link?>" tabindex="-1" aria-hidden="true"><img src="<?=sc_e($img)?>" loading="lazy" alt="<?=sc_e(media_post_image_alt($card,sc_fulltitle($card)))?>"></a><?php endif ?>
     <div><h2><a href="<?=$link?>"><?=$title?></a></h2><a class="sc-more" href="<?=$link?>" aria-label="Read more — <?=$title?>">READ MORE »</a></div>
     <small><?=sc_date($card)?> <span>–</span> No Comments</small>
    </article>
   <?php endforeach; if (!$items) echo '<p>No results found.</p>'; ?>
   </div>
   <?php if ($end>1): ?><nav class="pagination" aria-label="Pages">
   <?php if ($now>1): ?><a rel="prev" href="<?=sc_e(get_category_permalink($pdo,$category,$now-1,$q??''))?>">« Previous</a><?php endif ?>
   <?php for ($n=1;$n<=$end;$n++): ?>
   <a <?=$n===$now?'aria-current="page"':''?> href="<?=sc_e(get_category_permalink($pdo,$category,$n,$q??''))?>"><?=$n?></a>
   <?php endfor ?>
   <?php if ($now<$end): ?><a rel="next" href="<?=sc_e(get_category_permalink($pdo,$category,$now+1,$q??''))?>">Next »</a><?php endif ?>
   </nav><?php endif ?>
  </section>
  <?php sc_classic_side() ?>
 </div>
</div>
