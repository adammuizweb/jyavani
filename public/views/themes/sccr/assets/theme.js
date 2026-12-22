(() => {
  const nav = document.querySelector('#main-navigation');
  const burger = nav?.querySelector('.burger-menu-toggle');
  const menu = nav?.querySelector('.navigation-menu');
  const mobile = matchMedia('(max-width:992px)');
  function toggle(el, open) {
    const main = el === burger;
    el.setAttribute('aria-expanded', String(open));
    if (main) {
      menu.classList.toggle('menu-is-active', open);
      burger.classList.toggle('burger-is-active', open);
    } else {
      el.parentElement.classList.toggle('is-open', open);
      el.querySelector('.arrow')?.classList.toggle('arrow-is-open', open);
    }
  }
  function collapse() {
    nav?.querySelectorAll('[aria-expanded="true"]').forEach(el => toggle(el, false));
  }
  nav?.querySelectorAll('[aria-expanded]').forEach(el => {
    el.addEventListener('click', e => {
      e.preventDefault();
      const open = el.getAttribute('aria-expanded') !== 'true';
      if (el === burger) collapse();
      else el.closest('ul').querySelectorAll(':scope > li > [aria-expanded]').forEach(s => toggle(s,false));
      toggle(el,open);
    });
    if(el!==burger) el.parentElement.addEventListener('mouseleave',()=>{if(!mobile.matches) toggle(el,false);});
  });
  document.addEventListener('click', e => { if (!nav?.contains(e.target)) collapse(); });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && nav?.contains(document.activeElement)) {
      const btn = document.activeElement.closest('.is-open')?.querySelector('[aria-expanded]') || burger;
      toggle(btn,false); btn.focus();
    }
  });
  mobile.addEventListener('change',collapse);
  const categoryWave = document.querySelector('.sc-category-wave');
  const banner = categoryWave || document.querySelector('.sc-single')?.closest('.site-main');
  if (banner) {
    const motion = matchMedia('(min-width:993px) and (hover:hover) and (pointer:fine) and (prefers-reduced-motion:no-preference)');
    function resetWave() {
      banner.style.removeProperty('--sc-wave-x');
      banner.style.removeProperty('--sc-wave-y');
    }
    function moveWave(event) {
      if (event.pointerType !== 'mouse') return;
      // Category titles sit inside the banner. Single views use the main element's ::before.
      if (!categoryWave && event.target !== banner) return;
      const rect = banner.getBoundingClientRect();
      const height = categoryWave ? rect.height : parseFloat(getComputedStyle(banner, '::before').height);
      const y = (event.clientY - rect.top) / height;
      if (!height || y < 0 || y > 1) return resetWave();
      const x = (event.clientX - rect.left) / rect.width;
      banner.style.setProperty('--sc-wave-x', (0.5 - x) * 28 + 'px');
      banner.style.setProperty('--sc-wave-y', (0.5 - y) * 6 + 'px');
    }
    function syncWave() {
      resetWave();
      const listen = motion.matches ? 'addEventListener' : 'removeEventListener';
      banner[listen]('pointermove', moveWave);
      banner[listen](categoryWave ? 'pointerleave' : 'pointerout', resetWave);
      window[listen]('scroll', resetWave, {passive:true});
    }
    syncWave();
    motion.addEventListener('change', syncWave);
  }
  const reduced = matchMedia('(prefers-reduced-motion:reduce)').matches;
  const hero = document.querySelector('#sliderold-sccr');
  if (!hero) return;
  const slides = hero.querySelector('.sliderold-sccr-slides');
  let index = 0, start;
  const dots = [...slides.children].map((slide,n) => {
    const dot = document.createElement('button');
    dot.className = 'sliderold-sccr-dot';
    dot.setAttribute('aria-label','Slide '+(n+1));
    dot.onclick = () => go(n);
    hero.querySelector('.sliderold-sccr-dots').append(dot);
    return dot;
  });
  function go(n) {
    index = (n+dots.length)%dots.length;
    slides.style.transform = 'translateX(-'+index*100+'%)';
    dots.forEach((d,i) => {
      d.classList.toggle('sliderold-sccr-active',i===index);
      d.setAttribute('aria-pressed',String(i===index));
      slides.children[i].setAttribute('aria-hidden',String(i!==index));
    });
  }
  go(0);
  hero.querySelector('.sliderold-sccr-next').onclick=()=>go(index+1);
  hero.querySelector('.sliderold-sccr-prev').onclick=()=>go(index-1);
  slides.ondragstart=()=>false;
  slides.onpointerdown=e=>{start=e.clientX;slides.setPointerCapture(e.pointerId);};
  slides.onpointerup=e=>{if(Math.abs(e.clientX-start)>40)go(index+(e.clientX<start?1:-1));};
  let paused = reduced;
  const rotate = document.createElement('button');
  rotate.className = 'sc-rotate';
  rotate.type = 'button';
  function setRotation(stop) {
    paused = stop;
    rotate.dataset.paused = String(stop);
    rotate.setAttribute('aria-label', stop ? 'Play slideshow' : 'Pause slideshow');
  }
  setRotation(paused);
  rotate.onclick = () => setRotation(!paused);
  hero.querySelector('.sliderold-sccr-dots').append(rotate);
  setInterval(() => {
    if (!paused && !document.hidden && (!hero.matches(':hover') || rotate.matches(':hover')) &&
        (!hero.matches(':focus-within') || document.activeElement === rotate)) go(index+1);
  },5000);
  function logos() {
    if (typeof window.Swiper !== 'function' || !document.querySelector('.myLogoSlider')) return;
    new window.Swiper('.myLogoSlider',{loop:true,speed:reduced?0:600,slidesPerView:2,slidesPerGroup:2,spaceBetween:16,
      autoplay:reduced?false:{delay:2500,pauseOnMouseEnter:true,disableOnInteraction:false},
      navigation:{nextEl:'.myLogoSlider .swiper-button-next',prevEl:'.myLogoSlider .swiper-button-prev'},
      pagination:{el:'.myLogoSlider .swiper-pagination',clickable:true},
      breakpoints:{576:{slidesPerView:3,slidesPerGroup:3,spaceBetween:20},768:{slidesPerView:4,slidesPerGroup:4,spaceBetween:24}}});
  }
  if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',logos); else logos();
  if (!reduced && 'IntersectionObserver' in window) {
    // Keep content visible without scripting and animate each block once on entry.
    const reveal = new IntersectionObserver(entries => {
      entries.forEach(entry => {
        if (!entry.isIntersecting) return;
        entry.target.classList.remove('sc-await-entry');
        reveal.unobserve(entry.target);
      });
    });
    document.querySelectorAll('.sccrprofile-image-box, .sccrgd-section, .countsccr-item').forEach(el => {
      if (el.getBoundingClientRect().top >= innerHeight) {
        el.classList.add('sc-await-entry');
        reveal.observe(el);
      }
    });
    const observer = new IntersectionObserver(rows=>rows.forEach(row=>{
      if(!row.isIntersecting)return;
      observer.unobserve(row.target);
      const end=Number(row.target.textContent.replaceAll(',',''));
      if(!Number.isFinite(end))return;
      const start=performance.now();
      function tick(time){
        const t=Math.min(1,Math.max(0,(time-start)/1500));
        row.target.textContent=Math.round(end*(1-(1-t)**3)).toLocaleString('en-US');
        if(t<1)requestAnimationFrame(tick);
      }
      requestAnimationFrame(tick);
    }));
    document.querySelectorAll('.countsccr-number').forEach(el=>observer.observe(el));
  }
})();


/* Sticky navigation scroll behavior. Keep it available while the menu or keyboard focus is active. */
(() => {
  const nav = document.querySelector('#main-navigation');
  if (!nav) return;
  const menu = nav.querySelector('.navigation-menu');
  let lastY = Math.max(0, window.scrollY || 0);
  let pending = false;
  const show = () => nav.classList.remove('nav-is-hidden');
  const hide = () => {
    if (menu?.classList.contains('menu-is-active') || nav.querySelector('[aria-expanded="true"]')) {
      show();
      return;
    }
    nav.classList.add('nav-is-hidden');
  };
  const update = () => {
    pending = false;
    const currentY = Math.max(0, window.scrollY || 0);
    if (currentY <= nav.offsetHeight || currentY < lastY - 4) show();
    else if (currentY > lastY + 4) hide();
    lastY = currentY;
  };
  const onScroll = () => {
    if (pending) return;
    pending = true;
    window.requestAnimationFrame(update);
  };
  window.addEventListener('scroll', onScroll, { passive: true });
  nav.addEventListener('focusin', show);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      lastY = Math.max(0, window.scrollY || 0);
      show();
    }
  });
})();
