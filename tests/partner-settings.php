<?php
declare(strict_types=1);
if(!is_file(dirname(__DIR__).'/fixture-only')) exit(1);
function check($ok){if(!$ok)throw new RuntimeException('check failed');}
function rejected($fn,$code=422){
    try {$fn();}catch(DomainException $ex){check($ex->getCode()===$code);return;}
    throw new RuntimeException('missing validation');
}
function auth($roles){check($roles===['admin']);throw new DomainException('blocked',403);}
$p='/api/manage/partner-settings';
try {require dirname(__DIR__).'/lib/partner-settings.php';exit(1);}catch(DomainException $e){check($e->getCode()===403);}
$p='';
$data=PartnerSettings::read();
foreach(['opening'=>19,'interval'=>0,'columns'=>6,'minimum'=>-1,'theme'=>'bad','busy'=>'<script>','wallet'=>1,'extra'=>true] as $k=>$v)
    rejected(fn()=>PartnerSettings::save([$k=>$v]+$data));
$bad=$data;
$bad['nav'][0]['id']='orders';
rejected(fn()=>PartnerSettings::save($bad));
$bad=$data;
$bad['actions'][0]['icon']='unknown';
rejected(fn()=>PartnerSettings::save($bad));
$updated=PartnerSettings::save(['opening'=>10,'closing'=>17,'theme'=>'green']+$data);
check($updated['revision']===1 && PartnerSettings::read()===$updated);
rejected(fn()=>PartnerSettings::save($data),409);
require dirname(__DIR__).'/lib/order-intake.php';
$policy=(new GpOrderIntakePolicyRepository(dirname(__DIR__).'/config/order-intake.yaml'))->load();
$intake=new GpOrderIntake($policy);
$time=fn($hour)=>new DateTimeImmutable("2026-12-20 $hour:00:00",new DateTimeZone('Asia/Tehran'));
rejected(fn()=>$intake->assertOpen([],$time(9)),409);
$intake->assertOpen([],$time(10));
rejected(fn()=>$intake->assertOpen([],$time(17)),409);
rejected(fn()=>$intake->assertOpen(['settings'=>['order_intake_enabled'=>false]],$time(12)),409);
