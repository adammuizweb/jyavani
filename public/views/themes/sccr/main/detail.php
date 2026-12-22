<?php
if (!defined('PUBLIC_PATH') || !$post) return;
global $pdo;
$GLOBALS['jy_current_post']=$post;
$isPage=($post['type']??'')==='page';
$slot=$isPage?'single.page':'single.post';
$body=(string)($post['content']??'');
$slug=$post['slug']??'';
echo sc_zone($slot,'before_content');
if ($isPage && in_array($slug,['homepage','landingpage'],true)) {
    // SCCR's imported front page is routed through PageController. Respect Homepage in Theme Assign.
    $home=render_slot($pdo,'main.homepage',['post'=>$post,'body'=>$body,'site_context'=>'homepage']);
    if (trim($home)!=='') echo $home;
    elseif (str_contains($body,'sccr-slides')) require __DIR__.'/homepage.php';
    else echo $body;
} else {
    $GLOBALS['sc_inner_kind']='single';
    $title=sc_display_label(sc_fulltitle($post));
    $author=$isPage?'':sc_byline($post);
    $profile=$author!==''?sc_author_profile($post):[];
    $authorUrl=$profile && empty($profile['is_locked']) ? get_author_permalink($profile) : '';
    $bodyHtml = sc_page_body($slug, $body);
    $aboutSections = $slug === 'who-we-are-about' ? sc_who_we_are_sections($bodyHtml) : null;
    if ($aboutSections !== null) {
        require __DIR__.'/who-we-are.php';
    } else {
?>
<div class="sc-inner sc-single <?=$isPage?'sc-wide sc-page':'sc-modern sc-post'?>">
 <div class="sc-frame">
  <h1 class="sc-title"><?=sc_e($title)?></h1>
  <article class="sc-main">
   <?php if (!$isPage): ?>
    <div class="sc-credit">
     <?php if ($authorUrl): ?>
      <a class="sc-writer" rel="author" href="<?=sc_e($authorUrl)?>"><?=sc_e($author)?></a>
     <?php elseif ($author): ?>
      <span class="sc-writer"><?=sc_e($author)?></span>
     <?php endif ?>
     <?php sc_terms($post) ?>
     <span class="sc-date"><?=sc_date($post)?></span>
    </div>
    <?php if (($img=media_post_display_url($post)) && !str_contains($body,$img)): ?>
     <figure class="sc-feature"><img src="<?=sc_e($img)?>" alt="<?=sc_e(media_post_image_alt($post,$title)?:$title)?>"><?php if ($caption=media_post_image_caption($post)): ?><figcaption><?=sc_e($caption)?></figcaption><?php endif ?></figure>
    <?php endif ?>
   <?php endif ?>
   <div class="post-content editor-content"><?=$bodyHtml?></div>
   <?php if ($author): ?>
    <?php if ($authorUrl): ?><a class="sc-author" rel="author" href="<?=sc_e($authorUrl)?>">
    <?php else: ?><div class="sc-author"><?php endif ?>
     <?=user_avatar_html($post['author_img']??'', $author, [
         'alt'=>'',
         'image_attributes'=>['loading'=>'lazy','decoding'=>'async','width'=>100,'height'=>100],
         'fallback_attributes'=>['aria-hidden'=>'true'],
     ])?>
     <?=sc_e($author)?>
    <?php if ($authorUrl): ?></a><?php else: ?></div><?php endif ?>
   <?php endif ?>
  </article>
 </div>
</div>
<?php }
}
echo sc_zone($slot,'after_content');
