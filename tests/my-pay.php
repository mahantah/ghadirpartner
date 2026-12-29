<?php
require dirname(__DIR__).'/lib/my-pay.php';
class DemoBank{
 public $ok=false,$count=0,$amount=12000;
 function rials($t){return $t*10;}
 function tokenize($id,$r){$this->count++;return 'fixture';}
 function tokenLifetime(){return 600;}
 function inquiry($id){return ['isVerified'=>$this->ok,'retrievalReferenceNumber'=>'000000000022','amount'=>$this->amount];}
 function matches($row,$p){return $row['amount']===$p['rials'];}
 function confirm($row){$this->ok=true;}
}
function checkMy($x){if(!$x)throw new Exception('test failed');}
$b=new DemoBank();$d=sys_get_temp_dir().'/my-pay-'.bin2hex(random_bytes(6));mkdir($d,0700);
$i=['invoice'=>'DEMO-1','amount_toman'=>1200];
try{
$a=myPayRun($b,$d,'create',$i);checkMy($a['status']==='pending'&&$a['amount_toman']===1200);
checkMy($a===myPayRun($b,$d,'create',$i)&&$b->count===1);
foreach([0,-1,'1200',2400] as $v){
 try{myPayRun($b,$d,'create',['amount_toman'=>$v]+$i);throw new Exception();}catch(DomainException $e){checkMy(in_array($e->getCode(),[422,409]));}
}
$id=substr($a['url'],-20);
try{myPayRun($b,$d,'callback',['id'=>$id,'token'=>'wrong']);throw new Exception();}catch(DomainException $e){checkMy($e->getCode()===403);}
$b->amount=5;checkMy(myPayRun($b,$d,'status',$i)['status']==='pending'&&!$b->ok);
$b->amount=12000;checkMy(myPayRun($b,$d,'callback',['id'=>$id,'token'=>'fixture'])['status']==='paid');
checkMy(myPayRun($b,$d,'status',$i)['reference']==='000000000022');
checkMy(!isset(myPayRun($b,$d,'pay',['id'=>$id])['token']));
echo 'PASS';
}finally{foreach(glob($d.'/*') as $f)unlink($f);rmdir($d);}
