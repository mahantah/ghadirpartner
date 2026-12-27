<?php
require dirname(__DIR__).'/lib/guest-catalog.php';
function verifyGuest($ok){if(!$ok)throw new RuntimeException('Guest policy mismatch');}
$p=['name'=>'X','serial_required'=>true,'secret'=>'private','prices'=>array_fill_keys(['panel_cash','panel_7d','panel_1m','serial_1_50','serial_51_200','sales_agent'],100)];
$s=['customers'=>[['mobile'=>'private']],'products'=>[$p+['id'=>1],['name'=>'hidden','hidden'=>true]+$p,['name'=>'deleted','deleted'=>true]+$p,['name'=>'bag','stock'=>17,'price'=>5]],'inventory'=>[['product'=>'X','order_id'=>1],['product'=>'X','warehouse_id'=>2]]];
$s['products'][0]['prices']['cost']=500;
$rows=PartnerGuestCatalog::rows($s,1);
verifyGuest($rows===[['name'=>'X','available'=>false,'prices'=>$p['prices']],['name'=>'bag','available'=>true,'prices'=>['panel_cash'=>5]]]);
$s['inventory'][]=['product'=>'X','serial'=>'private'];
verifyGuest(PartnerGuestCatalog::rows($s,1)[0]['available']===true);
foreach([[],['visible_price_groups'=>['agent']],['sales_channel'=>'rep','rep_role'=>'agent'],['sales_channel'=>'agent','deleted'=>true],['sales_channel'=>'agent','parent_marketer_id'=>1]] as $c)verifyGuest(!PartnerGuestCatalog::agent($c));
verifyGuest(PartnerGuestCatalog::agent(['sales_channel'=>'agent']));
verifyGuest(PartnerGuestCatalog::agent(['rep_role'=>'sales_agent']));
echo 'Guest tests passed';