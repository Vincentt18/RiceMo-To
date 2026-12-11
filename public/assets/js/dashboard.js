(() => {
  const forecastWindow = document.querySelector('#forecast-window');
  forecastWindow?.addEventListener('change', () => forecastWindow.form?.requestSubmit());
  const canvas = document.querySelector('#revenue-chart');
  if (canvas && window.Chart) {
    const rows = window.RiceMotoRevenue || [];
    const daily = new Map(rows.map((row) => [row.day, Number(row.revenue)]));
    const labels = [];
    const values = [];
    for (let offset = 6; offset >= 0; offset--) {
      const date = new Date();
      date.setDate(date.getDate() - offset);
      const key = `${date.getFullYear()}-${String(date.getMonth()+1).padStart(2,'0')}-${String(date.getDate()).padStart(2,'0')}`;
      labels.push(date.toLocaleDateString(undefined, { weekday:'short', month:'short', day:'numeric' }));
      values.push(daily.get(key) || 0);
    }
    new Chart(canvas, {
      type:'line',
      data:{ labels, datasets:[{ label:'Revenue (₱)', data:values, borderColor:'#d97706', backgroundColor:'rgba(245,158,11,.14)', fill:true, tension:.35, pointRadius:4 }] },
      options:{ responsive:true, maintainAspectRatio:false, plugins:{ legend:{display:false}, tooltip:{callbacks:{label:(context)=>` ₱${Number(context.raw).toLocaleString(undefined,{minimumFractionDigits:2})}`}} }, scales:{ y:{beginAtZero:true,grid:{color:'#f4f4f5'},ticks:{callback:(value)=>`₱${Number(value).toLocaleString()}`}}, x:{grid:{display:false}} } }
    });
  }
  document.addEventListener('click', async (event) => {
    const button=event.target.closest('[data-refund]');
    if(!button)return;
    const message=document.querySelector('[data-refund-message]');
    button.disabled=true;
    try{
      const response=await fetch('/api/payments/refund.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':window.RiceMotoDashboard.csrf},body:JSON.stringify({order_id:Number(button.dataset.refund),action:button.dataset.refundAction})});
      const data=await response.json();
      if(!response.ok)throw new Error(data.error||'Unable to update this refund');
      button.closest('div.flex')?.remove();
      if(message)message.textContent=data.message||'Done.';
    }catch(error){
      button.disabled=false;
      if(message)message.textContent=error.message;
    }
  });
  document.addEventListener('click', async (event) => {
    const button=event.target.closest('[data-remit]');
    if(!button)return;
    button.disabled=true;
    try{
      const response=await fetch('/api/deliveries/remit.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':window.RiceMotoDashboard.csrf},body:JSON.stringify({order_id:Number(button.dataset.remit)})});
      const data=await response.json();
      if(!response.ok)throw new Error(data.error||'Unable to confirm remittance');
      button.closest('div.flex')?.remove();
      document.querySelector('[data-remit-message]').textContent='Remittance confirmed.';
      setTimeout(()=>location.reload(),600);
    }catch(error){
      button.disabled=false;
      document.querySelector('[data-remit-message]').textContent=error.message;
    }
  });
})();
