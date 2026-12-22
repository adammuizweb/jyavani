(() => {
  const dialog = document.querySelector('#sc-profile');
  if (!dialog) return;
  const portrait = dialog.querySelector('.sc-profile-portrait');
  const portraitImage = portrait.querySelector('img');
  document.querySelectorAll('.sc-person').forEach(person => {
    person.addEventListener('click', () => {
      portrait.classList.toggle('sc-roster-photo', person.querySelector('.sc-portrait-frame') !== null);
      portraitImage.src = person.querySelector('img').src;
      dialog.querySelector('h2').textContent = person.querySelector('strong').textContent;
      dialog.querySelector('p').textContent = person.querySelector('small').textContent;
      dialog.querySelector('nav').replaceChildren(person.nextElementSibling.content.cloneNode(true));
      dialog.showModal();
    });
  });
  dialog.addEventListener('click', e => {
    if (e.target === dialog) dialog.close();
  });
})();
