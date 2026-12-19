<?php
declare(strict_types=1);

final class GpIntake {
    public static function manual(array $product): bool {
        return array_key_exists('serial_required',$product) && in_array($product['serial_required'],[false,0,'0'],true);
    }
    public static function quantity($value): int {
        if (!is_int($value) || $value<0 || $value>2147483647) fail('تعداد صحیح و نامنفی وارد کنید',422);
        return $value;
    }
    public static function change(array &$state, array $request):array {
        $name=$request['name']??null;
        $amount=self::quantity($request['amount']??null);
        $expected=self::quantity($request['expected']??null);
        $mode=$request['mode']??null;
        if (!is_string($name) || !in_array($mode,['set','add'],true)) fail('درخواست نامعتبر',422);
        foreach ($state['products'] as &$product) {
            if (($product['name']??null)!==$name) continue;
            if (!self::manual($product)) fail('موجودی این مدل از سریال محاسبه می‌شود',422);
            $previous=(int)($product['stock']??0);
            if ($previous!==$expected) fail('موجودی تغییر کرده، فهرست را به‌روز کنید',409);
            $next=self::quantity($mode==='set'?$amount:$previous+$amount);
            $product['stock']=$next;
            if (isset($product['sellable_stock'])) {
                $product['sellable_stock']=min($next,max(0,(int)$product['sellable_stock']+$next-$previous));
            }
            return ['name'=>$name,'stock'=>$next];
        }
        fail('کالا یافت نشد',404);
    }
    public static function name($v): string {
        if (!is_string($v) || !preg_match('/^[\p{L}\p{N} ()‌._&\-،]+$/uD',$v)) fail('نام تأمین‌کننده معتبر نیست',422);
        $name = trim(preg_replace('/ +/u',' ',strtr($v,['ي'=>'ی','ك'=>'ک'])));
        if (!preg_match('/[\p{L}\p{N}]/u',$name) || strlen($name)>190) fail('نام تأمین‌کننده الزامی است',422);
        return $name;
    }
    public static function directory(?string $add=null): array {
        $path=dirname(__DIR__).'/storage/warehouse-intake-suppliers.php';
        $guard="<?php exit; ?>\n";
        $lock=fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) fail('دسترسی به فهرست ممکن نشد',503);
        try {
            $list=[];
            if (is_file($path)) {
                $text=file_get_contents($path);
                if (substr($text,0,strlen($guard))!==$guard) fail('فهرست معتبر نیست',503);
                $list=json_decode(substr($text,strlen($guard)),true,32,JSON_THROW_ON_ERROR);
            }
            if ($add!==null && !in_array($add,$list,true)) {
                $list[]=$add;
                sort($list,SORT_STRING);
                $data=$guard.json_encode($list,JSON_THROW_ON_ERROR);
                $tmp=dirname($path).'/.warehouse-intake-suppliers-new.php';
                if (file_put_contents($tmp,$data)!==strlen($data) || !rename($tmp,$path)) fail('ثبت انجام نشد',503);
            }
            return $list;
        } finally {flock($lock,LOCK_UN);fclose($lock);}
    }
    public static function checkSupplier($value): void {
        if (!in_array(self::name($value),self::directory(),true)) fail('ابتدا تأمین‌کننده را از فهرست انتخاب کنید',422);
    }
}
if ($p==='/api/warehouse/intake-suppliers') {
    auth(['prep']);
    if ($m==='GET') out(['names'=>GpIntake::directory()]);
    if ($m==='POST') {
        if (explode(';',$_SERVER['CONTENT_TYPE']??'')[0]!=='application/json') fail('درخواست نامعتبر',415);
        $name=GpIntake::name(input()['name']??null);
        out(['name'=>$name,'names'=>GpIntake::directory($name)]);
    }
    fail('روش نامعتبر',405);
}
if (in_array($p,['/api/warehouse/import','/api/warehouse/import-file'],true)) {
    auth(['prep']);
    $intakeData=$p==='/api/warehouse/import-file'?$_POST:input();
    GpIntake::checkSupplier($intakeData['supplier']??null);
}

if ($p==='/api/warehouse/manual-quantity') {
    auth(['admin']);
    if ($m==='GET') out(db(false,static function($state){
        $items=[];
        foreach ($state['products']??[] as $product)
            if (GpIntake::manual($product)) $items[]=['name'=>$product['name'],'stock'=>(int)($product['stock']??0)];
        return ['items'=>$items];
    }));
    if ($m==='POST') {
        if (explode(';',$_SERVER['CONTENT_TYPE']??'')[0]!=='application/json') fail('درخواست نامعتبر',415);
        $request=input();
        out(db(true,static function(&$state) use ($request){return GpIntake::change($state,$request);}));
    }
    fail('روش نامعتبر',405);
}
