<?php
declare(strict_types=1);

if ($p !== '/api/native/app-errors') return;
header('Cache-Control: no-store');
$actor = $m === 'POST' ? auth(['customer']) : auth(['admin']);
if (!in_array($m, ['GET','POST'], true)) fail('روش نامعتبر',405);
$now = time();
$cutoff = $now - 30*86400;
$userId = (int)($actor['id'] ?? 0);
if ($userId < 1) fail('ورود الزامی است',401);
if ($m === 'POST') {
    if (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== 'https://ghadirpartner.ir') fail('مبدأ نامعتبر',403);
    if (trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]) !== 'application/json') fail('نوع نامعتبر',415);
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>32768) fail('حجم بیش از حد',413);
    $events = input()['events'] ?? null;
    if (!is_array($events) || !$events || count($events)>30) fail('گزارش نامعتبر',422);
    $items = [];
    foreach ($events as $row) {
        if (!is_array($row) || !is_int($row['time']??null) || $row['time'] < $cutoff*1000 || $row['time'] > ($now+900)*1000) fail('زمان نامعتبر',422);
        $safe = ['time'=>$row['time']];
        foreach (['code','version','screen','action','kind','site'] as $field) {
            $value = $row[$field]??null;
            if (!is_string($value) || !preg_match('~^[a-zA-Z0-9_.$:-]{0,90}$~D',$value)) fail('داده نامعتبر',422);
            $safe[$field] = $value;
        }
        if (!in_array($safe['action'],['submit','orders','users','catalog','addresses','hours','credit','payment','profile','service','app'],true)
            || !preg_match('/^(HTTP_[45][0-9]{2}|dns|tls|connection|timeout|crash|response|unexpected)$/D',$safe['code'])) fail('نوع خطا نامعتبر',422);
        $items[] = $safe;
    }
}
// Same protected storage as other app metadata, with a PHP guard against direct web reads.
$file = dirname(__DIR__).'/storage/partner-diagnostics.php';
$guard = "<?php exit; ?>\n";
$lock = fopen($file.'.lock','c');
if (!$lock || !flock($lock, LOCK_EX)) fail('ذخیره ممکن نشد',503);
try {
    $rows = [];
    if (is_file($file)) {
        $raw = file_get_contents($file);
        if (substr($raw,0,strlen($guard)) !== $guard) throw new RuntimeException('Invalid diagnostic index');
        $rows = json_decode(substr($raw,strlen($guard)),true,32,JSON_THROW_ON_ERROR);
        if (!is_array($rows)) throw new RuntimeException('Invalid diagnostic records');
    }
    $before = count($rows);
    $rows = array_values(array_filter($rows,static fn($r)=>$r['received'] >= $cutoff));
    if ($m === 'POST') {
        foreach ($rows as $record) {
            if ($record['user'] === $userId && $record['received'] > $now-30) fail('کمی بعد تلاش کنید',429);
        }
        $id = bin2hex(random_bytes(6));
        array_unshift($rows,['id'=>$id,'received'=>$now,'user'=>$userId,'customer'=>(int)($actor['customer_id']??0),'events'=>$items]);
        $rows = array_slice($rows,0,500);
    }
    if ($m === 'POST' || $before !== count($rows)) {
        $data = $guard.json_encode($rows,JSON_THROW_ON_ERROR);
        $tmp = dirname($file).'/.partner-diagnostics-new.php';
        if (file_put_contents($tmp,$data)!==strlen($data) || !rename($tmp,$file)) throw new RuntimeException('Diagnostic write failed');
    }
} finally {
    flock($lock,LOCK_UN);
    fclose($lock);
}
out($m === 'POST' ? ['saved'=>true,'id'=>$id] : ['reports'=>$rows]);
