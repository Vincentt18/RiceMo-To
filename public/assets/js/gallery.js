(() => {
  const root = document.querySelector("[data-polaroid-carousel]");
  if (!root) return;

  const cards = Array.from(root.querySelectorAll("[data-polaroid-card]"));
  const autoplayDelay = 4500;
  const path = root.querySelector("[data-polaroid-string-path]");
  const title = root.querySelector("[data-polaroid-title]");
  const caption = root.querySelector("[data-polaroid-caption]");
  const currentCount = root.querySelector("[data-polaroid-current]");
  const liveRegion = root.querySelector("[data-polaroid-live]");
  const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)");

  if (!cards.length || !path || !title || !caption || !currentCount || !liveRegion) return;

  const state = {
    width: root.clientWidth,
    height: root.clientHeight,
    cardWidth: 250,
    spacing: 270,
    offset: 0,
    velocity: 0,
    target: 0,
    angles: cards.map(() => 0),
    angularVelocities: cards.map(() => 0),
  };
  const drag = { pointerId: null, startX: 0, startOffset: 0, lastX: 0, lastTime: 0, velocity: 0, moved: false };
  let activeIndex = 0;
  let frameId = 0;
  let previousFrameTime = performance.now();
  let isVisible = false;
  let suppressClick = false;
  let autoplayTimer = 0;

  const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
  const nearest = (offset) => clamp(Math.round(offset / state.spacing), 0, cards.length - 1);
  const stringY = (x, width, baseY, sag) => {
    const t = clamp(x / width, 0, 1);
    return baseY + 4 * sag * t * (1 - t);
  };

  const setActive = (index) => {
    if (activeIndex === index) return;
    activeIndex = index;
    cards.forEach((card, cardIndex) => {
      const active = cardIndex === index;
      card.setAttribute("aria-pressed", String(active));
      card.tabIndex = active ? 0 : -1;
    });

    const image = cards[index].querySelector("img");
    const label = image.alt;
    title.textContent = cards[index].dataset.title || label;
    caption.textContent = cards[index].dataset.caption || "";
    currentCount.textContent = String(index + 1).padStart(2, "0");
    liveRegion.textContent = `Photo ${index + 1} of ${cards.length}: ${title.textContent}. ${caption.textContent}`;
  };

  const setSize = () => {
    const bounds = root.getBoundingClientRect();
    state.width = bounds.width;
    state.height = bounds.height;
    state.cardWidth = Math.round(Math.max(145, Math.min(290, bounds.width * 0.38, bounds.height * 0.42)));
    state.spacing = state.cardWidth * 1.08;
    state.target = activeIndex * state.spacing;
    state.offset = state.target;
    state.velocity = 0;
  };

  const render = (now) => {
    frameId = 0;
    if (!isVisible) return;

    const dt = Math.min(0.033, Math.max(0.001, (now - previousFrameTime) / 1000));
    previousFrameTime = now;
    const { width, height, cardWidth, spacing } = state;
    const baseY = Math.max(48, height * 0.19);
    const sag = Math.min(54, height * 0.075);
    const before = state.offset;
    const damping = 2 * Math.sqrt(70);
    const acceleration = 70 * (state.target - state.offset) - damping * state.velocity;
    state.velocity += acceleration * dt;
    state.offset += state.velocity * dt;
    const lineVelocity = -(state.offset - before) / dt;
    const selected = nearest(state.offset);

    cards.forEach((card, index) => {
      const x = width / 2 + index * spacing - state.offset;
      if (x < -cardWidth * 1.5 || x > width + cardWidth * 1.5) {
        card.style.visibility = "hidden";
        return;
      }

      card.style.visibility = "visible";
      let angle = state.angles[index];
      let angularVelocity = state.angularVelocities[index];
      const swing = reducedMotion.matches ? 0 : 1;
      angularVelocity += (-38 * angle - 4.2 * angularVelocity + lineVelocity * 0.0034 * swing) * dt;
      if (swing) angle += Math.sin(now / 1300 + index * 1.7) * 0.0009 * swing;
      angle = clamp(angle + angularVelocity * dt, -0.6, 0.6);
      state.angles[index] = angle;
      state.angularVelocities[index] = angularVelocity;
      const y = stringY(x, width, baseY, sag) - 6;

      card.style.width = `${cardWidth}px`;
      card.style.transform = `translate(${(x - cardWidth / 2).toFixed(1)}px, ${y.toFixed(1)}px) rotate(${angle.toFixed(4)}rad)`;
      card.style.zIndex = String(index === selected ? cards.length + 1 : cards.length - Math.abs(index - selected));
    });

    path.setAttribute("d", `M0 ${baseY} Q${width / 2} ${baseY + 2 * sag} ${width} ${baseY}`);
    if (selected !== activeIndex) setActive(selected);
    frameId = window.requestAnimationFrame(render);
  };

  const clearAutoplay = () => {
    if (!autoplayTimer) return;
    window.clearTimeout(autoplayTimer);
    autoplayTimer = 0;
  };

  const scheduleAutoplay = () => {
    clearAutoplay();
    if (!isVisible || document.hidden || drag.pointerId !== null) return;
    autoplayTimer = window.setTimeout(() => {
      autoplayTimer = 0;
      goTo(activeIndex >= cards.length - 1 ? 0 : activeIndex + 1);
    }, autoplayDelay);
  };

  const goTo = (index) => {
    state.target = clamp(index, 0, cards.length - 1) * state.spacing;
    scheduleAutoplay();
  };

  const step = (direction) => goTo(activeIndex + direction);

  const onPointerDown = (event) => {
    if (event.button !== 0 || event.target.closest(".polaroid-controls")) return;
    clearAutoplay();
    drag.pointerId = event.pointerId;
    drag.startX = event.clientX;
    drag.startOffset = state.offset;
    drag.lastX = event.clientX;
    drag.lastTime = event.timeStamp;
    drag.velocity = 0;
    drag.moved = false;
  };

  const onPointerMove = (event) => {
    if (drag.pointerId !== event.pointerId) return;
    const distance = event.clientX - drag.startX;
    if (!drag.moved && Math.abs(distance) > 5) {
      drag.moved = true;
      root.dataset.drag = "1";
      root.setPointerCapture(event.pointerId);
    }
    if (!drag.moved) return;

    event.preventDefault();
    const elapsed = Math.max(1, event.timeStamp - drag.lastTime);
    drag.velocity = 0.7 * ((event.clientX - drag.lastX) / elapsed) + 0.3 * drag.velocity;
    drag.lastX = event.clientX;
    drag.lastTime = event.timeStamp;

    const maxOffset = (cards.length - 1) * state.spacing;
    let offset = drag.startOffset - distance;
    if (offset < 0) offset *= 0.35;
    if (offset > maxOffset) offset = maxOffset + (offset - maxOffset) * 0.35;
    state.offset = offset;
    state.velocity = 0;
  };

  const onPointerUp = (event) => {
    if (drag.pointerId !== event.pointerId) return;
    const didMove = drag.moved;
    const dragVelocity = drag.velocity;
    drag.pointerId = null;
    drag.moved = false;
    root.dataset.drag = "0";
    scheduleAutoplay();
    if (!didMove) return;

    suppressClick = true;
    window.setTimeout(() => {
      suppressClick = false;
    }, 0);
    state.velocity = -dragVelocity * 1000;
    goTo(nearest(state.offset - dragVelocity * 180));
  };

  root.addEventListener("pointerdown", onPointerDown);
  root.addEventListener("pointermove", onPointerMove);
  root.addEventListener("pointerup", onPointerUp);
  root.addEventListener("pointercancel", onPointerUp);
  root.addEventListener("keydown", (event) => {
    if (event.target.closest("[data-polaroid-card], .polaroid-controls")) return;
    if (event.key === "ArrowRight") step(1);
    else if (event.key === "ArrowLeft") step(-1);
    else return;
    event.preventDefault();
    cards[activeIndex].focus();
  });
  root.addEventListener("click", (event) => {
    if (!suppressClick) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    suppressClick = false;
  }, true);

  cards.forEach((card, index) => {
    card.addEventListener("click", () => goTo(index));
    card.addEventListener("keydown", (event) => {
      let nextIndex;
      if (event.key === "ArrowRight") nextIndex = Math.min(index + 1, cards.length - 1);
      else if (event.key === "ArrowLeft") nextIndex = Math.max(index - 1, 0);
      else if (event.key === "Home") nextIndex = 0;
      else if (event.key === "End") nextIndex = cards.length - 1;
      else return;

      event.preventDefault();
      goTo(nextIndex);
      cards[nextIndex].focus();
    });
  });

  root.querySelector("[data-polaroid-previous]")?.addEventListener("click", () => step(-1));
  root.querySelector("[data-polaroid-next]")?.addEventListener("click", () => step(1));

  const resizeObserver = new ResizeObserver(setSize);
  resizeObserver.observe(root);
  setSize();

  const observer = new IntersectionObserver(([entry]) => {
    isVisible = entry.isIntersecting;
    if (isVisible && !frameId) {
      previousFrameTime = performance.now();
      frameId = window.requestAnimationFrame(render);
    } else if (!isVisible && frameId) {
      window.cancelAnimationFrame(frameId);
      frameId = 0;
    }
    if (isVisible) scheduleAutoplay();
    else clearAutoplay();
  });
  observer.observe(root);

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) clearAutoplay();
    else scheduleAutoplay();
  });

  window.addEventListener("pagehide", () => {
    clearAutoplay();
    observer.disconnect();
    resizeObserver.disconnect();
    if (frameId) window.cancelAnimationFrame(frameId);
  }, { once: true });

  setActive(0);
})();
