(() => {
  const firstQuestionPanel = [...document.querySelectorAll('[data-faq-category]')]
    .find((panel) => panel.querySelector('[data-faq-item]'));
  if (firstQuestionPanel) {
    firstQuestionPanel.hidden = false;
    firstQuestionPanel.inert = false;
    firstQuestionPanel.setAttribute('aria-hidden', 'false');
  }

  const tabList = document.querySelector('[data-faq-tabs]');
  if (!tabList || !firstQuestionPanel) return;

  const tabs = [...tabList.querySelectorAll('[data-faq-tab]')];
  const panels = tabs.map((tab) => document.getElementById(tab.getAttribute('aria-controls')));
  if (!tabs.length || panels.some((panel) => !panel)) return;
  const fallbackIndex = panels.findIndex((panel) => panel.querySelector('[data-faq-item]'));
  if (fallbackIndex < 0) return;

  const activateTab = (activeIndex, moveFocus = false) => {
    if (!Number.isInteger(activeIndex) || !panels[activeIndex]?.querySelector('[data-faq-item]')) {
      activeIndex = fallbackIndex;
    }

    tabs.forEach((tab, index) => {
      const active = index === activeIndex;
      const panel = panels[index];
      tab.setAttribute('aria-selected', String(active));
      tab.tabIndex = active ? 0 : -1;
      panel.hidden = !active;
      panel.inert = !active;
      panel.setAttribute('aria-hidden', String(!active));
      panel.classList.toggle('is-active', active);
    });
    if (moveFocus) tabs[activeIndex].focus();
  };

  const initialIndex = tabs.findIndex((tab, index) => (
    tab.getAttribute('aria-selected') === 'true' && panels[index].querySelector('[data-faq-item]')
  ));
  activateTab(initialIndex >= 0 ? initialIndex : fallbackIndex);

  tabList.addEventListener('click', (event) => {
    const tab = event.target instanceof Element ? event.target.closest('[data-faq-tab]') : null;
    if (!tab || !tabList.contains(tab)) return;
    const index = tabs.indexOf(tab);
    if (index >= 0) activateTab(index);
  });

  tabList.addEventListener('keydown', (event) => {
    const currentIndex = tabs.indexOf(document.activeElement);
    if (currentIndex < 0) return;

    let nextIndex;
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') nextIndex = (currentIndex + 1) % tabs.length;
    else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') nextIndex = (currentIndex - 1 + tabs.length) % tabs.length;
    else if (event.key === 'Home') nextIndex = 0;
    else if (event.key === 'End') nextIndex = tabs.length - 1;
    else return;

    event.preventDefault();
    activateTab(nextIndex, true);
  });
})();
