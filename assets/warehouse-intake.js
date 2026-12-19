(() => {
  "use strict";
  const url = "/api/warehouse/intake-suppliers";
  function setup() {
    const field = document.getElementById("whSupplier");
    if (!field || field.tagName === "SELECT") return;
    const select = document.createElement("select");
    select.id = field.id;
    select.required = true;
    select.setAttribute("aria-label","تأمین‌کننده دستگاه");
    field.replaceWith(select);
    const group = document.createElement("details");
    const title = document.createElement("summary");
    title.textContent = "افزودن تأمین‌کننده دستگاه";
    const name = document.createElement("input");
    name.placeholder = "نام تأمین‌کننده";
    name.setAttribute("aria-label", name.placeholder);
    name.maxLength = 90;
    const add = document.createElement("button");
    add.type = "button";
    add.textContent = "ثبت و انتخاب";
    const status = document.createElement("small");
    status.setAttribute("role","status");
    group.append(title,name,add);
    select.after(group,status);
    let version = 0;
    function fill(names, value) {
      select.replaceChildren(new Option("انتخاب تأمین‌کننده (الزامی)",""));
      for (const n of names) select.add(new Option(n,n));
      select.value = names.includes(value) ? value : "";
    }
    fill([], "");
    async function refresh(save) {
      const current = ++version;
      if (save) add.disabled = true;
      status.textContent = "در حال دریافت فهرست…";
      try {
        const data = await req(url,save ? {method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({name:name.value.trim()})} : {});
        if (current !== version) return;
        fill(data.names,data.name || select.value);
        status.textContent = save ? "تأمین‌کننده انتخاب شد" : "";
        if (save) { name.value=""; group.open=false; }
      } catch (e) { if (current === version) status.textContent=e.message; }
      finally { if (save) add.disabled=false; }
    }
    add.onclick = () => refresh(true);
    name.onkeydown = e => { if(e.key==="Enter"){ e.preventDefault(); add.click(); } };
    select.onfocus = () => { if(!add.disabled) refresh(false); };
    for (const key of ["saveWarehouseFile","saveWarehouseCarton"]) {
      const original=window[key];
      if (original) window[key]=function(...args) {
        if (!select.value) { select.reportValidity(); select.focus(); return; }
        return original.apply(this,args);
      };
    }
    const observer = new IntersectionObserver(entries=>{
      if (entries.some(e=>e.isIntersecting) && !add.disabled) refresh(false);
    });
    observer.observe(select);
  }
  function quantities() {
    const products=document.getElementById("products");
    if (!products) return;
    const card=document.createElement("details");
    card.className="card";
    const title=document.createElement("summary");
    title.textContent="افزودن و اصلاح موجودی کالاهای بدون سریال";
    const list=document.createElement("div");
    const reload=document.createElement("button");
    reload.type="button"; reload.className="btnlight"; reload.textContent="به‌روزرسانی";
    card.append(title,reload,list);
    products.prepend(card);
    const path="/api/warehouse/manual-quantity";
    async function load(){
      reload.disabled=true;
      list.textContent="در حال دریافت…";
      try {
        const {items}=await req(path);
        list.textContent=items.length?"":"کالای بدون سریال ثبت نشده است.";
        for (const item of items) {
          const row=document.createElement("div");
          row.className="toolbar";
          const label=document.createElement("strong");
          const update=()=>label.textContent=item.name+" · موجودی "+item.stock.toLocaleString("fa-IR");
          update();
          const input=document.createElement("input");
          input.inputMode="numeric"; input.placeholder="تعداد";
          input.setAttribute("aria-label","تعداد "+item.name);
          const status=document.createElement("small");
          status.setAttribute("role","status");
          row.append(label,input);
          for (const mode of ["add","set"]) {
            const button=document.createElement("button");
            button.type="button";
            button.textContent=mode==="add"?"افزودن به موجودی":"ثبت موجودی جدید";
            button.onclick=async()=>{
              const digits=input.value.trim().replace(/[۰-۹٠-٩]/g,d=>String(d.charCodeAt(0)%16));
              if (!/^\d+$/.test(digits)||Number(digits)>2147483647) {status.textContent="تعداد صحیح وارد کنید";return;}
              const amount=Number(digits);
              if(mode==="set"&&!confirm("موجودی "+item.name+" به "+amount.toLocaleString("fa-IR")+" تغییر کند؟"))return;
              const controls=row.querySelectorAll("button,input");
              controls.forEach(c=>c.disabled=true);
              try{
                const result=await req(path,{method:"POST",headers:{"Content-Type":"application/json"},
                  body:JSON.stringify({name:item.name,amount,expected:item.stock,mode})});
                item.stock=result.stock;
                input.value="";update();status.textContent="ثبت شد";
              }catch(e){status.textContent=e.message;}
              finally{controls.forEach(c=>c.disabled=false);}
            };
            row.append(button);
          }
          row.append(status);
          list.append(row);
        }
      } catch(e){list.textContent=e.message;}
      finally{reload.disabled=false;}
    }
    reload.onclick=load;
    card.ontoggle=()=>{if(card.open)load();};
    const observer=new IntersectionObserver(()=>{card.hidden=!has("admin");});
    observer.observe(products);
  }
  window.addEventListener("DOMContentLoaded",quantities);
  window.addEventListener("DOMContentLoaded",setup);
})();
