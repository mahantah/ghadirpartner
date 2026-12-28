<?php
declare(strict_types=1);

final class PartnerSettings {
    public const FILE = __DIR__.'/../assets/partner-settings.json';

    public static function read(): array {
        return self::validate(json_decode(file_get_contents(self::FILE),true,32,JSON_THROW_ON_ERROR));
    }

    private static function ensure(bool $ok): void {
        if (!$ok) throw new DomainException('تنظیمات نامعتبر است. مقادیر فرم را بررسی کنید.',422);
    }

    private static function text($v, int $max): void {
        self::ensure(is_string($v) && preg_match('/^[^\p{Cc}<>\x{202A}-\x{202E}]{0,'.$max.'}$/uD',$v)===1 && strlen($v)<=3*$max);
    }

    public static function validate(array $data): array {
        self::ensure(count($data)===13);
        foreach (['revision'=>[0,2147483646],'minimum'=>[0,2147483647],'columns'=>[2,3],
                  'interval'=>[3,30],'opening'=>[0,23],'closing'=>[1,24]] as $key=>[$min,$max]) {
            $v=$data[$key]??null;
            self::ensure(is_int($v)&&$v>=$min&&$v<=$max);
        }
        self::ensure($data['opening']<$data['closing']);
        self::ensure(in_array($data['theme']??null,['teal','blue','green'],true));
        foreach (['wallet','banners'] as $key) self::ensure(is_bool($data[$key]??null));
        foreach (['notice','busy'] as $key) self::text($data[$key]??null,140);
        foreach (['actions'=>['documents','offers','new','serials','catalog','summary'],
                  'nav'=>['home','catalog','new','orders']] as $group=>$allowed) {
            $rows=$data[$group]??null;
            self::ensure(is_array($rows)&&array_values($rows)===$rows&&count($rows)===count($allowed));
            foreach ($rows as $item) {
                self::ensure(is_array($item)&&count($item)===($group==='nav'?2:4));
                $index=array_search($item['id']??null,$allowed,true);
                self::ensure($index!==false);
                unset($allowed[$index]);
                self::text($item['label']??null,18);
                self::ensure(trim($item['label'])!=='');
                if ($group==='actions') {
                    self::ensure(is_bool($item['visible']??null));
                    self::ensure(in_array($item['icon']??null,['Wallet','Price','Cart','Receipt','Serials','Report',
                        'Card','Bank','Truck','Account','Fingerprint','Gift'],true));
                }
            }
        }
        return $data;
    }

    public static function save(array $data):array {
        self::validate($data);
        $lock=fopen(dirname(__DIR__).'/storage/partner-settings.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Settings locked');
        $tmp=self::FILE.'.'.bin2hex(random_bytes(6)).'.tmp';
        try {
            $current=self::read();
            foreach (['minimum','opening','closing'] as $key) self::ensure($current[$key]===$data[$key]);
            if ($current['revision']!==$data['revision']) throw new DomainException('مدیر دیگری تنظیمات را تغییر داده است. دوباره دریافت کنید.',409);
            ++$data['revision'];
            self::validate($data);
            $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if (file_put_contents($tmp,$json)!==strlen($json) || !rename($tmp,self::FILE)) throw new RuntimeException('Settings not saved');
            return $data;
        } finally {
            if (is_file($tmp)) unlink($tmp);
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }
}

if (($p??'')==='/api/manage/partner-settings') {
    auth(['admin']);
    header('Cache-Control: no-store');
    if ($m==='GET') out(PartnerSettings::read());
    if ($m!=='POST') fail('روش نامعتبر',405);
    if (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN']!=='https://ghadirpartner.ir') fail('مبدأ نامعتبر',403);
    if (trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0])!=='application/json') fail('نوع درخواست نامعتبر',415);
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>32768) fail('حجم بیش از حد',413);
    try { $saved=PartnerSettings::save(input()); }
    catch (DomainException $e) {fail($e->getMessage(),$e->getCode());}
    catch (Throwable $e) {fail('تنظیمات ذخیره نشد. دسترسی نوشتن سرور را بررسی کنید.',503);}
    out($saved);
}
