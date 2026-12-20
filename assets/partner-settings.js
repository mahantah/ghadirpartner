(() => {
  "use strict";
  const panel = document.getElementById("settings");
  if (!panel || document.getElementById("gpPartnerCenter")) return;
  const make = (tag,text) => {const e=document.createElement(tag);if(text)e.textContent=text;return e;};
  const button = (text,fn) => {const b=make("button",text);b.type="button";b.onclick=fn;return b;};
  const dialog=make("dialog");
  dialog.id="gpPartnerCenter";dialog.dir="rtl";dialog.setAttribute("aria-label","مدیریت اپلیکیشن");
  document.body.append(dialog);
  const title=make("header");
  const close=button("بستن",()=>dialog.close());
  title.append(make("h2","مدیریت اپلیکیشن"),close);
  const status=make("p");status.setAttribute("role","status");
  const form=make("form"), links=make("section");
  const reload=button("دریافت مجدد",()=>load());
  const save=make("button","ذخیره تنظیمات");save.type="submit";
  const foot=make("footer");foot.append(save,reload);
  const body=make("div");form.append(body,foot);
  dialog.append(title,links,status,form);
  let draft, original, busy=false;
  const url="/api/manage/partner-settings";
  const label={home:"پیشخوان",catalog:"قیمت و موجودی",new:"ثبت سفارش",orders:"سفارش‌های من",
    documents:"فاکتورها",offers:"طرح‌ها",serials:"سریال‌ها",summary:"گزارش‌ها"};
  const icons={Wallet:"کیف پول",Price:"برچسب قیمت",Cart:"سبد",Receipt:"فاکتور",Serials:"بارکد",Report:"نمودار",
    Card:"کارت",Bank:"بانک",Truck:"ارسال",Account:"کاربر",Fingerprint:"اثر انگشت",Gift:"هدیه"};
  const open=()=>{
    if(!has("admin"))return;
    if(!dialog.open)dialog.showModal();
    if(!busy){draft=null;body.replaceChildren();load();}
  };
  const entry=button("مدیریت اپلیکیشن",open);entry.className="adminOnly";entry.id="gpManageApp";
  panel.prepend(entry);
  const menu=document.querySelector("#gpSystem .nav-submenu");
  if(menu){
    const link=button("مدیریت اپلیکیشن",open);link.className="adminOnly";link.id="gpManageAppLink";
    menu.append(link);
  }
  function jump(tab,heading){
    dialog.close();
    show(tab);
    if(typeof setSidebar==="function")setSidebar(false);
    const anchor=document.getElementById(tab);
    const target=heading?Array.from(anchor.querySelectorAll("h3")).find(h=>h.textContent.includes(heading)):anchor;
    (target||anchor).scrollIntoView({block:"center"});
  }
  for(const [text,tab,heading] of [
    ["مدیریت بنرها","settings","مدیریت بنرهای اپلیکیشن"],["وضعیت سفارش‌گیری","settings","وضعیت سفارش‌گیری"],
    ["گزارش خطاها","settings","گزارش خطاهای اپ"],["دسترسی مشتریان","customers"],["محصولات و تصاویر","products"],
    ["قیمت و موجودی","portalAdmin","قیمت و موجودی پرتال"]])
    links.append(button(text,()=>jump(tab,heading)));
  links.append(button("نسخه‌های بازار",()=>{
    const link=document.querySelector("[data-gp-app-releases]");
    if(link){dialog.close();link.click();}else status.textContent="مدیریت نسخه‌ها در دسترس نیست.";
  }));
  function section(text){
    const area=make("fieldset");area.append(make("legend",text));body.append(area);return area;
  }
  function field(parent,text,obj,key,options){
    const wrap=make("label",text);
    const input=make(options && !Array.isArray(options)?"select":"input");
    input.name=key;
    if(input.tagName==="SELECT"){
      for(const [value,name] of Object.entries(options))input.add(new Option(name,value));
    }else if(typeof obj[key]==="boolean"){input.type="checkbox";input.checked=obj[key];}
    else if(Array.isArray(options)){input.type="number";input.min=options[0];input.max=options[1];input.required=true;}
    else{input.maxLength=key==="label"?18:140;input.required=key==="label";}
    input.value=String(obj[key]);
    input.oninput=()=>obj[key]=input.type==="checkbox"?input.checked:input.type==="number"?input.valueAsNumber:input.value;
    wrap.append(input);parent.append(wrap);
  }
  function render(){
    body.replaceChildren();
    const look=section("ظاهر و پیشخوان");
    field(look,"رنگ اصلی",draft,"theme",{teal:"فیروزه‌ای",blue:"آبی",green:"سبز"});
    field(look,"ستون میان‌برها",draft,"columns",[2,3]);
    field(look,"زمان هر بنر (ثانیه)",draft,"interval",[3,30]);
    field(look,"نمایش کارت کیف پول",draft,"wallet");
    field(look,"نمایش بنرها",draft,"banners");
    for(const group of ["actions","nav"]){
      const area=section(group==="actions"?"میان‌برها و آیکن‌ها":"منوی پایین");
      const draw=()=>{
        area.querySelectorAll(".gpLinkRow").forEach(e=>e.remove());
        draft[group].forEach((item,i,rows)=>{
          const row=make("div");row.className="gpLinkRow";
          field(row,label[item.id],item,"label");
          if(group==="actions"){field(row,"آیکن",item,"icon",icons);field(row,"نمایش",item,"visible");}
          for(const [step,name] of [[-1,"بالا"],[1,"پایین"]]){
            const j=i+step;
            const move=button(name,()=>{[rows[i],rows[j]]=[rows[j],rows[i]];draw();});
            move.disabled=j<0||j>=rows.length;move.setAttribute("aria-label",label[item.id]+" "+name);row.append(move);
          }
          area.append(row);
        });
      };draw();
    }
    const alerts=section("پیام‌های عمومی");
    field(alerts,"اطلاعیه پیشخوان",draft,"notice");
    field(alerts,"پیام شلوغی سرور (۵۰۳ و ۵۰۸)",draft,"busy");
    const schedule=section("ساعت سفارش‌گیری و نسخه");
    field(schedule,"شروع به وقت تهران",draft,"opening",[0,23]);
    field(schedule,"پایان به وقت تهران",draft,"closing",[1,24]);
    field(schedule,"حداقل کد نسخه (۰ یعنی غیرفعال)",draft,"minimum",[0,2147483647]);
    body.append(make("p","ساعت‌ها برای همه سفارش‌ها اعمال می‌شوند. تغییرات ظاهری هنگام اجرای مجدد اپ از نسخه ۵.۵۸ به بعد دریافت می‌شوند. همه مقادیر عمومی هستند. اطلاعات محرمانه وارد نکنید."));
  }
  async function load(write=false){
    if(busy)return;
    busy=true;save.disabled=reload.disabled=true;body.inert=true;
    status.textContent=write?"در حال ذخیره…":"در حال دریافت…";
    try{
      const data=await req(url,write?{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify(draft)}:{});
      if(!data || !Array.isArray(data.nav)||!Array.isArray(data.actions))throw Error("پاسخ سرور نامعتبر است.");
      draft=data;original=JSON.stringify(data);render();
      status.textContent=write?"تنظیمات ذخیره شد.":"تنظیمات فعلی دریافت شد.";dialog.scrollTop=0;
    }catch(e){status.textContent=String(e.message).includes("<")?"ارتباط با سرور برقرار نشد.":e.message;}
    finally{dialog.scrollTop=0;busy=false;body.inert=false;reload.disabled=false;save.disabled=!draft;}
  }
  form.onsubmit=e=>{
    e.preventDefault();
    if(!draft||busy)return;
    if(draft.opening>=draft.closing){status.textContent="شروع باید قبل از پایان باشد.";return;}
    const old=JSON.parse(original);
    if(draft.minimum>old.minimum&&!confirm("فقط اگر این نسخه در بازار منتشر شده است ادامه دهید. ورود نسخه‌های پایین‌تر مسدود می‌شود. ادامه می‌دهید؟"))return;
    if((old.opening!==draft.opening||old.closing!==draft.closing)&&!confirm("ساعات مجاز ثبت سفارش برای همه تغییر کند؟"))return;
    load(true);
  };
  dialog.addEventListener("close",()=>{if(!busy){draft=null;body.replaceChildren();}});
})();
