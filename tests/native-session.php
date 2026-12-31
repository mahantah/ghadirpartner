<?php
declare(strict_types=1);
require dirname(__DIR__).'/lib/native-session.php';
function verifyNative($ok){if(!$ok)throw new RuntimeException('Native session test failed');}
$user=['id'=>2,'active'=>true,'customer_id'=>7,'roles'=>['customer'],'password_hash'=>'fixture'];
verifyNative(PartnerNativeSession::eligible($user));
foreach([['roles'=>['admin']],['roles'=>['customer','sales']],['customer_id'=>0],['active'=>false]] as $change){
    verifyNative(!PartnerNativeSession::eligible($change+$user));
}
verifyNative(PartnerNativeSession::binding($user)!==PartnerNativeSession::binding(['password_hash'=>'changed']+$user));
