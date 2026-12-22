const {test} = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../assets/sales-plans-menu-v1.js'), 'utf8');

function fixture() {
  const fields = {};
  for (const id of ['gpPlanTitle','gpPlanExisting','gpPlanPageMsg','gpPlanSubmit','gpPlanRefresh','gpPlanLoadError','gpPlanTable']) {
    fields[id]={value:'',textContent:'',innerHTML:''};
  }
  const calls=[];
  const ctx = vm.createContext({
    calls, fields, setTimeout(){},
    document:{getElementById:id=>fields[id],querySelector:()=>null,querySelectorAll:()=>[]},
    gpOfferPlanEditor:{read:()=>({}),fill(){}},
    rows:[{id:42,title:'new',active:true}],
    async req(url,options) {
      calls.push({url,options});
      if (url.endsWith('/save')) {
        if (ctx.failSave) throw Error('خطای ثبت');
        return {ok:true};
      }
      if (ctx.failRead) throw Error('offline');
      return ctx.rows;
    }
  });
  vm.runInContext("var window = this; let PORTAL_OFFERS = []; window.PORTAL_OFFERS = [{id:1,title:'stale'}];",ctx);
  vm.runInContext(source,ctx);
  return ctx;
}

test('refresh both offer lists after a single save and retain confirmation',async()=>{
  const c=fixture(), f=c.fields;
  f.gpPlanTitle.value='new';
  await Promise.all([c.gpSavePlanPage(),c.gpSavePlanPage()]);
  assert.deepEqual(c.calls.map(x=>x.url),['/api/offers/save','/api/offers']);
  assert.equal(c.calls[1].options.cache,'no-store');
  assert.match(f.gpPlanPageMsg.textContent,/موفقیت/);
  assert.match(f.gpPlanTable.innerHTML,/new/);
  assert.match(f.gpPlanExisting.innerHTML,/new/);
  assert.equal(vm.runInContext('PORTAL_OFFERS[0].id',c),42);
  assert.equal(f.gpPlanSubmit.disabled,false);
  f.gpPlanExisting.value='42';
  c.failRead=true;
  await c.gpSavePlanPage();
  assert.equal(JSON.parse(c.calls[2].options.body).id,42);
  assert.match(f.gpPlanLoadError.textContent,/به‌روز نشد/);
  assert.match(f.gpPlanPageMsg.textContent,/موفقیت/);
  assert.match(f.gpPlanTable.innerHTML,/new/);
});

test('reject invalid form or failed save without clearing fields',async()=>{
  const c=fixture(), f=c.fields;
  await c.gpSavePlanPage();
  assert.equal(c.calls.length,0);
  f.gpPlanTitle.value='keep';
  c.failSave=true;
  await c.gpSavePlanPage();
  assert.equal(f.gpPlanTitle.value,'keep');
  assert.equal(f.gpPlanPageMsg.textContent,'خطای ثبت');
  assert.equal(f.gpPlanSubmit.disabled,false);
});
