/* GP_ORDER_RETURN_EXCHANGE_V2_20261026 — lazy inventory compatible free-serial picker */
(function(){
'use strict';
var MARKER='GP_ORDER_RETURN_EXCHANGE_V2_20261026';
function order(id){return (window.ORD||ORD||[]).find(o=>+o.id===+id)}
function pendingMap(o){
 const original=new Map, returned=new Set;
 (o.items||[]).forEach(it=>(it.serials||[]).forEach(sn=>original.set(String(sn).toUpperCase(),it.product)));
 (o.returns||[]).forEach(r=>(r.serials||[]).forEach(sn=>returned.add(String(sn).toUpperCase())));
 const counts={};
 returned.forEach(sn=>{const p=original.get(sn);if(p)counts[p]=(counts[p]||0)+1});
 (o.exchanges||[]).forEach(ex=>{counts[ex.product]=(counts[ex.product]||0)-(ex.new_serials||[]).length});
 return Object.fromEntries(Object.entries(counts).filter(([,n])=>n>0));
}
function returnedSerials(o,product){
 const onOrder=new Set((o.items||[]).find(it=>it.product===product)?.serials?.map(s=>String(s).toUpperCase())||[]);
 const out=[];
 (o.returns||[]).forEach(r=>(r.serials||[]).forEach(sn=>{const k=String(sn).toUpperCase();if(onOrder.has(k))out.push(String(sn))}));
 return [...new Set(out)];
}
function whName(id){
 if(typeof warehouseName==='function')return warehouseName(id);
 return +id===2?'انبار خرده تهرانپارس':(+id===1?'انبار عمده':'—');
}
class OrderReturnForm{
 /** Read current serial ownership from the order endpoint before showing return choices. */
 constructor(request){this.request=request;}

 /** Allow warehouse staff to return devices from dispatched orders. */
 canOpen(o){return o&&has('prep')&&['ارسال شد','تحویل شد'].includes(o.status);}

 /** Open the return form with serials currently outside the warehouse on this order. */
 async open(id){
  const o=order(id);
  if(!this.canOpen(o))return;
  try{
   const data=await this.request('/api/order/serial-meta?id='+encodeURIComponent(id));
   const rows=new Map();
   for(const row of data.rows||[]){
    const serial=String(row.serial||'').trim();
    if(serial&&!row.missing_inventory&&Number(row.id)>0&&Number(row.order_id)===id&&Number(row.warehouse_id)===0){
     rows.set(serial.toUpperCase(),{serial,product:row.product||''});
    }
   }
   if(!rows.size){toast('سریال قابل مرجوعی برای این سفارش پیدا نشد');return;}
   modal('<form id="gpOrderReturnForm" class="gp-exchange-modal" dir="rtl">'
    +'<h3>ثبت مرجوعی سفارش '+esc(o.number)+'</h3>'
    +'<label>انبار مقصد<select name="warehouse" required><option value="">انتخاب انبار</option>'
    +[1,2].map(wid=>'<option value="'+wid+'">'+esc(whName(wid))+'</option>').join('')+'</select></label>'
    +'<label>علت مرجوعی<textarea name="reason" required></textarea></label>'
    +'<fieldset class="gp-exchange-section"><legend>سریال‌های قابل مرجوعی</legend><div class="gp-exchange-serial-grid">'
    +[...rows.values()].map(row=>'<label class="gp-exchange-serial-item"><input type="checkbox" name="serial" value="'+esc(row.serial)+'">'
    +'<span class="code">'+esc(row.serial)+'</span><span>'+esc(row.product)+'</span></label>').join('')+'</div></fieldset>'
    +'<p role="alert" class="gp-field-error" hidden></p>'
    +'<div class="gp-exchange-toolbar"><button type="submit" class="danger">ثبت مرجوعی</button>'
    +'<button type="button" class="ghost" data-close-return>انصراف</button></div></form>');
   const form=document.getElementById('gpOrderReturnForm');
   form.querySelector('[data-close-return]').addEventListener('click',()=>closeModal());
   form.addEventListener('submit',event=>{
    event.preventDefault();
    return this.submit(form,id);
   });
  }catch(error){toast(error.message||String(error));}
 }

 /** Keep the selection open when the return is rejected and refresh after a successful write. */
 async submit(form,id){
  const button=form.querySelector('button[type="submit"]');
  if(button.disabled)return;
  const error=form.querySelector('[role="alert"]');
  const fields=new FormData(form);
  const serials=fields.getAll('serial');
  const reason=String(fields.get('reason')||'').trim();
  const warehouse_id=Number(fields.get('warehouse'));
  error.hidden=true;
  if(!serials.length||!reason||![1,2].includes(warehouse_id)){
   error.textContent='انبار مقصد، علت مرجوعی و حداقل یک سریال را وارد کنید.';
   error.hidden=false;
   return;
  }
  if(!confirm(serials.length.toLocaleString('fa-IR')+' دستگاه به '+whName(warehouse_id)+' مرجوع شود؟'))return;
  button.disabled=true;
  try{
   await this.request('/api/order/return',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({id,warehouse_id,reason,serials})});
  }catch(failure){
   error.textContent=failure.message||String(failure);
   error.hidden=false;
   button.disabled=false;
   return;
  }
  if(form.isConnected)closeModal();
  toast('مرجوعی و ورود به انبار ثبت شد');
  try{
   await refresh();
   if(typeof loadWarehouseLedger==='function')await loadWarehouseLedger();
  }catch(failure){toast('مرجوعی ثبت شد. برای دیدن آخرین اطلاعات صفحه را تازه‌سازی کنید.');}
 }
}
function isFreeRow(iv,product){
 return String(iv.product||'')===product&&+iv.warehouse_id>0&&!iv.order_id;
}
function localFreeRows(product){
 const seen=new Set(),out=[];
 try{
  (window.INV||INV||[]).forEach(iv=>{if(!isFreeRow(iv,product))return;const k=String(iv.serial||'').toUpperCase();if(!k||seen.has(k))return;seen.add(k);out.push(iv);});
 }catch(_){}
 try{
  if(window.INV_ROW_BY_ID&&typeof window.INV_ROW_BY_ID.forEach==='function'){
   window.INV_ROW_BY_ID.forEach(iv=>{if(!isFreeRow(iv,product))return;const k=String(iv.serial||'').toUpperCase();if(!k||seen.has(k))return;seen.add(k);out.push(iv);});
  }
 }catch(_){}
 try{
  (window.WH&&WH.inventory||[]).forEach(iv=>{if(!isFreeRow(iv,product))return;const k=String(iv.serial||'').toUpperCase();if(!k||seen.has(k))return;seen.add(k);out.push(iv);});
 }catch(_){}
 return out;
}
async function fetchFreeSerials(product){
 const local=localFreeRows(product);
 if(local.length)return local;
 const out=[],seen=new Set();
 let offset=0,limit=150,pages=0;
 while(pages<40){
  pages++;
  const data=await req('/api/inventory/group?key='+encodeURIComponent('free')+'&q='+encodeURIComponent(product)+'&filter=all&offset='+offset+'&limit='+limit);
  (data.rows||[]).forEach(iv=>{
   if(!isFreeRow(iv,product))return;
   const k=String(iv.serial||'').toUpperCase();
   if(!k||seen.has(k))return;
   seen.add(k);out.push(iv);
  });
  const got=(data.rows||[]).length;
  offset+=got;
  if(!data.has_more||!got)break;
 }
 return out;
}
function exchangeHistoryHtml(o,product){
 const rows=(o.exchanges||[]).filter(ex=>!product||ex.product===product);
 if(!rows.length)return '<div class="small">هنوز تعویضی ثبت نشده است.</div>';
 return rows.slice().reverse().map(ex=>{
  const when=typeof jalaliDateTime==='function'?jalaliDateTime(ex.at):ex.at;
  return '<div><b>#'+(ex.id||'—')+'</b> · '+esc(when||'-')+' · '+esc(ex.by||'')+' · '+((ex.new_serials||[]).length).toLocaleString('fa-IR')+' دستگاه · '+esc((ex.new_serials||[]).join(', '))+'</div>';
 }).join('');
}
function newRequestId(){
 try{return crypto.randomUUID()}catch(_){return 'req-'+Date.now()+'-'+Math.random().toString(16).slice(2)}
}
function renderSerialGrid(free){
 if(!free.length)return '<p class="small">سریال آزاد برای این مدل در انبار یافت نشد. ابتدا از تب «انبار سریال‌ها» یا «انبارهای روزانه» موجودی را بررسی کنید.</p>';
 return '<div class="gp-exchange-serial-grid">'+free.map(iv=>'<label class="gp-exchange-serial-item"><input type="checkbox" class="exchangeSerial" value="'+esc(iv.serial)+'"><span class="code">'+esc(iv.serial)+'</span><span class="wh">'+esc(whName(iv.warehouse_id))+'</span></label>').join('')+'</div>';
}
window.openOrderExchange=async function(id){
 const o=order(id);if(!o)return;
 const available=pendingMap(o);const keys=Object.keys(available);
 if(!keys.length){alert('مرجوعی تعویض‌نشده وجود ندارد');return}
 const c=typeof customerById==='function'?customerById(o.customer_id):{};
 const options=keys.map(p=>'<option value="'+esc(p)+'">'+esc(p)+'</option>').join('');
 modal('<div class="gp-exchange-modal"><h3>تعویض دستگاه مرجوعی</h3><p class="gp-exchange-sub">سفارش '+esc(o.number)+' · '+esc(o.customer_name||'')+' — جایگزینی بدون فروش جدید؛ مبلغ و تعداد اقلام سفارش تغییر نمی‌کند.</p>'
  +'<div class="gp-exchange-head"><div class="gp-exchange-card"><b>مشتری</b><span>'+esc(c.company||c.mobile||c.code||'—')+'</span></div><div class="gp-exchange-card"><b>وضعیت سفارش</b><span>'+esc(o.status||'')+' · '+esc(o.payment_status||'')+'</span></div></div>'
  +'<label>مدل دستگاه مرجوع‌شده<select id="exchangeProduct" onchange="renderExchangeSerials('+id+')">'+options+'</select></label>'
  +'<div id="exchangeQuota" class="gp-exchange-quota"></div>'
  +'<div class="gp-exchange-section"><h4>سریال‌های مرجوعی (هنوز جایگزین نشده)</h4><div id="exchangeReturned" class="gp-exchange-returned"></div></div>'
  +'<div class="gp-exchange-section"><h4>انتخاب سریال جایگزین از موجودی آزاد</h4><div id="exchangeSerialList"><p class="small">در حال بارگذاری سریال‌های آزاد…</p></div></div>'
  +'<div class="gp-exchange-section"><h4>تاریخچه تعویض</h4><div id="exchangeHistory" class="gp-exchange-history"></div></div>'
  +'<div class="gp-exchange-toolbar"><button type="button" class="primary" onclick="submitOrderExchange('+id+')">ثبت نهایی تعویض</button><button type="button" class="ghost" onclick="closeModal()">انصراف</button></div></div>');
 try{await renderExchangeSerials(id)}catch(e){const t=document.getElementById('exchangeSerialList');if(t)t.innerHTML='<p class="small" style="color:#a33">'+esc(e.message||e)+'</p>'}
};
window.renderExchangeSerials=async function(id){
 const o=order(id),product=document.getElementById('exchangeProduct')?.value,quota=(pendingMap(o)[product]||0);
 const ret=returnedSerials(o,product);
 const qEl=document.getElementById('exchangeQuota'),rEl=document.getElementById('exchangeReturned'),tEl=document.getElementById('exchangeSerialList'),hEl=document.getElementById('exchangeHistory');
 if(qEl)qEl.innerHTML='<span class="pill">حداکثر '+quota.toLocaleString('fa-IR')+' جایگزین</span><span class="pill alt" id="exchangeFreeCount">…</span>';
 if(rEl)rEl.textContent=ret.length?ret.join(' · '):'—';
 if(hEl)hEl.innerHTML=exchangeHistoryHtml(o,product);
 if(!tEl||!product)return;
 tEl.innerHTML='<p class="small">در حال بارگذاری سریال‌های آزاد…</p>';
 const free=await fetchFreeSerials(product);
 const fc=document.getElementById('exchangeFreeCount');
 if(fc)fc.textContent=free.length.toLocaleString('fa-IR')+' سریال آزاد در انبار';
 tEl.innerHTML=renderSerialGrid(free);
};
window.submitOrderExchange=async function(id){
 try{
 const o=order(id),product=document.getElementById('exchangeProduct')?.value;
 const serials=[...document.querySelectorAll('.exchangeSerial:checked')].map(x=>x.value);
 const quota=(pendingMap(o)[product]||0);
 if(!serials.length||serials.length>quota)throw Error('تعداد سریال‌های انتخابی باید بین ۱ و '+quota+' باشد');
 if(!confirm(serials.length.toLocaleString('fa-IR')+' دستگاه '+product+' به عنوان جایگزین مرجوعی ثبت شود؟\nمبلغ و تعداد سفارش تغییر نمی‌کند.'))return;
 const request_id=newRequestId();
 await req('/api/order/exchange',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id,product,serials,request_id})});
 closeModal();toast('جایگزینی و خروج انبار ثبت شد');await refresh();if(typeof loadWarehouseLedger==='function')await loadWarehouseLedger();
 }catch(e){alert(e.message||e)}
};
const previous=window.toggleOrderMenu;
const returnForm=new OrderReturnForm((...args)=>req(...args));
if(typeof previous==='function')window.toggleOrderMenu=function(ev,id){
 previous(ev,id);
 const o=order(id),menu=[...document.querySelectorAll('.order-menu.open')].slice(-1)[0];
 if(menu&&returnForm.canOpen(o)&&!menu.querySelector('[data-gp-order-return], [onclick*="openOrderReturn("]')){
  const button=document.createElement('button');
  button.type='button';
  button.className='danger-menu';
  button.setAttribute('data-gp-order-return','');
  button.textContent='ثبت مرجوعی';
  button.addEventListener('click',()=>{
   closeOrderMenus();
   return returnForm.open(Number(id));
  });
  menu.append(button);
 }
 if(o&&menu&&has('prep')&&Object.keys(pendingMap(o)).length){
  menu.insertAdjacentHTML('beforeend','<div class="order-menu-sep"></div><button type="button" onclick="closeOrderMenus();openOrderExchange('+Number(id)+')">↔ تعویض دستگاه مرجوعی</button>');
 }
};
window.__gpOrderReturnExchangeV2=MARKER;
})();
