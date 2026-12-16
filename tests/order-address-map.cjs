'use strict';
const assert=require('node:assert/strict');
const {gpOdQuickHtml,gpOdShippingHtml}=require(process.argv[2] || '../assets/order-details-v2.js');
assert.throws(()=>require('../scripts/order-address-map.cjs')('unrecognized asset'),/Unexpected order details asset/);
global.has=()=>false;
global.shipHistory=()=>null;
const url='https://maps.google.com/?q=35.689200,51.389000';
const street='خیابان آزادی <دفتر>';
const saved=street+'\nنقشه: '+url;
for(const render of [gpOdQuickHtml,gpOdShippingHtml]){
  for(const order of [{shipping_address:saved},{delivery_address:{address:saved}},
    {shipping_address:street,delivery_address:{address:saved}}]){
    const html=render(order,{});
    assert.ok(html.includes('href="'+url+'"'));
    assert.ok(html.includes('مشاهده موقعیت روی نقشه'));
    assert.ok(html.includes('&lt;دفتر&gt;'));
    assert.equal(html.split(url).length,2);
    assert.ok(html.includes('rel="noopener noreferrer"'));
  }
  for(const address of [street,saved.replace('35.689200','95.000000'),saved.replace('google.com','example.org'),saved+'" onclick="bad']){
    assert.ok(!render({shipping_address:address},{}).includes('href='));
  }
  assert.ok(!render({},{address:saved}).includes('href='));
}
assert.ok(gpOdShippingHtml({shipping_address:saved},{}).includes('۳۵.۶۸۹۲۰۰,۵۱.۳۸۹۰۰۰'));
console.log('Order map links passed: overview, shipping, snapshots, legacy and malformed addresses.');
