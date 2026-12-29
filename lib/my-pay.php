<?php
declare(strict_types=1);
const MY_PAY_URL='https://ghadirpartner.ir/my-payment.php';
const MY_PAY_DIGEST='d7a3a95cdb72da595c8e5b70f1ab01e77a04a06db3b8985955d25687f509da27';

function myPaySave(string $file,array $data):void {
    $tmp=$file.'.'.bin2hex(random_bytes(8));
    $json=json_encode($data,JSON_THROW_ON_ERROR);
    try {
        if(file_put_contents($tmp,$json)!==strlen($json)||!rename($tmp,$file))throw new RuntimeException();
    } finally {if(is_file($tmp))unlink($tmp);}
}
function myPayRead(string $file):array {
    if(!is_file($file))throw new DomainException('not_found',404);
    return json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
}
function myPayRun($bank,string $dir,string $action,array $input):array {
    $invoice=$input['invoice']??'';
    if($action==='pay'||$action==='callback'){
        $id=$input['id']??'';
        if(!is_string($id)||!preg_match('/^[a-f0-9]{20}$/D',$id))throw new DomainException('not_found',404);
        $invoice=myPayRead($dir.'/id-'.$id)['invoice'];
    }
    if(!is_string($invoice)||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$invoice))throw new DomainException('invalid_invoice',422);
    $file=$dir.'/bill-'.hash('sha256',$invoice);
    if($action!=='create'&&!is_file($file))throw new DomainException('not_found',404);
    $amount=$input['amount_toman']??null;
    if($action==='create'){
        if(!is_int($amount)||$amount<1)throw new DomainException('invalid_amount',422);
        $rials=$bank->rials($amount);
    }
    $lock=fopen($file.'.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new DomainException('busy',409);
    try{
        if($action==='create'&&!is_file($file)){
            $id=bin2hex(random_bytes(10));
            $token=$bank->tokenize($id,$rials);
            $p=compact('invoice','id','rials','token')+['expires'=>time()+$bank->tokenLifetime(),'reference'=>null];
            myPaySave($dir.'/id-'.$id,['invoice'=>$invoice]);
            myPaySave($file,$p);
        }else $p=myPayRead($file);
        if(isset($id)&&$p['id']!==$id)throw new DomainException('not_found',404);
        if($action==='create'&&$rials!==$p['rials'])throw new DomainException('invoice_conflict',409);
        if($action==='callback'&&(!is_string($input['token']??null)||!hash_equals($p['token'],$input['token'])))throw new DomainException('invalid_callback',403);
        if(!$p['reference']&&in_array($action,['status','callback'],true)){
            $row=$bank->inquiry($p['id']);
            if($row&&$bank->matches($row,$p)){
                if(($row['isVerified']??null)===false){
                    $bank->confirm($row);
                    $row=$bank->inquiry($p['id']);
                }
                if($row&&($row['isVerified']??null)===true&&$bank->matches($row,$p)){
                    $p['reference']=$row['retrievalReferenceNumber'];
                    myPaySave($file,$p);
                }
            }
        }
        $status=$p['reference']?'paid':(time()>=$p['expires']?'expired':'pending');
        if($action==='pay'&&$status==='pending')return ['token'=>$p['token']];
        $result=['invoice'=>$invoice,'amount_toman'=>intdiv($p['rials'],10),'status'=>$status,'reference'=>$p['reference']];
        if($status==='pending')$result['url']=MY_PAY_URL.'?pay='.$p['id'];
        return $result;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
