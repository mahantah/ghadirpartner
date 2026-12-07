// @ts-check
(() => {
  /** @typedef {{id:string,title:string,description:string,image_url:string,target:string,enabled:boolean}} Banner */
  class NativeBannerManager {
    /** @param {HTMLElement} panel */
    constructor(panel) {
      this.panel = panel;
      /** @type {Banner[]} */ this.items = [];
      this.revision = 0;
      this.busy = false;
      this.dirty = false;
      this.section = document.createElement('section');
      this.section.className = 'card';
      this.section.hidden = true;
      this.section.dir = 'rtl';
      const heading = document.createElement('h3');
      heading.textContent = 'مدیریت بنرهای اپلیکیشن';
      const help = document.createElement('p');
      help.textContent = 'افزودن، خاموش‌کردن و مرتب‌سازی بنرهای صفحهٔ اصلی اپ. تصویر اختیاری باید مسیر یک فایل PNG، JPG یا WebP در /assets/ همین سامانه باشد. تغییرها پس از ذخیره و بازکردن مجدد صفحهٔ اصلی اپ نمایش داده می‌شوند.';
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
        this.dirty = false; this.status.textContent = 'بنرها ذخیره شدند.'; this.render();
      } catch (error) {this.status.textContent = error instanceof Error ? error.message : 'ذخیره ناموفق بود.';}
      finally {this.busy = false; this.save.disabled = false; this.list.querySelectorAll('fieldset').forEach(fieldset => {fieldset.disabled = false;});}
    }
    render() {
      this.list.replaceChildren(); this.add.disabled = this.items.length >= 20;
      this.items.forEach((item, index) => {
        const box = document.createElement('fieldset'); box.style.cssText = 'margin-block:16px;padding:16px;display:grid;gap:12px;min-width:0';
        const legend = document.createElement('legend'); legend.textContent = `بنر ${index + 1}`; box.append(legend);
        /** @param {'title'|'description'|'image_url'} key @param {string} label @param {number} max */
        const field = (key, label, max) => {
          const wrap = document.createElement('label'); wrap.textContent = label;
          const input = key === 'description' ? document.createElement('textarea') : document.createElement('input');
          input.value = item[key]; input.maxLength = max; input.required = key === 'title';
          input.style.cssText = 'display:block;width:100%;box-sizing:border-box;margin-top:6px';
          input.addEventListener('input', () => {item[key] = input.value; this.dirty = true;}); wrap.append(input); box.append(wrap);
        };
        field('title', 'عنوان', 160); field('description', 'توضیحات', 1000); field('image_url', 'مسیر تصویر (اختیاری)', 512);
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
