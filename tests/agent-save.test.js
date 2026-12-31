const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const code = require('node:fs').readFileSync('assets/plans-icon-agent-lock-v1.js','utf8');
for (const mode of ['confirmed','rep','timeout','parent','marketer','wrong customer']) {
  test('save agent '+mode, async () => {
    let posts=0, success=0, errors=0;
    const ctx={document:{querySelector:q=>q.includes(':checked')?{value:'agent'}:null,
      getElementById:()=>null},setTimeout(){},setInterval(){},toast(){success++},
      alert(){errors++},CUST:[{id:7,sales_channel:'rep'}],__gpCoopLock:{7:{sales_channel:'rep'}},
      async req(url,opt){
        if(opt.method==='POST'){
          posts++;
          const data=JSON.parse(opt.body);
          assert.equal(data.sales_channel,'agent');
          assert.equal(data.parent_marketer_id,0);
          assert.equal(data.is_marketer,false);
          if(mode==='timeout')throw Error('timeout');
          return data;
        }
        assert.match(url,/customers\?_=/);
        return [{id:mode==='wrong customer'?8:7,sales_channel:mode==='rep'?'rep':'agent',
          parent_marketer_id:mode==='parent'?1:0,is_marketer:mode==='marketer'}];
      }};
    ctx.window=ctx;
    vm.runInNewContext(code,ctx);
    await Promise.all([ctx.saveCustomer(7),ctx.saveCustomer(7)]);
    assert.equal(posts,1);
    assert.equal(success,Number(mode==='confirmed'));
    assert.equal(errors,1-success);
    if(mode==='timeout'||mode==='rep')assert.equal(ctx.CUST[0].sales_channel,'rep');
  });
}
