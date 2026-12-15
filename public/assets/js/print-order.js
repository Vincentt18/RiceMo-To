// Printing kitchen tickets and order slips (staff/print-order.php) on a thermal printer.
//
// - window.RiceMotoPrint.printOrder(orderNumber, 'kitchen' | 'slip', { cash }) loads the ticket in a
//   hidden frame and opens the print dialog for it, so staff stay on the kitchen board or POS.
// - window.RiceMotoPrint.printBill(billId, { cash }) does the same for a QR table's bill.
// - A [data-print-paper] button switches this device between 58 mm and 80 mm paper (saved in a
//   cookie the print page reads).
// - On the print page itself, [data-print-now] prints the preview.
(function () {
  const COOKIE = 'rm_print_paper';
  const SIZES = ['58', '80'];

  const savedPaper = () => {
    const match = document.cookie.split('; ').find((part) => part.startsWith(`${COOKIE}=`));
    const value = match ? match.slice(COOKIE.length + 1) : '';
    return SIZES.includes(value) ? value : '80';
  };
  const savePaper = (size) => {
    const secure = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `${COOKIE}=${size}; Max-Age=${365 * 86400}; Path=/; SameSite=Lax${secure}`;
  };

  /** Resolves once the print dialog has been opened; rejects if the ticket could not be loaded. */
  function printOrder(orderNumber, copy = 'kitchen', { cash } = {}) {
    const params = new URLSearchParams({ order: orderNumber, copy });
    if (cash) params.set('cash', String(cash));
    return printPage(`/staff/print-order.php?${params}`);
  }

  /** A QR table's bill (staff/print-bill.php), with the cash and change once it is settled. */
  function printBill(billId, { cash } = {}) {
    const params = new URLSearchParams({ bill: String(billId) });
    if (cash) params.set('cash', String(cash));
    return printPage(`/staff/print-bill.php?${params}`);
  }

  function printPage(url) {
    return new Promise((resolve, reject) => {
      const frame = document.createElement('iframe');
      frame.title = 'Ticket to print';
      frame.setAttribute('aria-hidden', 'true');
      frame.tabIndex = -1;
      frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;';
      const cleanUp = () => window.setTimeout(() => frame.remove(), 1000);
      const timer = window.setTimeout(() => {
        frame.remove();
        reject(new Error('The ticket took too long to load. Check the connection and try again.'));
      }, 20000);
      frame.addEventListener('load', () => {
        window.clearTimeout(timer);
        const doc = frame.contentDocument;
        if (!doc || !doc.querySelector('.ticket') || doc.querySelector('.ticket-missing')) {
          frame.remove();
          reject(new Error('The ticket could not be printed. Refresh the page and try again.'));
          return;
        }
        frame.contentWindow.addEventListener('afterprint', cleanUp);
        frame.contentWindow.focus();
        frame.contentWindow.print();
        // Some browsers never send afterprint for a frame.
        window.setTimeout(() => frame.remove(), 60000);
        resolve();
      }, { once: true });
      frame.src = url;
      document.body.append(frame);
    });
  }

  function wirePaperButtons() {
    document.querySelectorAll('[data-print-paper]').forEach((button) => {
      const show = () => { button.textContent = `Paper: ${savedPaper()} mm`; };
      show();
      button.title = 'Width of the thermal printer paper on this device';
      button.addEventListener('click', () => {
        savePaper(savedPaper() === '80' ? '58' : '80');
        show();
      });
    });
  }

  function wirePrintPage() {
    document.querySelector('[data-print-now]')?.addEventListener('click', () => window.print());
  }

  window.RiceMotoPrint = { printOrder, printBill };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => { wirePaperButtons(); wirePrintPage(); });
  } else {
    wirePaperButtons();
    wirePrintPage();
  }
})();
