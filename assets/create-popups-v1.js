/* Decorate the original forms in place. */
(() => {
  if (window.top !== window || !['https://ghadirpartner.ir','http://local.test'].includes(location.origin)) return;
  const start = () => {
    const skin = document.querySelector('link[href*="create-popups-v1.css"]');
    const app = document.getElementById('app');
    if (document.getElementById('gp-local-only-appearance') || !skin || !app || !HTMLElement.prototype.showPopover) return;
    const specs = [
      ['#createOrderBtn','ثبت سفارش جدید','مشتری، اقلام و شرایط سفارش','order'],
      ['#addCustomerBtn','افزودن مشتری','مشخصات، اطلاعات تماس و سطح دسترسی','customer'],
      ['#importBtn','ورود گروهی مشتریان','انتخاب فایل و بررسی اطلاعات','import'],
      ['#addUserBtn','ایجاد کاربر','اطلاعات حساب و نقش‌های کاربر','user'],
      ['#productName','افزودن محصول','مدل دستگاه، سازنده و تنظیمات سریال','product'],
      ['#whProduct','ورود کارتن جدید','کالا، تأمین‌کننده و ثبت سریال‌ها','carton'],
      ['#gpPlanTitle','تعریف طرح فروش','مخاطبان، کالاها و شرایط تخفیف','plan']
    ];
    const paths = {
      order:'M4 3h16v18H4z M8 8h8 M8 12h8 M8 16h4',
      customer:'M4 20v-2a6 4 0 0 1 12 0v2M10 11a4 4 0 1 0 0-8 4 4 0 1 0 0 8M19 7v6m-3-3h6',
      carton:'M2 7l10-5 10 5v10l-10 5-10-5ZM2 7l10 5 10-5M12 12v10M7 4.5l10 5',
      plan:'M3 4h10l9 9-9 9L3 12ZM8 8h.1',
      import:'M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5'
    };
    function icon(key) {
      const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
      svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true');
      const path=document.createElementNS(svg.namespaceURI,'path');
      path.setAttribute('d',paths[key]||paths[key==='user'?'customer':'carton']);svg.append(path);
      return svg;
    }
    function el(tag,cls,text) {
      const e=document.createElement(tag);e.className=cls;
      if(text)e.textContent=text;
      if(tag==='button')e.type='button';
      return e;
    }
    const forms=new Map();
    let opened=null, lastTab=null, scheduled=false, enabled=false;
    const visible=e=>e && !e.closest('.hidden,[hidden]') && e.getClientRects().length>0;
    function close(restore=true) {
      if(!opened)return;
      const entry=opened;opened=null;
      if(entry.form.matches(':popover-open'))entry.form.hidePopover();
      app.classList.remove('crm-has-modal');
      if(restore && visible(entry.launch))entry.launch.focus({preventScroll:true});
    }
    function open(entry) {
      if(!enabled || !visible(entry.launch) || entry.form.closest('.hidden,[hidden]'))return;
      if(opened===entry)return;
      close(false);
      entry.form.showPopover();
      opened=entry;
      app.classList.add('crm-has-modal');
      entry.form.scrollTop=0;
      entry.x.focus({preventScroll:true});
    }
    function decorate(form,tab,title,subtitle,key) {
      if (forms.has(form)||form.hasAttribute('popover')||form.closest('dialog,.modal,[role=dialog]'))return;
      const previous=['role','aria-label','aria-modal','popover'].map(k=>[k,form.getAttribute(k)]);
      const launcher=el('div','crm-launch');
      const lead=el('div','crm-lead');lead.append(icon(key));
      const copy=el('div','crm-copy');copy.append(el('strong','',title),el('small','',subtitle));
      const launch=el('button','crm-action','＋  '+title);launch.setAttribute('aria-haspopup','dialog');
      launcher.append(lead,copy,launch);
      const head=el('div','crm-head'), x=el('button','crm-x','×');
      x.setAttribute('aria-label','بستن فرم');x.title='بستن فرم (Esc)';
      const name=el('div','crm-copy');name.append(el('strong','',title),el('small','',subtitle));
      head.append(lead.cloneNode(true),name,x);
      const entry={form,tab,key,launch,launcher,head,x,previous};
      form.before(launcher);
      if(key==='order'){
        for (const [id,text] of [['csearch','جستجوی مشتری'],['ocust','انتخاب مشتری'],['onotes','توضیحات سفارش']]) {
          const control=form.querySelector('#'+id);
          if(control&&!control.hasAttribute('aria-label'))control.setAttribute('aria-label',text);
        }
      }
      form.setAttribute('popover','manual');form.setAttribute('role','dialog');form.setAttribute('aria-modal','true');
      form.setAttribute('aria-label',title);form.dataset.crmSheet=key;form.prepend(head);
      if(key==='order'){
        entry.divider=el('div','crm-section','انتخاب مشتری');
        head.after(entry.divider);
      }
      forms.set(form,entry);
      launch.onclick=()=>open(entry);x.onclick=()=>close();
    }
    function sync(){
      scheduled=false;
      if(!enabled)return;
      for(const [form,entry] of forms)if(!form.isConnected || !entry.head.isConnected){
        if(opened===entry)close(false);
        entry.launcher.remove();entry.head.remove();entry.divider?.remove();
        form.removeAttribute('data-crm-sheet');
        for(const [k,v] of entry.previous)v===null?form.removeAttribute(k):form.setAttribute(k,v);
        forms.delete(form);
      }
      const tab=app.querySelector('.tab:not(.hidden):not([hidden])');
      if(!tab || !visible(tab)){close(false);lastTab=null;return}
      const changed=lastTab!==tab;
      if(opened && opened.tab!==tab)close(false);
      lastTab=tab;
      for(const [selector,title,hint,key] of specs){
        const card=tab.querySelector(selector)?.closest('.card');
        if(card && visible(card) && !card.closest('.hidden,[hidden]') && !card.parentElement.closest('[data-crm-sheet]'))decorate(card,tab,title,hint,key);
      }
      for(const card of tab.querySelectorAll(':scope > .card:not([data-crm-sheet])')){
        const h=card.querySelector(':scope>h3,:scope>.section-title>h3');
        if(!h || !/^(افزودن |تعریف |ثبت .*جدید|ایجاد |اعمال طرح جدید)/.test(h.textContent.trim()) ||
           card.querySelector('table,.tablewrap') || !card.querySelector('input,select,textarea') || !visible(card))continue;
        decorate(card,tab,h.textContent.trim(),'تکمیل اطلاعات و بررسی جزئیات','other');
      }
      for(const [selector,title,hint] of [
        ['form[data-consignment-send]','ثبت تحویل امانی','مشتری، کالا و تعداد'],
        ['form[data-consignment-return]','ثبت برگشت امانی','بررسی و ثبت کالای برگشتی'],
        ['form[data-wallet-credit]','افزایش موجودی کیف پول','اطلاعات حساب و مبلغ']
      ]){
        const node=app.querySelector(selector);
        if(node && visible(node) && !node.closest('[data-crm-sheet]'))decorate(node,tab,title,hint,'inline');
      }
      for(const item of forms.values()){
        const inactive=item.form.style.display==='none' || item.form.hidden || item.form.classList.contains('hidden');
        if(item.launcher.hidden!==inactive)item.launcher.hidden=inactive;
        if(opened===item && !visible(item.launcher))close(false);
      }
      const primary=[...forms.values()].find(e=>e.tab===tab && ['order','customer'].includes(e.key));
      if(primary && changed)open(primary);
    }
    function later(){if(enabled&&!scheduled){scheduled=true;requestAnimationFrame(sync)}}
    const observer=new MutationObserver(later);
    function activate(){
      enabled=!skin.disabled;
      if(!enabled || !skin.sheet)return;
      app.classList.add('crm-skin');
      observer.observe(app,{subtree:true,childList:true,attributes:true,attributeFilter:['class','hidden','open']});
      sync();
    }

    document.addEventListener('click',e=>{
      if(!enabled || !(e.target instanceof Element))return;
      if(opened && e.target===opened.form){
        const rect=opened.form.getBoundingClientRect();
        if(e.clientX<rect.left||e.clientX>rect.right||e.clientY<rect.top||e.clientY>rect.bottom){close();return}
      }
      const node=e.target.closest('[data-tab],#dashNewOrder,[onclick*="gpEditPlanPage"]');
      if(!node)return;
      const key=node.id==='dashNewOrder'||node.dataset.tab==='neworder'?'order':
        node.dataset.tab==='customerAdd'?'customer':node.hasAttribute('onclick')&&node.getAttribute('onclick').includes('gpEditPlanPage')?'plan':null;
      if(key)requestAnimationFrame(()=>{sync();const entry=[...forms.values()].find(item=>item.key===key&&visible(item.launch));if(entry)open(entry)});
    },true);
    document.addEventListener('keydown',e=>{
      if(!opened||document.querySelector('dialog[open]')||e.defaultPrevented)return;
      if(e.key==='Escape' && !e.target.closest('select,[aria-expanded=true]')){e.preventDefault();close()}
      if(e.key==='Tab'){
        const elements=[...opened.form.querySelectorAll('a[href],input,select,textarea,button,summary,[tabindex]')].filter(k=>visible(k)&&k.tabIndex>=0&&!k.disabled);
        const first=elements[0],last=elements.at(-1);
        if(!opened.form.contains(document.activeElement)||document.activeElement===(e.shiftKey?first:last)){
          e.preventDefault();(e.shiftKey?last:first)?.focus()
        }
      }
    });
    if(skin.sheet)activate();else skin.addEventListener('load',activate,{once:true});
  };
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start,{once:true});else start();
})();
