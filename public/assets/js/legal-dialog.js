// Opens the Privacy Notice and Terms in a dialog over the current page instead of leaving it, so a
// half-filled sign-up or checkout form stays as it was. The text is the <article class="legal-document">
// of /privacy.php or /terms.php, fetched once per page view. Those pages still work on their own
// (direct visits, new tabs, no JavaScript); if loading fails, the link simply opens the page.
(() => {
  const LEGAL_PATHS = new Set(['/privacy.php', '/terms.php']);
  if (typeof HTMLDialogElement !== 'function' || typeof DOMParser !== 'function') return;

  const loaded = new Map(); // path → Promise<HTMLElement>
  let dialog = null;
  let body = null;
  let currentPath = '';

  const build = () => {
    dialog = document.createElement('dialog');
    dialog.className = 'legal-dialog';
    dialog.setAttribute('aria-label', 'Policy');
    dialog.innerHTML = `
      <div class="legal-dialog-bar">
        <button type="button" class="legal-dialog-close" data-legal-close aria-label="Close">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
        </button>
      </div>
      <div class="legal-dialog-body" data-legal-body tabindex="-1"></div>
      <div class="legal-dialog-actions">
        <a class="legal-dialog-page-link" data-legal-page-link href="/privacy.php" target="_blank" rel="noopener">Open as a full page</a>
        <button type="button" class="legal-dialog-done" data-legal-close>Close</button>
      </div>`;
    document.body.append(dialog);
    body = dialog.querySelector('[data-legal-body]');

    dialog.addEventListener('click', (event) => {
      // A click on the backdrop lands on the <dialog> element itself.
      if (event.target === dialog || event.target.closest?.('[data-legal-close]')) dialog.close();
    });
    dialog.addEventListener('close', () => {
      document.documentElement.classList.remove('legal-dialog-open');
      currentPath = '';
    });
  };

  const fetchArticle = (path) => {
    if (!loaded.has(path)) {
      const request = fetch(path, { credentials: 'same-origin', headers: { Accept: 'text/html' } })
        .then((response) => {
          if (!response.ok) throw new Error(`HTTP ${response.status}`);
          return response.text();
        })
        .then((html) => {
          const article = new DOMParser().parseFromString(html, 'text/html').querySelector('article.legal-document');
          if (!article) throw new Error('No policy text found');
          return article;
        });
      request.catch(() => loaded.delete(path)); // let a later click try again
      loaded.set(path, request);
    }
    return loaded.get(path);
  };

  const show = async (link, path) => {
    if (!dialog) build();
    currentPath = path;
    dialog.querySelector('[data-legal-page-link]').href = link.href;
    body.replaceChildren();
    body.setAttribute('aria-busy', 'true');
    const loading = document.createElement('p');
    loading.className = 'legal-dialog-loading';
    loading.textContent = 'Loading…';
    body.append(loading);
    if (!dialog.open) {
      document.documentElement.classList.add('legal-dialog-open');
      dialog.showModal();
    }

    try {
      const article = await fetchArticle(path);
      if (currentPath !== path || !dialog.open) return; // closed, or another policy was chosen meanwhile
      const copy = document.importNode(article, true);
      const heading = copy.querySelector('h1');
      if (heading) {
        heading.id = 'legal-dialog-title';
        dialog.removeAttribute('aria-label');
        dialog.setAttribute('aria-labelledby', heading.id);
      }
      body.replaceChildren(copy);
      body.removeAttribute('aria-busy');
      body.scrollTop = 0;
      body.focus({ preventScroll: true });
    } catch {
      dialog.close();
      window.location.assign(link.href); // fall back to the full page
    }
  };

  document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (!link || link.target === '_blank' || link.hasAttribute('download') || link.hasAttribute('data-legal-page-link')) return;
    const url = new URL(link.href, window.location.href);
    if (url.origin !== window.location.origin || !LEGAL_PATHS.has(url.pathname)) return;
    event.preventDefault();
    show(link, url.pathname);
  });
})();
