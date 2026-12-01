// "More" menus on table rows (details.row-menu): the menu floats above the page instead of growing the table's scroll
// box, opens below its button when there is room and above it when there is not, and follows the button on scroll.
(() => {
  'use strict';
  const GAP = 6, EDGE = 8;

  function place(menu) {
    const pop = menu.querySelector('.row-menu-pop');
    const button = menu.querySelector('summary');
    if (!pop || !button) return;
    pop.classList.add('is-floating');
    pop.style.maxHeight = (window.innerHeight - EDGE * 2) + 'px';
    const r = button.getBoundingClientRect();
    const h = pop.offsetHeight, w = pop.offsetWidth;
    const below = r.bottom + GAP, above = r.top - GAP - h;
    let top;
    if (below + h <= window.innerHeight - EDGE) top = below;                   // fits below the button
    else if (above >= EDGE) top = above;                                       // fits above it
    else top = Math.max(EDGE, window.innerHeight - EDGE - h);                  // neither: as much as fits, on screen
    const left = Math.min(Math.max(EDGE, r.right - w), window.innerWidth - EDGE - w);
    pop.style.top = top + 'px';
    pop.style.left = left + 'px';
    pop.classList.toggle('opens-up', top < r.top);
  }

  const openMenus = () => [...document.querySelectorAll('details.row-menu[open]')];

  // toggle does not bubble, so listen while it travels down
  document.addEventListener('toggle', event => {
    const menu = event.target;
    if (!(menu instanceof HTMLDetailsElement) || !menu.classList.contains('row-menu') || !menu.open) return;
    openMenus().forEach(other => { if (other !== menu) other.open = false; });  // one menu at a time
    place(menu);
  }, true);

  const follow = () => openMenus().forEach(place);
  window.addEventListener('scroll', follow, true);
  window.addEventListener('resize', follow);

  document.addEventListener('click', event => {
    openMenus().forEach(menu => { if (!menu.contains(event.target)) menu.open = false; });
  });
  document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    openMenus().forEach(menu => { menu.open = false; menu.querySelector('summary')?.focus(); });
  });
})();
