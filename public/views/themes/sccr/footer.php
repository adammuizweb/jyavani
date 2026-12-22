<?php if (!defined('PUBLIC_PATH')) exit;
$footerLogo=theme_mod('logo')?:'/static/img/2026/12/logo-sccr-square-9de9594d.png';
$wa='https://wa.me/'.preg_replace('/\D/','',sc_contact('phone3'));
$copyright=theme_mod('footer_text','Stem Cell and Cancer Research Indonesia | www.sccr.id | {year}');
$copyright=str_replace('{year}',date('Y'),preg_replace('/\b2024\s*$/','{year}',$copyright));
?>
<section class="sccr-ft" aria-label="Contact" id="sccr-contact" tabindex="-1">
  <div class="sccr-ft-container">
    <div class="footer-col footer-logo">
      <?php if ($about=sc_zone('footer','about')): echo $about; else: ?>
        <a href="/"><img src="<?=sc_e($footerLogo)?>" width="200" height="132" loading="lazy" alt="SCCR Indonesia"></a>
        <p lang="id">SCCR Indonesia adalah laboratorium pengolahan sel punca (stem cell) yang telah memperoleh sertifikat Cara Pembuatan Obat yang Baik (CPOB) dari Badan Pengawas Obat dan Makanan (BPOM), dengan nomor sertifikat <a href="/legal/">PW-S.01.04.1.3.333.03.25-0034</a>.</p>
      <?php endif ?>
    </div>
    <div class="footer-col footer-contact">
      <?php if ($contact=sc_zone('footer','contact')): echo $contact; else: ?>
        <h3>Contact</h3>
        <?php $address=trim((string)theme_mod('address',"Jalan Kol. R.W. Sugiarto – RT 02/RW 05 – Kel. Nongkosawit\nKec. Gunung Pati, Kota Semarang (50224)\nJawa Tengah, Indonesia")); ?>
        <p><?=nl2br(sc_e($address),false)?></p>
        <p class="sc-footer-direct"><a href="mailto:<?=sc_contact('email')?>"><?=sc_contact('email')?></a><a href="<?=sc_e($wa)?>"><?=sc_contact('phone3')?></a></p>
      <?php endif ?>
      <?php if ($social=sc_zone('footer','social')): echo $social; else: ?>
        <nav class="sc-footer-social" aria-label="Media sosial SCCR">
          <?php foreach ([
              ['Instagram','instagram-fill','https://www.instagram.com/sccr.id/'],
              ['TikTok','tiktok-fill','https://www.tiktok.com/@sccr.id'],
              ['Threads','threads-fill','https://www.threads.com/@sccr.id'],
              ['YouTube','youtube-outlined','https://www.youtube.com/@sccrindonesia'],
          ] as [$label,$icon,$href]): ?>
            <a href="<?=sc_e($href)?>" aria-label="<?=sc_e($label)?>"><svg aria-hidden="true" width="24" height="24"><use href="/views/themes/sccr/assets/footer-social.svg#<?=sc_e($icon)?>"></use></svg></a>
          <?php endforeach ?>
        </nav>
      <?php endif ?>
    </div>
  </div>
</section>
<footer class="sccr-footer">
  <div class="footer-bottom">
    <?php if ($credit=sc_zone('footer','copyright')): echo $credit; else: ?>
      <?=sc_e($copyright)?> <span aria-hidden="true">|</span> <a href="https://sccr.id/privacy-policy/">Privacy Policy</a>
    <?php endif ?>
  </div>
</footer>
<?php if (!isset($GLOBALS["sc_inner_kind"])): ?><a class="pesanwhatsapp" href="<?=$wa?>" target="_blank" rel="noopener" aria-label="WhatsApp"><svg width="36" height="36" viewBox="0 0 32 32" fill="none"><path stroke="white" stroke-width="2" d="M3 29l2-7A13 13 0 1 1 10 27Z"/><path fill="white" d="M10 9q2-1 3 2l1 2-2 2q2 4 6 5l2-2 4 2q0 4-4 4Q10 22 8 13q0-3 2-4"/></svg></a>
<?php endif ?>
