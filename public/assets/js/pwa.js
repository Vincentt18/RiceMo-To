/* Installable app support: registers the service worker (/sw.js) and shows any
 * [data-pwa-install] button once the browser says the site can be installed. */
(() => {
  if (!('serviceWorker' in navigator)) return;
  // Service workers need https (or localhost); registration just fails quietly elsewhere.
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
  });

  let deferredPrompt = null;
  const buttons = () => document.querySelectorAll('[data-pwa-install]');
  const setVisible = (visible) => buttons().forEach((button) => { button.hidden = !visible; });

  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    deferredPrompt = event;
    setVisible(true);
  });
  window.addEventListener('appinstalled', () => {
    deferredPrompt = null;
    setVisible(false);
  });
  document.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-pwa-install]') : null;
    if (!button || !deferredPrompt) return;
    const prompt = deferredPrompt;
    deferredPrompt = null;
    setVisible(false);
    await prompt.prompt();
  });
})();
