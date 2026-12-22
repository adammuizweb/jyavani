<?php
if (!defined('PUBLIC_PATH')) exit;

// Transform only the known Elementor exports. Keep editor output if the structure changes.
function sc_page_body(string $slug,string $body): string {
    if (!in_array($slug,['team-2','team-3','team-4','master-student','who-we-are-about','elementor-792','company-profile','who-we-are-151','team-2-876'],true)) return $body;
    $doc=new DOMDocument();
    $doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>'.$body.'</body></html>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    $nodes=iterator_to_array((new DOMXPath($doc))->query('//body/*'));
    if ($slug==='company-profile') {
        $url = $doc->getElementsByTagName('a')->item(0)?->getAttribute('href');
        if (count($nodes) !== 1 || $url !== 'https://www.youtube.com/watch?v=_0LMiaqUtk4') return $body;

        return '<iframe class="sc-player" width="560" height="315"'
            .' src="https://www.youtube.com/embed/_0LMiaqUtk4?si=53rio21HZ6G_Zn4V"'
            .' title="YouTube video player" frameborder="0"'
            .' allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"'
            .' referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>';
    }
    $text=static fn($e)=>trim(preg_replace('/\s+/u',' ',$e->textContent));
    // Suppress the old site's embedded masthead only when the original signature still matches.
    if ($slug==='team-2-876' && ($nodes[0]->nodeName??'')==='h5'
        && str_starts_with($text($nodes[0]),'WA +62') && ($nodes[1]->nodeName??'')==='h5'
        && ($nodes[2]->nodeName??'')==='img' && ($nodes[3]->nodeName??'')==='h2'
        && $text($nodes[3])==='TEAMS') {
        return implode('',array_map(fn($e)=>$doc->saveHTML($e),array_slice($nodes,4)));
    }
    if (in_array($slug,['who-we-are-about','elementor-792','who-we-are-151'],true)) {
        if (($nodes[0]->nodeName??'')!=='h5' || !str_contains($text($nodes[0]),'WhatsApp')) return $body;
        foreach ($nodes as $i=>$n) {
            if ($n->nodeName==='h2' && $text($n)==='CONTACT' && $i>7 && $nodes[$i-1]->nodeName==='img') {
                $first=$slug==='elementor-792'?6:3;
                if ($nodes[$first]->nodeName!==($slug==='who-we-are-151'?'figure':'img')) return $body;
                if ($slug==='who-we-are-about') $nodes[$first]->setAttribute('class','sc-director');
                return implode('',array_map(fn($e)=>$doc->saveHTML($e),array_slice($nodes,$first,$i-1-$first)));
            }
        }
        return $body;
    }
    if ($slug==='team-3') {
        foreach ($nodes as $i=>$n) {
            if ($text($n)==='Recents Activities') {
                $nodes=array_slice($nodes,3,$i-3);
                break;
            }
        }
    }
    $groups=[];
    $section=-1;
    for ($i=0;$i<count($nodes);$i++) {
        $node=$nodes[$i];
        if ($node->nodeName==='h3') {
            $groups[++$section]=['heading'=>$text($node),'members'=>[]];
            continue;
        }
        if ($section<0 || $node->nodeName!=='img' || ($nodes[$i+1]->nodeName??'')!=='h2') return $body;
        $photo=$node->getAttribute('src');
        $name=$text($nodes[++$i]);
        $role=($nodes[$i+1]->nodeName??'')==='p'?$text($nodes[++$i]):'';
        $groups[$section]['members'][$photo.'|'.$name]=[$photo,$name,$role];
    }
    if (!$groups) return $body;
    $profiles=json_decode(file_get_contents(__DIR__.'/profiles.json'),true)??[];
    $sinta=['SINTA','/static/img/2025/11/wp-3468-brand_sinta-1.webp'];
    $sites=[
        'www.scopus.com'=>['Scopus','/static/img/2022/05/wp-1759-scopus.png'],
        'orcid.org'=>['ORCID','/static/img/2025/11/wp-3467-orcid_id-1.webp'],
        'sinta3.kemdikbud.go.id'=>$sinta,
        'sinta.kemdiktisaintek.go.id'=>$sinta,
        'www.linkedin.com'=>['LinkedIn','/views/themes/sccr/assets/linkedin.svg'],
    ];
    ob_start();
    foreach ($groups as $group):
        $members = array_values($group['members']);
        $standalone = $slug === 'team-2' && count($members) === 1
            && $group['heading'] === $members[0][1];
        $founder = $slug === 'team-2' && count($members) === 1 && $group['heading'] === 'FOUNDER AND COMMISSIONER';
        $isRoster = $slug === 'team-2' && ($group['heading'] === 'SCCR RESEARCHER STAFF' || $standalone || $founder);
        $heading = $standalone ? $members[0][2] : $group['heading'];
    ?>
    <section class="sc-team">
    <?php if ($heading !== ''): ?>
      <h2<?= $isRoster ? ' class="sc-team-role"' : '' ?>><?=sc_e($heading)?></h2>
    <?php endif ?>
    <div class="sc-portraits<?= $isRoster ? ' sc-roster' : ' sc-count-' . count($members) ?><?= $standalone ? ' sc-standalone-profile' : '' ?><?= $founder ? ' sc-founder-profile' : '' ?>">
    <?php foreach ($group['members'] as [$photo,$name,$role]): ?>
      <button type="button" class="sc-person" aria-haspopup="dialog" aria-controls="sc-profile">
       <?php if ($isRoster): ?><span class="sc-portrait-frame"><?php endif ?>
       <img src="<?=sc_e($photo)?>" alt="" loading="lazy">
       <?php if ($isRoster): ?>
        <span class="sc-portrait-hover" aria-hidden="true">
         <b><?=sc_e($name)?></b><em><?=sc_e($role)?></em>
        </span>
       </span>
       <?php endif ?>
       <span><strong><?=sc_e($name)?></strong><small><?=sc_e($role)?></small></span>
      </button>
      <template><?php foreach ($profiles[$name]??[] as $host=>$href):
        if(!isset($sites[$host]) || !str_starts_with($href,'https://'.$host.'/')) continue;
        [$label,$icon]=$sites[$host]; ?>
        <a class="sc-profile-link" href="<?=sc_e($href)?>" aria-label="<?=sc_e($label)?>" title="<?=sc_e($label)?>" rel="noopener" target="_blank">
          <img src="<?=sc_e($icon)?>" alt="" width="26" height="26" decoding="async">
        </a>
      <?php endforeach ?></template>
    <?php endforeach ?>
    </div></section>
    <?php endforeach ?>
    <dialog id="sc-profile" aria-labelledby="sc-profile-name">
      <form method="dialog"><button aria-label="Close profile" autofocus>×</button></form>
      <div class="sc-profile-portrait"><img alt=""></div>
      <div class="sc-profile-details"><h2 id="sc-profile-name"></h2><p></p><nav aria-label="Profiles"></nav></div>
    </dialog>
    <?php return ob_get_clean();
}

// Lay out the current introduction when the imported portrait and four paragraphs are present.
function sc_who_we_are_sections(string $html): ?array {
    $doc = new DOMDocument();
    $doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $nodes = iterator_to_array((new DOMXPath($doc))->query('/html/body/*'));
    if (array_map(static fn(DOMElement $node): string => $node->tagName, $nodes) !== ['img', 'p', 'p', 'p', 'p']) {
        return null;
    }
    $nodes[0]->removeAttribute('class');
    $nodes[0]->removeAttribute('loading');
    $names = ['portrait', 'intro', 'education', 'legal', 'leadership'];
    return array_combine($names, array_map(static fn(DOMElement $node): string => $doc->saveHTML($node), $nodes));
}
