(() => {
  'use strict';
  const host = document.getElementById('modalbody');
  if (!host || host.dataset.customerFields) return;
  host.dataset.customerFields = '1';
  const fields = {
    ecn: 'نام و نام خانوادگی', ecm: 'شماره موبایل', ecc: 'کد مشتری',
    ecco: 'نام شرکت', ecnid: 'کد ملی', ecp: 'استان', ecci: 'شهر',
    eca: 'آدرس', ecno: 'توضیحات'
  };
  const hints = {
    ecn: 'نام کامل مشتری', ecm: 'شماره همراه مشتری، مثل ۰۹۱۲…', ecc: 'کد اختصاصی مشتری',
    ecco: 'نام شرکت مشتری', ecnid: 'کد ملی ۱۰ رقمی', ecp: 'نام استان', ecci: 'نام شهر',
    eca: 'نشانی کامل مشتری، خیابان، پلاک و واحد', ecno: 'توضیحات تکمیلی درباره مشتری'
  };
  const style = document.createElement('style');
  style.textContent = `
    #modal #modalbody:has(#ecn) > .toolbar {position:static!important;margin-top:16px!important}
    #modal #modalbody .customer-edit-field > span {
      display:block!important;visibility:visible!important;opacity:1!important;position:static!important;
      font-size:14px!important;font-weight:800!important;color:#102a43!important;line-height:1.9!important;
      border-right:3px solid #f58220;padding-right:8px;text-align:right!important}
    #modalbody .customer-edit-field {display:flex!important;flex-direction:column;gap:6px;min-width:0;
      font-size:13px;font-weight:700;color:#162f4a;text-align:right;line-height:1.8}
    #modalbody .customer-edit-field:has(textarea){margin-top:12px}
    #modalbody .grid:has(#ecn){margin-top:14px;gap:14px 12px!important;
      grid-template-columns:repeat(auto-fit,minmax(min(205px,100%),1fr))!important}
    #modalbody .customer-edit-field :is(input,textarea){width:100%!important;min-width:0!important;
      box-sizing:border-box;margin:0!important;background:#fff!important;color:#102a43!important;
      -webkit-text-fill-color:#102a43!important;opacity:1!important;font:inherit;font-weight:500;
      padding:10px 12px!important;border:1px solid #aabed3!important;border-radius:10px!important}
    #modalbody .customer-edit-field textarea{min-height:80px;resize:vertical}
    #modalbody .customer-edit-field input[readonly]{background:#eef3f8!important}
    #modalbody .customer-edit-field :focus{outline:2px solid #df7208;outline-offset:1px}
    #modalbody .customer-edit-field [dir=ltr]{text-align:right}
    #modalbody .customer-edit-field ::placeholder{color:#677a8e!important;-webkit-text-fill-color:#677a8e!important}
  `;
  document.head.append(style);
  function decorate() {
    const name = host.querySelector('#ecn');
    if (!name) return;
    if (Object.keys(fields).every(id => !host.querySelector('#'+id+':not([data-edit-title])'))) return;
    const save = host.querySelector('button[onclick*="saveCustomer("]');
    const match = save?.getAttribute('onclick').match(/saveCustomer\(\s*(\d+)\s*\)/);
    if (match && typeof customerById === 'function') {
      const id = Number(match[1]);
      const customer = customerById(id);
      if (!id || Number(customer?.id) !== id) {
        const warning = document.createElement('p');
        warning.setAttribute('role','alert');
        warning.textContent = 'اطلاعات مشتری بارگذاری نشد. صفحه را تازه کنید و دوباره ویرایش را بزنید.';
        const close = document.createElement('button');
        close.type = 'button';
        close.textContent = 'بستن';
        close.onclick = () => closeModal();
        host.replaceChildren(warning, close);
        return;
      }
    }
    for (const [id, title] of Object.entries(fields)) {
      const control = host.querySelector('#'+id);
      if (!control || control.dataset.editTitle) continue;
      control.dataset.editTitle = '1';
      control.placeholder = hints[id];
      control.setAttribute('aria-label',title);
      control.title = title;
      const label = control.closest('label') || document.createElement('label');
      label.htmlFor = id;
      label.className = 'customer-edit-field';
      const caption = document.createElement('span');
      caption.textContent = title + (control.readOnly ? ' (فقط خواندنی)' : '');
      if (!label.isConnected) control.before(label);
      label.append(caption, control);
      if (['ecm','ecc','ecnid'].includes(id)) control.dir='ltr';
      if (['ecm','ecnid'].includes(id)) control.inputMode='numeric';
    }
  }
  new MutationObserver(decorate).observe(host,{childList:true,subtree:true});
  decorate();
})();