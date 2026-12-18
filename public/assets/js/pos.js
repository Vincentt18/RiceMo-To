(() => {
  // The sale: one line per dish + add-ons + spice combination, keyed "id|addonIds|spice".
  const cart = new Map();
  const root = document.querySelector('[data-pos-cart]');
  const totalNode = document.querySelector('[data-pos-total]');
  const changeNode = document.querySelector('[data-pos-change]');
  const cashInput = document.querySelector('#cash-received');
  const referenceInput = document.querySelector('#pos-reference');
  const submitButton = document.querySelector('[data-pos-submit]');
  const store = window.RiceMotoPOS.store;
  let deliveryCoords = null;
  let deliveryFee = 0;
  let deliveryMap = null;
  const price = (value) => `₱${Number(value).toFixed(2)}`;
  const SPICE_NAMES = { mild: 'Mild', 'extra-hot': 'Extra hot' };
  const unitPrice = (line) => line.price + line.addons.reduce((sum, addon) => sum + addon.price, 0);
  const total = () => [...cart.values()].reduce((sum, line) => sum + unitPrice(line) * line.quantity, 0) + deliveryFee;
  const payMethod = () => document.querySelector('[data-pos-pay]:checked')?.value === 'gcash' ? 'gcash' : 'cash';
  const optionsText = (line) => [...line.addons.map((addon) => addon.name), SPICE_NAMES[line.spice] || ''].filter(Boolean).join(' · ');
  function render() {
    root.innerHTML = cart.size ? [...cart.entries()].map(([key, line]) => {
      const options = optionsText(line);
      return `<div class="flex items-center justify-between gap-3 text-sm"><span>${line.quantity} × ${escapeText(line.name)}${options ? `<span class="pos-cart-options">${escapeText(options)}</span>` : ''}</span><div class="shrink-0"><b>${price(unitPrice(line) * line.quantity)}</b> <button class="ml-2 text-red-700" type="button" data-remove="${escapeText(key)}" aria-label="Remove ${escapeText(line.name)}">×</button></div></div>`;
    }).join('') : '<p class="text-sm text-zinc-400">Tap menu items to add them.</p>';
    totalNode.textContent = price(total());
    changeNode.textContent = price(Math.max(0, Number(cashInput.value || 0) - total()));
  }
  function escapeText(text) { const el=document.createElement('span');el.textContent=text;return el.innerHTML; }
  function addLine(item, addons = [], spice = 'regular', quantity = 1) {
    const sorted = [...addons].sort((a, b) => a.id - b.id);
    const key = `${item.id}|${sorted.map((addon) => addon.id).join(',')}|${spice}`;
    const existing = cart.get(key);
    if (existing) existing.quantity = Math.min(50, existing.quantity + quantity);
    else cart.set(key, { id:Number(item.id), name:item.name, price:Number(item.price), addons:sorted, spice, quantity });
    render();
  }
  const menuItems = new Map();
  document.querySelectorAll('[data-pos-item]').forEach((button) => {
    const item = JSON.parse(button.dataset.posItem);
    menuItems.set(Number(item.id), item);
    button.addEventListener('click', () => addLine(item));
  });
  root.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-remove]') : null;
    if (button) { cart.delete(button.dataset.remove); render(); }
  });
  cashInput.addEventListener('input', render);

  // "+ Extras": add a dish with add-ons, a spice level and a quantity.
  const extrasDialog = document.querySelector('[data-pos-extras-dialog]');
  const extrasForm = document.querySelector('[data-pos-extras-form]');
  const extrasQty = document.querySelector('#pos-extras-qty');
  const extrasSpice = document.querySelector('#pos-extras-spice');
  let extrasItem = null;
  const chosenAddons = () => [...extrasForm.querySelectorAll('[data-pos-extras-addons] input:checked')].map((input) => ({ id:Number(input.value), name:input.dataset.addonName, price:Number(input.dataset.addonPrice) }));
  const extrasQuantity = () => Math.min(50, Math.max(1, Math.floor(Number(extrasQty.value) || 1)));
  function renderExtras() {
    if (!extrasItem) return;
    const each = extrasItem.price * 1 + chosenAddons().reduce((sum, addon) => sum + addon.price, 0);
    document.querySelector('[data-pos-extras-each]').textContent = price(each);
    document.querySelector('[data-pos-extras-line]').textContent = price(each * extrasQuantity());
  }
  document.querySelectorAll('[data-pos-extras]').forEach((button) => button.addEventListener('click', () => {
    extrasItem = menuItems.get(Number(button.dataset.posExtras));
    if (!extrasItem || !extrasDialog) return;
    extrasForm.reset();
    document.querySelector('[data-pos-extras-name]').textContent = extrasItem.name;
    extrasForm.querySelector('[data-pos-extras-addons]').hidden = !extrasItem.extras;
    extrasForm.querySelector('[data-pos-extras-spice]').hidden = !extrasItem.spice;
    renderExtras();
    extrasDialog.showModal();
  }));
  extrasForm?.addEventListener('input', renderExtras);
  extrasForm?.addEventListener('change', renderExtras);
  extrasForm?.querySelectorAll('[data-pos-extras-close]').forEach((button) => button.addEventListener('click', () => extrasDialog.close()));
  extrasForm?.addEventListener('submit', (event) => {
    event.preventDefault();
    if (!extrasItem) return;
    const addons = extrasItem.extras ? chosenAddons() : [];
    if (addons.length > 8) { window.alert('Choose no more than 8 add-ons per meal.'); return; }
    addLine(extrasItem, addons, extrasItem.spice ? extrasSpice.value : 'regular', extrasQuantity());
    extrasDialog.close();
  });

  // Cash (cash received, change) or GCash (reference number).
  function renderPayment() {
    const gcash = payMethod() === 'gcash';
    document.querySelector('[data-pos-pay-cash]').hidden = gcash;
    document.querySelector('[data-pos-pay-gcash]').hidden = !gcash;
    document.querySelector('[data-pos-change-wrap]').hidden = gcash;
    submitButton.textContent = gcash ? 'Submit GCash order' : 'Submit cash order';
  }
  document.querySelectorAll('[data-pos-pay]').forEach((input) => input.addEventListener('change', renderPayment));
  document.querySelector('#pos-type').addEventListener('change', (event) => {
    const show = event.target.value === 'delivery';
    document.querySelector('[data-pos-delivery]').classList.toggle('hidden',!show);
    if(show && !deliveryMap) {
      deliveryMap=L.map('pos-map').setView([store.lat,store.lng],12);
      const tiles=window.RiceMotoMapTiles||{};
      L.tileLayer(tiles.url||'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:Number(tiles.maxZoom)||19,attribution:tiles.attribution||'&copy; OpenStreetMap contributors'}).addTo(deliveryMap);
      L.marker([store.lat,store.lng]).addTo(deliveryMap).bindPopup('Rice Mo’To');
      deliveryMap.on('click',async(event)=>{
        deliveryCoords={lat:event.latlng.lat,lng:event.latlng.lng};
        document.querySelector('[data-pos-route]').textContent='Checking road route…';
        try{
          // Same distance and fee rules as checkout (routing runs on our server).
          const params=new URLSearchParams({lat:String(deliveryCoords.lat),lng:String(deliveryCoords.lng)});
          const response=await fetch(`/api/delivery/estimate.php?${params}`,{headers:{Accept:'application/json'}});
          const estimate=await response.json().catch(()=>({}));
          if(!response.ok||!Number.isFinite(Number(estimate.distance_km)))throw new Error(estimate.error||'Could not check the route. Try again.');
          const km=Number(estimate.distance_km);
          deliveryFee=Number(estimate.delivery_fee);
          document.querySelector('[data-pos-route]').textContent=`${km.toFixed(1)} km ${estimate.distance_estimated?'(estimated)':'route'} · estimated fee ₱${deliveryFee.toFixed(2)}`;
          render();
        }catch(error){deliveryCoords=null;deliveryFee=0;document.querySelector('[data-pos-route]').textContent=error.message;render();}
      });
    }
    if(show) setTimeout(()=>deliveryMap?.invalidateSize(),100);
    if(!show){deliveryCoords=null;deliveryFee=0;render();}
  });
  submitButton.addEventListener('click', async (event) => {
    const message = document.querySelector('[data-pos-message]');
    if (!cart.size) { message.textContent='Add at least one menu item.'; return; }
    const delivery=document.querySelector('#pos-type').value==='delivery';
    if(delivery&&(!deliveryCoords||!document.querySelector('#pos-address').value.trim())){message.textContent='Enter the delivery address and pin a location.';return;}
    const method = payMethod();
    if (method === 'cash' && Number(cashInput.value) < total()) { message.textContent='Cash received must cover the total.'; return; }
    const reference = referenceInput.value.replace(/\s+/g, '');
    if (method === 'gcash' && reference && !/^[A-Za-z0-9-]{4,40}$/.test(reference)) { message.textContent='Enter the GCash reference number as shown in the GCash message (letters and digits).'; return; }
    const button = event.currentTarget; button.disabled = true;
    try {
      const response = await fetch('/api/orders/create.php', { method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':window.RiceMotoPOS.csrf}, body:JSON.stringify({
        items:[...cart.values()].map(({id,quantity,addons,spice})=>({id,quantity,addons:addons.map((addon)=>addon.id),spice})), order_type:document.querySelector('#pos-type').value, payment_method:'cod',pos_cash:true,
        pos_payment:method, cash_received:method==='cash'?cashInput.value:null, payment_reference:method==='gcash'?reference:null,
        customer_name:document.querySelector('#pos-name').value.trim() || 'Walk-in customer',customer_phone:document.querySelector('#pos-phone').value.trim(),
        delivery_address:delivery?document.querySelector('#pos-address').value.trim():null,delivery_lat:delivery?deliveryCoords.lat:null,delivery_lng:delivery?deliveryCoords.lng:null
      })});
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'Unable to submit sale');
      message.textContent=`Order ${result.order_number} ${method==='gcash'?'paid by GCash and ':''}sent to the kitchen.`;
      showPrint(result.order_number, method==='cash'?cashInput.value:'');
      cart.clear(); cashInput.value=''; referenceInput.value=''; deliveryCoords=null;deliveryFee=0;render();
    } catch (error) { message.textContent=error.message; showPrint(null); }
    finally { button.disabled=false; }
  });

  // Print slip / Print kitchen ticket for the last sale (assets/js/print-order.js). A cash sale's
  // slip shows the cash handed over and the change; a GCash sale's shows GCash and the reference.
  const printBox = document.querySelector('[data-pos-print]');
  let lastSale = null;
  function showPrint(orderNumber, cash = '') {
    lastSale = orderNumber ? { orderNumber, cash } : null;
    printBox?.classList.toggle('hidden', !lastSale);
    printBox?.classList.toggle('grid', !!lastSale);
  }
  printBox?.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-pos-print-copy]') : null;
    if (!(button instanceof HTMLButtonElement) || !lastSale || button.disabled) return;
    const message = document.querySelector('[data-pos-message]');
    if (!window.RiceMotoPrint) { message.textContent = 'Printing is unavailable. Refresh the page and try again.'; return; }
    const copy = button.dataset.posPrintCopy;
    button.disabled = true;
    try {
      await window.RiceMotoPrint.printOrder(lastSale.orderNumber, copy, copy === 'slip' && lastSale.cash ? { cash: lastSale.cash } : {});
    } catch (error) { message.textContent = error.message; }
    finally { button.disabled = false; }
  });
  // Open tables (QR table ordering, TableService): each table's running bill. Settle takes the cash
  // (or a GCash payment, with its reference number) and closes the bill; a settled bill stays on screen with its change until "Done", so the bill
  // can be printed with the cash and change on it.
  const tablesBox = document.querySelector('[data-pos-tables]');
  const tablesList = document.querySelector('[data-pos-tables-list]');
  const settled = new Map();
  let openBills = [];

  function billCard(bill) {
    const done = settled.get(bill.session_id);
    const id = Number(bill.session_id);
    const orders = bill.orders.map((order) => `<li><span>${escapeText(order.order_number)} · ${escapeText(order.customer_name)}${order.status === 'cancelled' ? ' (cancelled)' : ''}</span><b>${price(order.total)}</b></li>`).join('');
    const paidText = done?.method === 'gcash'
      ? `Paid ${price(done?.total)} by GCash${done?.reference ? ` · Ref ${escapeText(done.reference)}` : ''}`
      : `Paid ${price(done?.total)} · cash ${price(done?.cash)} · change ${price(done?.change)}`;
    const actions = done
      ? `<p class="text-sm font-bold text-green-700">${paidText}</p>
         <div class="pos-table-actions"><button class="rounded-full border border-zinc-300 px-3 py-2 text-sm font-bold" type="button" data-bill-print>Print bill</button><button class="rounded-full border border-zinc-300 px-3 py-2 text-sm font-bold" type="button" data-bill-done>Done</button></div>`
      : `${bill.waiting ? `<p class="pos-table-waiting">${bill.waiting} order${bill.waiting === 1 ? '' : 's'} waiting in New on the kitchen board</p>` : ''}
         <p class="text-sm">To pay <b>${price(bill.total_due)}</b></p>
         <div class="pos-table-actions">
           <label class="sr-only" for="bill-method-${id}">Payment for Table ${escapeText(bill.table_label)}</label>
           <select id="bill-method-${id}" data-bill-method><option value="cash">Cash</option><option value="gcash">GCash</option></select>
           <label class="sr-only" for="bill-cash-${id}">Cash received for Table ${escapeText(bill.table_label)}</label>
           <input id="bill-cash-${id}" type="number" step=".01" min="0" placeholder="Cash ₱" data-bill-cash>
           <label class="sr-only" for="bill-ref-${id}">GCash reference number for Table ${escapeText(bill.table_label)} (optional)</label>
           <input id="bill-ref-${id}" maxlength="40" autocomplete="off" placeholder="GCash ref (optional)" data-bill-ref hidden>
           <button class="primary-button" type="button" data-bill-settle>Settle</button>
           <button class="rounded-full border border-zinc-300 px-3 py-2 text-sm font-bold" type="button" data-bill-print>Print bill</button>
         </div>`;
    return `<article class="pos-table-bill" data-bill="${id}">
      <header><b class="font-display text-lg">Table ${escapeText(bill.table_label)}</b><span class="text-xs text-zinc-500">since ${escapeText(bill.opened_at)}</span></header>
      <ul>${orders || '<li>No orders yet.</li>'}</ul>
      ${actions}
      <p class="text-sm text-red-700" role="status" data-bill-message></p>
    </article>`;
  }

  function renderBills() {
    if (!tablesBox) return;
    const settledBills = [...settled.values()].map((done) => done.bill).filter((bill) => !openBills.some((open) => open.session_id === bill.session_id));
    const bills = [...settledBills, ...openBills];
    tablesBox.hidden = bills.length === 0;
    tablesList.innerHTML = bills.map(billCard).join('');
  }

  async function loadBills() {
    if (!tablesBox) return;
    // Don't redraw under someone typing a cash amount.
    const typing = document.activeElement instanceof HTMLInputElement && tablesList.contains(document.activeElement);
    try {
      const response = await fetch('/api/tables/bills.php', { cache: 'no-store', headers: { Accept: 'application/json' } });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Could not load the table bills');
      openBills = data.bills || [];
      if (!typing) renderBills();
    } catch (error) {
      console.warn(error);
    }
  }

  tablesList?.addEventListener('change', (event) => {
    const select = event.target instanceof HTMLSelectElement && event.target.matches('[data-bill-method]') ? event.target : null;
    const article = select?.closest('[data-bill]');
    if (!select || !article) return;
    article.querySelector('[data-bill-cash]').hidden = select.value === 'gcash';
    article.querySelector('[data-bill-ref]').hidden = select.value !== 'gcash';
  });

  tablesList?.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('button') : null;
    const article = button?.closest('[data-bill]');
    if (!button || !article || button.disabled) return;
    const sessionId = Number(article.dataset.bill);
    const note = article.querySelector('[data-bill-message]');
    note.textContent = '';
    if (button.matches('[data-bill-done]')) {
      settled.delete(sessionId);
      renderBills();
      return;
    }
    if (button.matches('[data-bill-print]')) {
      if (!window.RiceMotoPrint) { note.textContent = 'Printing is unavailable. Refresh the page and try again.'; return; }
      button.disabled = true;
      const done = settled.get(sessionId);
      try { await window.RiceMotoPrint.printBill(sessionId, done && done.method !== 'gcash' ? { cash: done.cash } : {}); }
      catch (error) { note.textContent = error.message; }
      finally { button.disabled = false; }
      return;
    }
    if (button.matches('[data-bill-settle]')) {
      const bill = openBills.find((open) => open.session_id === sessionId);
      if (!bill) { loadBills(); return; }
      const method = article.querySelector('[data-bill-method]').value === 'gcash' ? 'gcash' : 'cash';
      const cash = article.querySelector('[data-bill-cash]').value;
      const reference = article.querySelector('[data-bill-ref]').value.replace(/\s+/g, '');
      if (method === 'cash' && Number(bill?.total_due) > 0 && Number(cash) < Number(bill.total_due)) { note.textContent = 'Cash received must cover the bill.'; return; }
      if (method === 'gcash' && reference && !/^[A-Za-z0-9-]{4,40}$/.test(reference)) { note.textContent = 'Enter the GCash reference number as shown in the GCash message.'; return; }
      button.disabled = true;
      try {
        const response = await fetch('/api/tables/settle.php', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': window.RiceMotoPOS.csrf }, body: JSON.stringify({ session_id: sessionId, payment_method: method, cash_received: method === 'cash' ? cash : null, payment_reference: method === 'gcash' ? reference : null }) });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(result.error || 'Could not settle the bill');
        settled.set(sessionId, { ...result, bill });
        openBills = openBills.filter((open) => open.session_id !== sessionId);
        renderBills();
      } catch (error) {
        note.textContent = error.message;
        button.disabled = false;
      }
    }
  });

  if (tablesBox) {
    loadBills();
    window.setInterval(loadBills, 20000);
  }
  renderPayment();
  render();
})();
