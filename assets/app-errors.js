(() => {
  const panel = document.getElementById('settings');
  if (!panel) return;
  const section = document.createElement('section');
  section.className = 'card';
  section.dir = 'rtl';
  section.innerHTML = '<h3>گزارش خطاهای اپ</h3><button type="button" class="btnlight">دریافت گزارش‌ها</button> <input type="search" placeholder="کد پیگیری، شناسه کاربر یا مشتری"><p role="status"></p><div></div>';
  const button = section.querySelector('button'), search = section.querySelector('input');
  const status = section.querySelector('p'), list = section.querySelector('div');
  const dates = new Intl.DateTimeFormat('fa-IR',{dateStyle:'short',timeStyle:'medium',timeZone:'Asia/Tehran'});
  const labels = {submit:'ثبت سفارش',orders:'سفارش‌ها',users:'دسترسی کاربران',catalog:'قیمت‌ها',addresses:'نشانی',hours:'ساعت سفارش',credit:'اعتبار',payment:'پرداخت',profile:'حساب',service:'سرویس',app:'برنامه'};
  const reasons = {crash:'بسته شدن ناگهانی',timeout:'پایان مهلت پاسخ',dns:'نام سرور پیدا نشد',connection:'اتصال ناموفق',tls:'اتصال امن ناموفق',response:'پاسخ نامعتبر',unexpected:'خطای برنامه',HTTP_401:'نشست نامعتبر',HTTP_403:'دسترسی غیرمجاز',HTTP_404:'پیدا نشد',HTTP_409:'تداخل وضعیت',HTTP_422:'خطای اعتبارسنجی'};
  let reports = [];
  function render() {
    list.replaceChildren();
    const term = search.value.trim().replace(/[۰-۹]/g,c=>String(c.charCodeAt(0)-1776));
    const selected = reports.filter(r=>[r.user,r.customer,r.id].some(x=>String(x).includes(term)));
    status.textContent = selected.length.toLocaleString('fa-IR')+' گزارش • ساعت تهران';
    for (const r of selected) {
      const row = document.createElement('details'), summary = document.createElement('summary');
      summary.textContent = 'کاربر '+r.user+' • مشتری '+r.customer+' • '+dates.format(r.received*1000)+' • کد '+r.id;
      row.append(summary);
      row.addEventListener('toggle',()=>{
        if (!row.open || row.children.length>1) return;
        for (const e of r.events) {
          const line = document.createElement('p');
          line.textContent = [dates.format(e.time),labels[e.action],reasons[e.code]||'خطای سرویس',e.code,e.screen,e.version,e.kind,e.site].filter(Boolean).join(' • ');
          row.append(line);
        }
      });
      list.append(row);
    }
  }
  search.oninput=render;
  button.onclick=async()=>{
    button.disabled=true; reports=[]; list.replaceChildren(); status.textContent='در حال دریافت…';
    try {
      const response=await fetch('/api/native/app-errors',{cache:'no-store'});
      if (!response.ok) throw Error();
      reports=(await response.json()).reports;
      render();
    } catch { status.textContent='گزارش‌ها دریافت نشد. دسترسی مدیر لازم است.'; }
    finally {button.disabled=false;}
  };
  panel.append(section);
})();
