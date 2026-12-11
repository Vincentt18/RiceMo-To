(() => {
  if (!window.gsap) return;
  if (window.ScrollTrigger) gsap.registerPlugin(ScrollTrigger);
  if (window.ScrollTrigger) {
    gsap.utils.toArray('[data-reveal]').forEach((el) => gsap.from(el, {
      y: 24, opacity: 0, duration: .6, ease: 'power2.out',
      onComplete: () => { if (el.matches('.featured-dish, .food-card, .service-card')) gsap.set(el, { clearProps: 'transform,opacity' }); },
      scrollTrigger: { trigger: el, start: 'top 88%', once: true }
    }));
  }
  document.querySelectorAll('.primary-button:not([data-customize-item])').forEach((button) => {
    button.addEventListener('mouseenter', () => gsap.to(button, { y: -2, duration: .18 }));
    button.addEventListener('mouseleave', () => gsap.to(button, { y: 0, duration: .18 }));
  });
})();
