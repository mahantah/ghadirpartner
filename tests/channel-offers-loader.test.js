const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const src = require('fs').readFileSync('assets/channel-offers-loader.js','utf8');
function setup() {
  const calls = [], host = {replaceChildren(m){this.message=m;}};
  const env = {performance:{now:()=>1}, PORTAL_OFFERS:[], products:[{name:'Demo'}],
    document:{createElement:()=>({setAttribute(){},appendChild(b){this.retry=b;}})},
    $:id=>id==='portalOffers'?host:{value:''},gpRenderChannelOffers(rows){env.rows=rows;},
    req:async path=>{
      calls.push(path);
      if(env.offline)throw new TypeError('NetworkError');
      return path==='/api/catalog'?env.products:[{id:1}];
    }};
  vm.runInNewContext(src,env);
  return {env,calls,host};
}
test('agent tab startup and repeated layout passes use only two reads',async()=>{
  const {env,calls}=setup();
  await Promise.all(Array.from({length:6},()=>env.loadPortalOffers('channel')));
  await env.loadPortalOffers('channel');
  assert.deepEqual(calls,['/api/catalog','/api/offers']);
  assert.equal(env.rows.length,1);
  await env.loadPortalOffers();
  assert.equal(calls.length,4);
});
test('bad responses preserve data and allow retry',async()=>{
  for(const bad of [null,{},'<html>timeout</html>',[null],'network']){
    const {env,host}=setup();
    env.products=bad;env.offline=bad==='network';
    await env.loadPortalOffers('channel');
    assert.equal(env.rows,undefined);
    env.offline=false;env.products='{"products":[{"name":"Demo"}]}';
    await host.message.retry.onclick();
    assert.equal(env.rows[0].name,'Demo');
  }
});
