(() => {
  const carousel = document.querySelector('[data-about-carousel]');
  if (!carousel) return;

  const slides = Array.from(carousel.querySelectorAll('[data-about-slide]'));
  const dots = Array.from(carousel.querySelectorAll('[data-about-go-to]'));
  const caption = carousel.querySelector('[data-about-caption]');
  const count = carousel.querySelector('[data-about-count]');
  const previous = carousel.querySelector('[data-about-previous]');
  const next = carousel.querySelector('[data-about-next]');

  if (slides.length < 2 || dots.length !== slides.length || !caption || !count || !previous || !next) return;

  let activeIndex = 0;

  const showSlide = (index) => {
    activeIndex = (index + slides.length) % slides.length;

    slides.forEach((slide, slideIndex) => {
      const isActive = slideIndex === activeIndex;
      slide.classList.toggle('is-active', isActive);
      slide.setAttribute('aria-hidden', String(!isActive));
      dots[slideIndex].setAttribute('aria-current', String(isActive));
    });

    caption.textContent = slides[activeIndex].dataset.caption || '';
    count.textContent = `${String(activeIndex + 1).padStart(2, '0')} / ${String(slides.length).padStart(2, '0')}`;
  };

  previous.addEventListener('click', () => showSlide(activeIndex - 1));
  next.addEventListener('click', () => showSlide(activeIndex + 1));
  dots.forEach((dot, index) => dot.addEventListener('click', () => showSlide(index)));
})();
