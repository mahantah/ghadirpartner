/* GP_ORDER_RETURN_EXCHANGE_V3 — standalone wholesale returns and atomic exchanges */
(function(){
'use strict';
var MARKER='GP_ORDER_RETURN_EXCHANGE_V3';
function order(id){return (window.ORD||ORD||[]).find(o=>+o.id===+id)}
class OrderReturnForm{
 /** Read current serial ownership from the order endpoint before showing return choices. */
 constructor(request){this.request=request;}

 /** Allow warehouse staff to return devices from dispatched orders. */
 canOpen(o){return o&&has('prep')&&['ارسال شد','تحویل شد'].includes(o.status);}

 /** Open the return form with serials currently outside the warehouse on this order. */
 async open(id,exchange=false){
  const o=order(id);
  if(!this.canOpen(o))return;
  const title=exchange?'تعویض دستگاه':'ثبت مرجوعی';
  modal('<h3>'+title+'</h3><p id="gpReturnLoading" role="status">در حال دریافت سریال‌ها…</p>');
  const loading=document.getElementById('gpReturnLoading');
  try{
   const data=await this.request('/api/order/serial-meta?id='+encodeURIComponent(id));
   if(document.getElementById('gpReturnLoading')!==loading||document.getElementById('modal')?.classList?.contains('hidden'))return;
   const rows=new Map();
   for(const row of data.rows||[]){
    const serial=String(row.serial||'').trim();
    if(serial&&!row.missing_inventory&&Number(row.id)>0&&Number(row.order_id)===id&&Number(row.warehouse_id)===0){
     rows.set(serial.toUpperCase(),{serial,product:row.product||''});
    }
   }
   if(!rows.size){loading.textContent='سریال قابل مرجوعی برای این سفارش پیدا نشد';return;}
   const inputType=exchange?'radio':'checkbox';
   modal('<form id="gpOrderReturnForm" class="gp-exchange-modal" dir="rtl">'
    +'<h3>'+title+' · سفارش '+esc(o.number)+'</h3>'
    +'<p class="gp-exchange-sub">مقصد دستگاه برگشتی: انبار عمده</p>'
    +'<fieldset class="gp-exchange-section"><legend>سریال برگشتی</legend><div class="gp-exchange-serial-grid">'
    +[...rows.values()].map(row=>'<label class="gp-exchange-serial-item"><input type="'+inputType+'" name="serial" value="'+esc(row.serial)+'">'
    +'<span class="code">'+esc(row.serial)+'</span><span>'+esc(row.product)+'</span></label>').join('')+'</div></fieldset>'
    +(exchange?'<label>سریال جایگزین از انبار عمده<input name="replacement" class="code" required list="gpWholesaleSerials" autocomplete="off"></label><datalist id="gpWholesaleSerials"></datalist>':'')
    +'<label>علت '+(exchange?'تعویض':'مرجوعی')+'<textarea name="reason" required></textarea></label>'
    +'<p role="alert" class="gp-field-error" hidden></p>'
    +'<div class="gp-exchange-toolbar"><button type="submit" class="primary">'+title+'</button>'
    +'<button type="button" class="ghost" data-close-return>انصراف</button></div></form>');
   const form=document.getElementById('gpOrderReturnForm');
   const requestId=crypto.randomUUID();
   if(exchange)this.connectReplacementPicker(form,rows);
   form.querySelector('[data-close-return]').addEventListener('click',()=>closeModal());
   form.addEventListener('submit',event=>{
    event.preventDefault();
    return this.submit(form,id,exchange,requestId);
   });
  }catch(error){if(loading?.isConnected)loading.textContent=error.message||String(error);}
 }

 /** Query only free wholesale serials for the selected return model. */
 connectReplacementPicker(form,rows){
  const field=form.querySelector('[name="replacement"]');
  const options=form.querySelector('datalist');
  let version=0;
  let timer;
  const load=()=>{
   clearTimeout(timer);
   const current=++version;
   const selected=form.querySelector('[name="serial"]:checked');
   if(!selected)return;
   const model=rows.get(selected.value.toUpperCase()).product;
   timer=setTimeout(async()=>{
    try{
     const query=new URLSearchParams({model,q:field.value.trim()});
     const {serials}=await this.request('/api/warehouse/wholesale-replacements?'+query);
     if(current!==version||!form.isConnected)return;
     options.replaceChildren(...serials.map(serial=>{
      const option=document.createElement('option');
      option.value=serial;
      return option;
     }));
    }catch(error){
     if(current!==version||!form.isConnected)return;
     const status=form.querySelector('[role="alert"]');
     status.textContent=error.message||String(error);
     status.hidden=false;
    }
   },180);
  };
  form.addEventListener('change',event=>{
   if(event.target.name!=='serial')return;
   field.value='';
   options.replaceChildren();
   load();
  });
  field.addEventListener('input',load);
 }

 /** Keep the selection open when the return is rejected and refresh after a successful write. */
 async submit(form,id,exchange,request_id){
  const button=form.querySelector('button[type="submit"]');
  if(button.disabled)return;
  const error=form.querySelector('[role="alert"]');
  const fields=new FormData(form);
  const serials=fields.getAll('serial');
  const reason=String(fields.get('reason')||'').trim();
  const replacement=String(fields.get('replacement')||'').trim();
  error.hidden=true;
  if(!serials.length||!reason||(exchange&&!replacement)){
   error.textContent='سریال و علت را وارد کنید.';
   error.hidden=false;
   return;
  }
  const originalLabel=button.textContent;
  button.disabled=true;
  button.textContent='در حال ثبت…';
  form.setAttribute('aria-busy','true');
  try{
   await this.request(exchange?'/api/order/wholesale-exchange':'/api/order/wholesale-return' ,{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({id,reason,serials,request_id,...(exchange?{replacement}:{})})});
  }catch(failure){
   error.textContent=failure.message||String(failure);
   error.hidden=false;
   button.disabled=false;
   button.textContent=originalLabel;
   form.removeAttribute('aria-busy');
   return;
  }
  if(form.isConnected)closeModal();
  toast(exchange?'تعویض و گردش انبار ثبت شد':'مرجوعی و ورود به انبار ثبت شد');
  try{
   await refresh();
   if(typeof loadWarehouseLedger==='function'&&!document.getElementById('warehouseDaily')?.classList?.contains('hidden'))await loadWarehouseLedger();
  }catch(failure){toast('عملیات ثبت شد. برای دیدن آخرین اطلاعات صفحه را تازه‌سازی کنید.');}
 }
}
const previous=window.toggleOrderMenu;
const returnForm=new OrderReturnForm((...args)=>req(...args));
window.openOrderReturn=id=>returnForm.open(Number(id));
if(typeof previous==='function')window.toggleOrderMenu=function(ev,id){
 previous(ev,id);
 const o=order(id),menu=[...document.querySelectorAll('.order-menu.open')].slice(-1)[0];
 if(menu&&returnForm.canOpen(o)&&!menu.querySelector('[data-gp-order-return]')){
  const legacy=menu.querySelector('[data-return-action], [onclick*="openOrderReturn("]');
  if(legacy)legacy.remove();
  const button=document.createElement('button');
  button.type='button';
  button.className='danger-menu';
  button.setAttribute('data-gp-order-return','');
  button.setAttribute('data-return-action','1');
  button.textContent='ثبت مرجوعی';
  button.addEventListener('click',()=>{
   closeOrderMenus();
   return returnForm.open(Number(id));
  });
  menu.append(button);
 }
 if(menu&&returnForm.canOpen(o)&&!menu.querySelector('[data-gp-order-exchange]')){
  const button=document.createElement('button');
  button.type='button';
  button.setAttribute('data-gp-order-exchange','');
  button.textContent='تعویض دستگاه';
  button.addEventListener('click',()=>{
   closeOrderMenus();
   return returnForm.open(Number(id),true);
  });
  menu.append(button);
 }
};
window.__gpOrderReturnExchangeV3=MARKER;
})();
