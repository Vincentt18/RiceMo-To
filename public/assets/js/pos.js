(() => {
  const cart = new Map();
  const root = document.querySelector('[data-pos-cart]');
  const totalNode = document.querySelector('[data-pos-total]');
  const changeNode = document.querySelector('[data-pos-change]');
  const cashInput = document.querySelector('#cash-received');
  const store = window.RiceMotoPOS.store;
  let deliveryCoords = null;
  let deliveryFee = 0;
  let deliveryMap = null;
  const price = (value) => `₱${Number(value).toFixed(2)}`;
  const total = () => [...cart.values()].reduce((sum, item) => sum + Number(item.price) * item.quantity, 0) + deliveryFee;
  function render() {
    root.innerHTML = cart.size ? [...cart.values()].map((item) => `<div class="flex items-center justify-between gap-3 text-sm"><span>${item.quantity} × ${escapeText(item.name)}</span><div><b>${price(item.price*item.quantity)}</b> <button class="ml-2 text-red-700" data-remove="${item.id}" aria-label="Remove item">×</button></div></div>`).join('') : '<p class="text-sm text-zinc-400">Tap menu items to add them.</p>';
    totalNode.textContent = price(total());
    changeNode.textContent = price(Math.max(0,Number(cashInput.value || 0)-total()));
  }
  function escapeText(text) { const el=document.createElement('span');el.textContent=text;return el.innerHTML; }
  document.querySelectorAll('[data-pos-item]').forEach((button) => button.addEventListener('click', () => {
    const item = JSON.parse(button.dataset.posItem);
    const existing = cart.get(Number(item.id));
    if (existing) existing.quantity += 1;
    else cart.set(Number(item.id), { id:Number(item.id), name:item.name, price:Number(item.price), quantity:1 });
    render();
  }));
  root.addEventListener('click', (event) => {
    const id = Number(event.target.dataset.remove);
    if (id) { cart.delete(id); render(); }
  });
  cashInput.addEventListener('input', render);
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
  document.querySelector('[data-pos-submit]').addEventListener('click', async (event) => {
    const message = document.querySelector('[data-pos-message]');
    if (!cart.size) { message.textContent='Add at least one menu item.'; return; }
    const delivery=document.querySelector('#pos-type').value==='delivery';
    if(delivery&&(!deliveryCoords||!document.querySelector('#pos-address').value.trim())){message.textContent='Enter the delivery address and pin a location.';return;}
    if (Number(cashInput.value) < total()) { message.textContent='Cash received must cover the total.'; return; }
    const button = event.currentTarget; button.disabled = true;
    try {
      const response = await fetch('/api/orders/create.php', { method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':window.RiceMotoPOS.csrf}, body:JSON.stringify({
        items:[...cart.values()].map(({id,quantity})=>({id,quantity})), order_type:document.querySelector('#pos-type').value, payment_method:'cod',pos_cash:true,cash_received:cashInput.value,
        customer_name:document.querySelector('#pos-name').value.trim() || 'Walk-in customer',customer_phone:document.querySelector('#pos-phone').value.trim(),
        delivery_address:delivery?document.querySelector('#pos-address').value.trim():null,delivery_lat:delivery?deliveryCoords.lat:null,delivery_lng:delivery?deliveryCoords.lng:null
      })});
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'Unable to submit sale');
      message.textContent=`Order ${result.order_number} sent to the kitchen.`;
      showPrint(result.order_number, cashInput.value);
      cart.clear(); cashInput.value=''; deliveryCoords=null;deliveryFee=0;render();
    } catch (error) { message.textContent=error.message; showPrint(null); }
    finally { button.disabled=false; }
  });

  // Print slip / Print kitchen ticket for the last sale (assets/js/print-order.js). The slip shows
  // the cash handed over and the change.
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
      await window.RiceMotoPrint.printOrder(lastSale.orderNumber, copy, copy === 'slip' ? { cash: lastSale.cash } : {});
    } catch (error) { message.textContent = error.message; }
    finally { button.disabled = false; }
  });
  // Open tables (QR table ordering, TableService): each table's running bill. Settle takes the cash
  // and closes the bill; a settled bill stays on screen with its change until "Done", so the bill
  // can be printed with the cash and change on it.
  const tablesBox = document.querySelector('[data-pos-tables]');
  const tablesList = document.querySelector('[data-pos-tables-list]');
  const settled = new Map();
  let openBills = [];

  function billCard(bill) {
    const done = settled.get(bill.session_id);
    const id = Number(bill.session_id);
    const orders = bill.orders.map((order) => `<li><span>${escapeText(order.order_number)} · ${escapeText(order.customer_name)}${order.status === 'cancelled' ? ' (cancelled)' : ''}</span><b>${price(order.total)}</b></li>`).join('');
    const actions = done
      ? `<p class="text-sm font-bold text-green-700">Paid ${price(done.total)} · cash ${price(done.cash)} · change ${price(done.change)}</p>
         <div class="pos-table-actions"><button class="rounded-full border border-zinc-300 px-3 py-2 text-sm font-bold" type="button" data-bill-print>Print bill</button><button class="rounded-full border border-zinc-300 px-3 py-2 text-sm font-bold" type="button" data-bill-done>Done</button></div>`
      : `${bill.waiting ? `<p class="pos-table-waiting">${bill.waiting} order${bill.waiting === 1 ? '' : 's'} waiting in New on the kitchen board</p>` : ''}
         <p class="text-sm">To pay <b>${price(bill.total_due)}</b></p>
         <div class="pos-table-actions">
           <label class="sr-only" for="bill-cash-${id}">Cash received for Table ${escapeText(bill.table_label)}</label>
           <input id="bill-cash-${id}" type="number" step=".01" min="0" placeholder="Cash ₱" data-bill-cash>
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
      try { await window.RiceMotoPrint.printBill(sessionId, settled.has(sessionId) ? { cash: settled.get(sessionId).cash } : {}); }
      catch (error) { note.textContent = error.message; }
      finally { button.disabled = false; }
      return;
    }
    if (button.matches('[data-bill-settle]')) {
      const bill = openBills.find((open) => open.session_id === sessionId);
      if (!bill) { loadBills(); return; }
      const cash = article.querySelector('[data-bill-cash]').value;
      if (Number(bill?.total_due) > 0 && Number(cash) < Number(bill.total_due)) { note.textContent = 'Cash received must cover the bill.'; return; }
      button.disabled = true;
      try {
        const response = await fetch('/api/tables/settle.php', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': window.RiceMotoPOS.csrf }, body: JSON.stringify({ session_id: sessionId, cash_received: cash }) });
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
  render();
})();
