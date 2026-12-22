const {router,page}=require('../scripts/stage-quantity-offers.cjs');
const assert=require('node:assert/strict');
const manifest=JSON.parse(require('node:fs').readFileSync('config/offer-product-scope-release.yaml','utf8'));
for (const file of ['index.php','partners/index.php']) {
 const anchors=manifest.operations.filter(o=>o.file===file).map(o=>o.new).join('\n');
 const input=anchors+"\n$offer=offer_by_code($s,$promoInput,(int)$x['customer_id']);";
 const output=router(input,file!=='index.php');
 assert.equal(output.includes('usage_offer_id'),file==='index.php');
 for(const key of ['GpOfferRedemption::used','GpOfferProductScope::qualifies','GpOfferRedemption::policy','isset($revisionIndex)']) assert(output.includes(key));
 assert.throws(()=>router(output,file!=='index.php'));
}
const html='<script src="/assets/offer-plan-code.js?v=1"></script><script src="/assets/sales-plans-menu-v1.js?v=1"></script>';
assert.equal(page(html).split('&quantity=1').length,3);
console.log('PASS: reviewed router anchors and cache versions');
