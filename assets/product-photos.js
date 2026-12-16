(() => {
  const table = document.getElementById('productBody');
  if (!table) return;
  const endpoint = '/api/native/product-photos';
  async function request(url, options = {}) {
    const response = await fetch(url, {credentials:'same-origin', ...options});
    const result = await response.json();
    if (!response.ok) throw Error(result.message || 'ذخیره تصویر ممکن نشد');
    return result;
  }
  async function edit(name) {
    const dialog = document.createElement('dialog');
    dialog.dir = 'rtl';
    dialog.style.cssText = 'border:none;border-radius:20px;max-width:90vw;padding:24px';
    dialog.innerHTML = '<h3></h3><img hidden width="130" height="130" style="object-fit:contain;background:white"><p>عکس دستگاه با زمینه سفید انتخاب کنید.</p><input type="file" accept="image/png,image/jpeg,image/webp"><p role="status"></p><button>ذخیره عکس</button> <button>بازگشت به عکس پیش‌فرض</button> <button>بستن</button>';
    dialog.querySelector('h3').textContent = name;
    const img = dialog.querySelector('img'), input = dialog.querySelector('input');
    const status = dialog.querySelector('[role=status]');
    const [save,reset,close] = dialog.querySelectorAll('button');
    let preview;
    dialog.onclose = () => { if (preview) URL.revokeObjectURL(preview); dialog.remove(); };
    close.onclick = () => dialog.close();
    document.body.append(dialog);
    dialog.showModal();
    save.disabled = reset.disabled = input.disabled = true;
    try {
      const {photos} = await request(endpoint);
      if (Object.hasOwn(photos,name)) { img.src = photos[name]; img.hidden = false; }
      reset.disabled = input.disabled = false;
    } catch { status.textContent = 'دریافت تصویر ممکن نشد'; return; }
    input.onchange = () => {
      if (!input.files.length) return;
      if (preview) URL.revokeObjectURL(preview);
      preview = URL.createObjectURL(input.files[0]);
      img.src = preview; img.hidden = save.disabled = false;
    };
    async function update(remove) {
      save.disabled = reset.disabled = input.disabled = close.disabled = true;
      status.textContent = 'در حال ذخیره…';
      try {
        let image_url = '';
        if (!remove) {
          const body = new FormData();
          body.append('image',input.files[0]);
          image_url = (await request('/api/native/banners/upload',{method:'POST',body})).image_url;
          if (!image_url) throw Error('بارگذاری عکس ناموفق بود');
        }
        await request(endpoint,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({name,image_url})});
        status.textContent = 'ذخیره شد. برای مشاهده، اپ را دوباره باز کنید.';
        img.hidden = remove;
        input.value = '';
      } catch (e) { status.textContent = e.message; }
      finally { reset.disabled = input.disabled = close.disabled = false; save.disabled = !input.files.length; }
    }
    save.onclick = () => update(false);
    reset.onclick = () => update(true);
  }
  function decorate() {
    for (const row of table.rows) {
      const name = row.querySelector('td b')?.textContent.trim();
      if (!name || row.cells.length < 5 || row.querySelector('.product-photo')) continue;
      const button = document.createElement('button');
      button.type = 'button'; button.className = 'btnlight product-photo';
      button.textContent = 'عکس اپ';
      button.onclick = () => edit(name);
      row.cells[4].append(button);
    }
  }
  new MutationObserver(decorate).observe(table,{childList:true});
  decorate();
})();
