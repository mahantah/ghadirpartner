// @ts-check
(() => {
  /** @typedef {{id:string,title:string,description:string,image_url:string,target:string,enabled:boolean}} Banner */
  /** @typedef {{max_bytes:number,max_dimension:number,recommended_width:number,recommended_height:number}} ImagePolicy */
  class NativeBannerManager {
    /** @param {HTMLElement} panel */
    constructor(panel) {
      this.panel = panel;
      /** @type {Banner[]} */ this.items = [];
      this.revision = 0;
      this.busy = false;
      this.dirty = false;
      /** @type {ImagePolicy | null} */ this.imagePolicy = null;
      /** @type {Map<string,{width:number,height:number,bytes:number}>} */ this.imageMeta = new Map();
      this.section = document.createElement('section');
      this.section.className = 'card';
      this.section.hidden = true;
      this.section.dir = 'rtl';
      const heading = document.createElement('h3');
      heading.textContent = 'مدیریت بنرهای اپلیکیشن';
      const help = document.createElement('p');
      help.textContent = 'افزودن، خاموش‌کردن و مرتب‌سازی بنرهای صفحهٔ اصلی اپ. تصویر را همین‌جا آپلود کنید و پیش‌نمایش آن را ببینید. پس از آپلود، برای نمایش بنر در اپ «ذخیرهٔ همهٔ بنرها» را بزنید.';
      this.status = document.createElement('p'); this.status.setAttribute('role', 'status');
      this.list = document.createElement('div');
      this.actions = document.createElement('div');
      this.actions.style.cssText = 'display:flex;gap:12px;flex-wrap:wrap;margin-top:16px';
      this.add = this.button('افزودن بنر', () => {
        if (this.items.length >= 20) return;
        this.items.push({id: crypto.randomUUID(), title:'', description:'', image_url:'', target:'offers', enabled:true});
        this.dirty = true; this.render();
      });
      this.save = this.button('ذخیرهٔ همهٔ بنرها', () => void this.persist());
      const reload = this.button('دریافت دوباره', () => {
        if (!this.dirty || window.confirm('تغییرهای ذخیره‌نشده کنار گذاشته شوند؟')) {this.dirty = false; void this.load();}
      });
      this.actions.append(this.add, this.save, reload);
      this.section.append(heading, help, this.status, this.list, this.actions); panel.prepend(this.section);
      new MutationObserver(() => { if (!panel.classList.contains('hidden') && !this.dirty) void this.load(); })
        .observe(panel, {attributes:true, attributeFilter:['class']});
      if (!panel.classList.contains('hidden')) void this.load();
    }
    /** @param {string} title @param {()=>void} action */
    button(title, action) {
      const button = document.createElement('button'); button.type = 'button'; button.textContent = title;
      button.addEventListener('click', () => {if (!this.busy) action();}); return button;
    }
    /** @param {Banner[] | null} items */
    async request(items) {
      const response = await fetch('/api/native/banners/manage', {
        credentials:'same-origin', cache:'no-store', method:items === null ? 'GET' : 'POST',
        headers:{'Content-Type':'application/json'},
        body:items === null ? undefined : JSON.stringify({revision:this.revision, items}),
      });
      const data = await response.json();
      if (!response.ok) {
        if (response.status === 403) this.section.hidden = true;
        throw new Error(data.message || data.error || 'ذخیره یا دریافت بنرها ناموفق بود.');
      }
      if (!Array.isArray(data.items) || !Number.isInteger(data.revision)) throw new Error('پاسخ بنرها معتبر نیست.');
      return data;
    }
    async load() {
      if (this.busy) return; this.busy = true;
      try {
        const data = await this.request(null); this.items = data.items; this.revision = data.revision;
        const policy = data.image_policy;
        this.imagePolicy = policy && ['max_bytes','max_dimension','recommended_width','recommended_height'].every(key =>
          Number.isInteger(policy[key]) && policy[key] > 0) ? policy : null;
        this.section.hidden = false; this.status.textContent = ''; this.render();
      } catch (error) {this.status.textContent = error instanceof Error ? error.message : 'دریافت ناموفق بود.';}
      finally {this.busy = false;}
    }
    async persist() {
      if (this.busy || !Array.from(this.list.querySelectorAll('input, textarea')).every(input =>
        (input instanceof HTMLInputElement || input instanceof HTMLTextAreaElement) && input.reportValidity())) return;
      this.busy = true; this.save.disabled = true;
      this.list.querySelectorAll('fieldset').forEach(fieldset => {fieldset.disabled = true;});
      try {
        const data = await this.request(this.items); this.items = data.items; this.revision = data.revision;
        this.dirty = false; this.status.textContent = 'بنرها ذخیره شدند؛ ' + this.items.filter(item => item.enabled).length.toLocaleString('fa-IR') + ' بنر فعال برای نمایش در اپ. تغییرها حداکثر تا ۱۵ ثانیه در صفحهٔ باز اپ دریافت می‌شوند.'; this.render();
      } catch (error) {this.status.textContent = error instanceof Error ? error.message : 'ذخیره ناموفق بود.';}
      finally {this.busy = false; this.save.disabled = false; this.list.querySelectorAll('fieldset').forEach(fieldset => {fieldset.disabled = false;});}
    }
    /** @param {boolean} disabled */
    lockImageControls(disabled) {
      this.save.disabled = disabled;
      this.add.disabled = disabled || this.items.length >= 20;
      this.list.querySelectorAll('fieldset').forEach(fieldset => {fieldset.disabled = disabled;});
    }
    /** @param {Banner} item @param {File} file */
    async upload(item, file) {
      const policy = this.imagePolicy;
      if (this.busy || !policy) return;
      if (!['image/png','image/jpeg','image/webp'].includes(file.type) || file.size < 1 || file.size > policy.max_bytes) {
        this.status.textContent = 'فایل PNG، JPG یا WebP با حجم مجاز انتخاب کنید.'; return;
      }
      this.busy = true; this.lockImageControls(true); this.status.textContent = 'در حال بررسی و آپلود تصویر…';
      try {
        // Inspect dimensions on the server before asking the browser to decode the preview.
        const body = new FormData(); body.append('image', file);
        const response = await fetch('/api/native/banners/upload', {method:'POST', credentials:'same-origin', body});
        const data = await response.json().catch(() => {throw new Error('پاسخ آپلود دریافت نشد؛ حجم فایل و اتصال را بررسی کنید.');});
        if (!response.ok) throw new Error(data.message || data.error || 'آپلود تصویر ناموفق بود.');
        if (typeof data.image_url !== 'string' || !/^\/assets\/[A-Za-z0-9_/-]+\.(png|jpe?g|webp)$/i.test(data.image_url)
          || !Number.isInteger(data.width) || !Number.isInteger(data.height) || !Number.isInteger(data.bytes)
          || data.width < 1 || data.height < 1 || Math.max(data.width,data.height) > policy.max_dimension
          || data.bytes < 1 || data.bytes > policy.max_bytes) throw new Error('پاسخ آپلود معتبر نیست.');
        item.image_url = data.image_url; this.imageMeta.set(item.image_url, data); this.dirty = true;
        this.render(); this.status.textContent = 'تصویر آپلود شد؛ برای اعمال بنر در اپ، «ذخیرهٔ همهٔ بنرها» را بزنید.';
      } catch (error) {this.status.textContent = error instanceof Error ? error.message : 'آپلود تصویر ناموفق بود.';}
      finally {this.busy = false; this.lockImageControls(false);}
    }
    /** @param {HTMLElement} box @param {Banner} item @param {number} index */
    imageControl(box, item, index) {
      const label = document.createElement('label'); label.textContent = 'انتخاب و آپلود تصویر بنر';
      const picker = document.createElement('input'); picker.type = 'file'; picker.accept = 'image/png,image/jpeg,image/webp';
      picker.style.cssText = 'display:block;width:100%;margin-top:8px'; picker.disabled = !this.imagePolicy;
      picker.addEventListener('change', () => {const file = picker.files?.[0]; if (file) void this.upload(item, file);});
      const hint = document.createElement('small'); hint.id = `banner-image-hint-${item.id}`;
      hint.style.cssText = 'display:block;margin-top:8px;line-height:1.9';
      const policy = this.imagePolicy;
      hint.textContent = policy
        ? `اندازهٔ پیشنهادی: ${policy.recommended_width} × ${policy.recommended_height} پیکسل (عرض × ارتفاع، نسبت ۲:۱)؛ حداکثر حجم: ${(policy.max_bytes / 1048576).toLocaleString('fa-IR')} مگابایت؛ حداکثر عرض یا ارتفاع: ${policy.max_dimension} پیکسل. فرمت‌ها: PNG، JPG، WebP.`
        : 'آپلود تصویر هنوز روی این نسخهٔ سرور در دسترس نیست.';
      picker.setAttribute('aria-describedby', hint.id); label.append(picker, hint); box.append(label);
      const preview = document.createElement('img'); preview.alt = `پیش‌نمایش بنر ${index + 1}`;
      preview.style.cssText = 'width:100%;max-width:480px;max-height:240px;aspect-ratio:2/1;object-fit:contain;border-radius:12px;background:#102a43';
      const dimensions = document.createElement('small'); dimensions.style.cssText = 'display:block;line-height:1.9';
      const update = () => {
        const valid = /^\/assets\/[A-Za-z0-9_/-]+\.(png|jpe?g|webp)$/i.test(item.image_url);
        preview.hidden = !valid; preview.style.display = valid ? 'block' : 'none'; dimensions.textContent = valid ? 'در حال بارگذاری پیش‌نمایش…' : 'هنوز تصویری انتخاب نشده است.';
        if (valid) preview.src = item.image_url; else preview.removeAttribute('src');
      };
      preview.addEventListener('load', () => {
        const meta = this.imageMeta.get(item.image_url);
        dimensions.textContent = `اندازهٔ تصویر: ${preview.naturalWidth} × ${preview.naturalHeight} پیکسل`
          + (meta ? `؛ حجم: ${Math.ceil(meta.bytes / 1024).toLocaleString('fa-IR')} کیلوبایت` : '');
      });
      preview.addEventListener('error', () => {preview.hidden = true; preview.style.display = 'none'; dimensions.textContent = 'پیش‌نمایش دریافت نشد؛ مسیر تصویر را بررسی کنید.';});
      box.append(preview, dimensions);
      const advanced = document.createElement('details'); const summary = document.createElement('summary'); summary.textContent = 'استفاده از مسیر تصویر موجود';
      const pathLabel = document.createElement('label'); pathLabel.textContent = 'مسیر تصویر (اختیاری)';
      const path = document.createElement('input'); path.type = 'text'; path.value = item.image_url; path.maxLength = 512;
      path.style.cssText = 'display:block;width:100%;box-sizing:border-box;margin-top:8px';
      path.addEventListener('input', () => {item.image_url = path.value; this.dirty = true; update();});
      pathLabel.append(path); advanced.append(summary, pathLabel); box.append(advanced); update();
    }
    render() {
      this.list.replaceChildren(); this.add.disabled = this.items.length >= 20;
      this.items.forEach((item, index) => {
        const box = document.createElement('fieldset'); box.style.cssText = 'margin-block:12px;padding:12px;display:grid;gap:8px;min-width:0;max-width:720px';
        const legend = document.createElement('legend'); legend.textContent = `بنر ${index + 1}`; box.append(legend);
        /** @param {'title'|'description'|'image_url'} key @param {string} label @param {number} max */
        const field = (key, label, max) => {
          const wrap = document.createElement('label'); wrap.textContent = label;
          const input = key === 'description' ? document.createElement('textarea') : document.createElement('input');
          input.value = item[key]; input.maxLength = max; input.required = key === 'title';
          input.style.cssText = 'display:block;width:100%;box-sizing:border-box;margin-top:6px';
          input.addEventListener('input', () => {item[key] = input.value; this.dirty = true;}); wrap.append(input); box.append(wrap);
        };
        field('title', 'عنوان', 160); field('description', 'توضیحات', 1000); this.imageControl(box, item, index);
        const targetLabel = document.createElement('label'); targetLabel.textContent = 'مقصد دکمه';
        const select = document.createElement('select');
        Object.entries({'':'بدون دکمه', home:'پیشخوان', catalog:'لیست قیمت', offers:'طرح‌ها', new:'ثبت سفارش', orders:'سفارش‌های من'})
          .forEach(([value, label]) => {const option = document.createElement('option'); option.value = value; option.textContent = label; select.append(option);});
        select.value = item.target; select.addEventListener('change', () => {item.target = select.value; this.dirty = true;});
        targetLabel.append(select); box.append(targetLabel);
        const enabledLabel = document.createElement('label'); const enabled = document.createElement('input');
        enabled.type = 'checkbox'; enabled.checked = item.enabled;
        enabled.addEventListener('change', () => {item.enabled = enabled.checked; this.dirty = true;}); enabledLabel.append(enabled, ' نمایش در اپ'); box.append(enabledLabel);
        const actions = document.createElement('div'); actions.style.cssText = 'display:flex;gap:12px;flex-wrap:wrap';
        /** @param {number} delta */
        const move = delta => {const next = index + delta; if (next < 0 || next >= this.items.length) return;
          [this.items[index], this.items[next]] = [this.items[next], this.items[index]]; this.dirty = true; this.render();};
        const up = this.button('بالاتر', () => move(-1)); up.disabled = index === 0;
        const down = this.button('پایین‌تر', () => move(1)); down.disabled = index === this.items.length - 1;
        const remove = this.button('حذف', () => {if (window.confirm('این بنر حذف شود؟')) {this.items.splice(index, 1); this.dirty = true; this.render();}});
        actions.append(up, down, remove); box.append(actions); this.list.append(box);
      });
    }
  }
  const panel = document.getElementById('settings');
  if (panel) new NativeBannerManager(panel);
})();
