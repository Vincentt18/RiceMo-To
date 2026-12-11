(() => {
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

  document.querySelectorAll('[data-testimonial-carousel]').forEach((carousel) => {
    const root = carousel.closest('.testimonial-card-wrap');
    const controls = root?.querySelector('[data-testimonial-controls]');
    const slides = [...carousel.querySelectorAll('[data-testimonial-slide]')];
    const dots = [...(controls?.querySelectorAll('[data-testimonial-dot]') || [])];
    const currentCount = controls?.querySelector('[data-testimonial-current]');
    const totalCount = controls?.querySelector('[data-testimonial-total]');
    const countLiveRegion = controls?.querySelector('.testimonial-count');
    if (!root || !controls || slides.length < 2 || dots.length !== slides.length) return;

    let activeIndex = slides.findIndex((slide) => slide.classList.contains('is-active'));
    let intervalId = null;
    if (activeIndex < 0) activeIndex = 0;

    const stopRotation = () => {
      window.clearInterval(intervalId);
      intervalId = null;
    };

    const startRotation = () => {
      stopRotation();
      if (reducedMotion.matches || document.hidden || root.matches(':hover') || root.contains(document.activeElement)) return;
      countLiveRegion?.setAttribute('aria-live', 'off');
      intervalId = window.setInterval(() => showSlide(activeIndex + 1), 6000);
    };

    const showSlide = (requestedIndex, moveFocus = false) => {
      activeIndex = (requestedIndex + slides.length) % slides.length;
      slides.forEach((slide, index) => {
        const active = index === activeIndex;
        slide.classList.toggle('is-active', active);
        slide.setAttribute('aria-hidden', String(!active));
        slide.inert = !active;
        dots[index].setAttribute('aria-pressed', String(active));
        dots[index].tabIndex = active ? 0 : -1;
      });
      if (currentCount) currentCount.textContent = String(activeIndex + 1);
      if (totalCount) totalCount.textContent = String(slides.length);
      if (moveFocus) dots[activeIndex].focus();
    };

    controls.addEventListener('click', (event) => {
      const button = event.target instanceof Element ? event.target.closest('button') : null;
      if (!button || !controls.contains(button)) return;
      if (button.matches('[data-testimonial-previous]')) showSlide(activeIndex - 1);
      else if (button.matches('[data-testimonial-next]')) showSlide(activeIndex + 1);
      else if (button.hasAttribute('data-testimonial-dot')) showSlide(Number(button.dataset.testimonialDot));
      else return;
      countLiveRegion?.setAttribute('aria-live', 'polite');
      startRotation();
    });

    controls.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        event.preventDefault();
        showSlide(activeIndex + 1, true);
      } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        event.preventDefault();
        showSlide(activeIndex - 1, true);
      } else if (event.key === 'Home') {
        event.preventDefault();
        showSlide(0, true);
      } else if (event.key === 'End') {
        event.preventDefault();
        showSlide(slides.length - 1, true);
      } else {
        return;
      }
      countLiveRegion?.setAttribute('aria-live', 'polite');
      startRotation();
    });

    root.addEventListener('mouseenter', stopRotation);
    root.addEventListener('mouseleave', startRotation);
    root.addEventListener('focusin', stopRotation);
    root.addEventListener('focusout', (event) => {
      if (!root.contains(event.relatedTarget)) startRotation();
    });
    document.addEventListener('visibilitychange', () => {
      if (document.hidden) stopRotation();
      else startRotation();
    });
    reducedMotion.addEventListener?.('change', startRotation);

    showSlide(activeIndex);
    startRotation();
  });
})();
