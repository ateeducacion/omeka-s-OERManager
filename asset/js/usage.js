/*
 * TASK-112, ADR-0051: tells the server that this resource was opened, once per
 * page, and each time one of its files is downloaded. It sends the item id and
 * nothing else, and stores nothing in the browser.
 */
export function start(root, page) {
  const mark = root.querySelector('[data-oer-usage]');
  if (!mark || !page.navigator.sendBeacon) {
    return;
  }
  const send = (kind) => page.navigator.sendBeacon(
    mark.dataset.oerUsage,
    new URLSearchParams({ id: mark.dataset.oerUsageId, kind }),
  );
  root.addEventListener('click', (event) => {
    const link = event.target.closest?.('a[href]');
    if (link && (link.hasAttribute('download') || link.getAttribute('href').includes('/files/original/'))) {
      send('d');
    }
  });
  // A page the browser prepared in advance has not been opened yet.
  if (root.prerendering) {
    root.addEventListener('prerenderingchange', () => send('o'), { once: true });
  } else {
    send('o');
  }
}

if (typeof document !== 'undefined') {
  start(document, window);
}
