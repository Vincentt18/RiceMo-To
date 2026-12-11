(() => {
  const root = document.documentElement;
  const body = document.body;
  const overlay = document.querySelector('[data-preloader]');
  let revealed = false;

  const revealHomepage = () => {
    if (!body || revealed) return;
    revealed = true;

    if (!root.classList.contains('home-entrance-enabled') || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      body.classList.add('loaded');
      return;
    }

    const animatedElements = [];
    const navigation = document.querySelector('.site-nav');
    if (navigation) {
      animatedElements.push(navigation);
    }

    const heroContent = [...document.querySelectorAll('[data-enter]')];
    heroContent.forEach((element) => {
      animatedElements.push(element);
    });

    const heroImage = document.querySelector('[data-hero-image]');
    if (heroImage) {
      animatedElements.push(heroImage);
      heroImage.querySelectorAll('[data-hero-badge]').forEach((badge, index) => {
        badge.classList.add(`entrance-badge-${index + 1}`);
        animatedElements.push(badge);
      });
    }

    animatedElements.forEach((element) => window.getComputedStyle(element));
    body.classList.add('loaded');
  };

  if (!overlay) {
    revealHomepage();
    return;
  }

  if (!root.classList.contains('preloader-active') || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    overlay.setAttribute('aria-hidden', 'true');
    overlay.style.pointerEvents = 'none';
    overlay.remove();
    revealHomepage();
    return;
  }

  const path = overlay.querySelector('[data-loading-path]');
  if (path) {
    const pathLength = path.getTotalLength();
    path.setAttribute('stroke-dasharray', String(pathLength));
    path.setAttribute('data-path-length', String(Math.ceil(pathLength)));
    path.classList.add('is-ready');
  }

  let removed = false;
  const removeOverlay = () => {
    if (removed) return;
    removed = true;
    overlay.setAttribute('aria-hidden', 'true');
    overlay.style.pointerEvents = 'none';
    root.classList.remove('preloader-active');
    overlay.remove();
    revealHomepage();
  };

  const revealTimer = window.setTimeout(() => {
    if (removed) return;
    removeOverlay();
  }, 3000);
  window.setTimeout(() => {
    window.clearTimeout(revealTimer);
    overlay.setAttribute('aria-hidden', 'true');
    overlay.classList.add('is-dismissing');
    overlay.addEventListener('transitionend', (event) => {
      if (event.target === overlay && event.propertyName === 'opacity') removeOverlay();
    }, { once: true });
    window.setTimeout(removeOverlay, 450);
  }, 1200);
})();
