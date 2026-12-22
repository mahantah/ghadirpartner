/** Stage only reviewed anchors in a new, private directory. */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
function once(text, anchor, replacement) {
  const parts = text.split(anchor);
  if (parts.length !== 2) throw Error('Missing or ambiguous quantity offer anchor: '+anchor);
  return parts.join(replacement);
}
function router(text, partner) {
  const get = "if($p==='/api/offers'&&$m==='GET'){";
  if (!partner) text = once(text,get,get+`
    if (isset($_GET['usage_offer_id'])) {
        require __DIR__.'/lib/offer-usage-route.php';
        return;
    }
`);
  const save = "$item['max_uses']=$gpOfferLimit;";
  text = once(text,save,save+`
    try {
        $item['max_uses']=GpOfferProductScope::limit($item);
        $item=array_replace($item,GpOfferRedemption::policy($x,$oldOfferIndex>=0?$s['special_offers'][$oldOfferIndex]:[]));
    } catch(InvalidArgumentException $error) { fail($error->getMessage(),422); }
`);
  text = once(text,"function offer_by_code($s,$code,$customerId){","function offer_by_code($s,$code,$customerId,$editingOrderId=0){");
  text = once(text,'if(GpOfferProductScope::exhausted($s,$o))',`
    if (GpOfferRedemption::used($s,(int)$o['id'],(int)$customerId,(int)$editingOrderId))
        fail('این مشتری قبلاً از این طرح استفاده کرده است.',409);
    if(GpOfferProductScope::exhausted($s,$o,(int)$editingOrderId))`);
  const call = "$offer=offer_by_code($s,$promoInput,(int)$x['customer_id']);";
  if (text.includes(call))
    text = once(text,call,"$offer=offer_by_code($s,$promoInput,(int)$x['customer_id'],isset($revisionIndex)?(int)$revisionId:0);");
  const discount = 'return GpOfferProductScope::discount($offer,$items);';
  return once(text,discount,`
    if (!GpOfferProductScope::qualifies($offer,$items))
        fail('تعداد کل دستگاه‌ها باید بیشتر از '.(int)$offer['quantity_above'].' باشد.',422);
    `+discount);
}
function page(text) {
  for (const asset of ['offer-plan-code.js','sales-plans-menu-v1.js']) {
    const matches = text.match(new RegExp('/assets/'+asset.replace('.', '[.]')+'[?][^"]+', 'g')) || [];
    if (matches.length !== 1 || matches[0].includes('quantity=')) throw Error('Unexpected asset: '+asset);
    text = once(text,matches[0],matches[0]+'&quantity=1');
  }
  return text;
}
module.exports = {router,page};
if (require.main === module) {
  const [src,dest] = process.argv.slice(2);
  if (!src || !dest || fs.existsSync(dest)) throw Error('Supply source and an unused output directory');
  const files = new Map();
  for (const key of ['index.php','partners/index.php','app.html']) {
    const content = fs.readFileSync(path.join(src,key),'utf8');
    files.set(key,key==='app.html'?page(content):router(content,key==='partners/index.php'));
  }
  for (const key of ['lib/offer-product-scope.php','lib/offer-redemption.php','lib/offer-usage-route.php','assets/offer-plan-code.js','assets/sales-plans-menu-v1.js'])
    files.set(key,fs.readFileSync(path.join(__dirname,'..',key)));
  for (const [key,data] of files) {
    fs.mkdirSync(path.dirname(path.join(dest,key)),{recursive:true,mode:0o700});
    fs.writeFileSync(path.join(dest,key),data,{flag:'wx',mode:0o600});
  }
}
