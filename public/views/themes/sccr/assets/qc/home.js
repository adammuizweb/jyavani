(() => {
  const pictures = [...document.querySelectorAll('.sc-pictures img')];
  const controls = document.querySelector('.sc-slide-controls');
  if (!controls || pictures.length < 2) return;
  let active = 0;
  controls.hidden = false;
  function advance(step) {
    active = (active + step + pictures.length) % pictures.length;
    pictures.forEach((img, i) => {img.hidden = i !== active;});
    controls.querySelector('.sc-number').textContent = String(active + 1).padStart(2,'0');
    controls.style.setProperty('--amount', (active + 1) / pictures.length * 100 + '%');
  }
  controls.querySelectorAll('button').forEach((btn, i) => btn.onclick = () => advance(i ? 1 : -1));
  advance(0);
})();
