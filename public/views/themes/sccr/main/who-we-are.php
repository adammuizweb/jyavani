<?php
if (!defined('PUBLIC_PATH')) return;
?>
<article class="sc-about" lang="id">
    <header class="sc-about-hero">
        <h1 lang="en"><?php if (strcasecmp(trim($title), 'Who We Are') === 0): ?>Who<br>We Are<?php else: ?><?=sc_e($title)?><?php endif ?></h1>
        <figure class="sc-about-portrait">
            <?=$aboutSections['portrait']?>
            <figcaption class="sr-only">Prof. Dr. dr. Agung Putra, M.Si.Med.</figcaption>
        </figure>
        <div class="sc-about-intro">
            <?=$aboutSections['intro']?>
            <nav class="sc-about-links" aria-label="Jelajahi SCCR">
                <a href="/company-profile/" lang="en">Company Profile</a>
                <a href="/team-2/">Tim SCCR</a>
            </nav>
        </div>
    </header>

    <section class="sc-about-legal" aria-labelledby="sc-about-standard">
        <a class="sc-about-document" href="/static/files/legal/sertifikat-cpob-sccr.pdf" aria-label="Buka PDF sertifikat CPOB SCCR">
            <img src="/views/themes/sccr/assets/cpob-certificate-cover.webp" width="806" height="1140" loading="lazy" alt="Halaman pertama sertifikat CPOB SCCR Indonesia">
        </a>
        <div class="sc-about-standard">
            <h2 id="sc-about-standard"><strong>CPOB</strong> <span lang="en">Certified –<br> Standards</span></h2>
            <div class="sc-about-legal-copy">
                <?=$aboutSections['legal']?>
                <a href="/legal/">Lihat dokumen legalitas <span aria-hidden="true">→</span></a>
            </div>
        </div>
    </section>

    <section class="sc-about-research" aria-labelledby="sc-about-research-title">
        <h2 id="sc-about-research-title">Membangun Masa Depan melalui Riset, Pendidikan, dan Kolaborasi</h2>
        <div class="sc-about-story">
            <section aria-labelledby="sc-about-education">
                <h3 id="sc-about-education">Riset dan Pendidikan</h3>
                <?=$aboutSections['education']?>
            </section>
            <section aria-labelledby="sc-about-leadership">
                <h3 id="sc-about-leadership">Kepemimpinan dan kolaborasi</h3>
                <?=$aboutSections['leadership']?>
            </section>
        </div>
    </section>
</article>
