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
  render();
})();
