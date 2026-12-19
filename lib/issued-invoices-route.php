<?php
declare(strict_types=1);

// Keep invoice bytes in private storage and verify ownership before exposing a document.
if ($p !== '/api/issued-invoices' && $p !== '/api/issued-invoices/document') return;
$actor = auth();
$staff = (bool)array_intersect(['finance','admin'], $actor['roles'] ?? []);
$owner = is_customer_user($actor) ? (int)($actor['customer_id'] ?? 0) : 0;
if (!$staff && $owner <= 0) fail('دسترسی مجاز نیست.',403);
header('Cache-Control: no-store');
$documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
if (!$documentRoot || $documentRoot === '/') fail('مسیر خصوصی فاکتورها تنظیم نشده است.',503);
$directory = dirname($documentRoot).'/ghadir-issued-invoices';
if ($m === 'GET' && $p === '/api/issued-invoices') {
    $rows = db(false, static function(array &$state) use ($owner,$staff,$directory): array {
        $rows = [];
        foreach ($state['orders'] ?? [] as $order) {
            $id = (int)$order['id'];
            if (empty($order['deleted']) && ($staff || (int)$order['customer_id'] === $owner) && is_file($directory.'/'.$id.'.pdf'))
                $rows[] = ['order_id'=>$id,'number'=>$order['number']];
        }
        return $rows;
    });
    out(array_reverse($rows));
}
if ($p !== '/api/issued-invoices/document' || !in_array($m,['GET','POST'],true)) fail('روش درخواست مجاز نیست.',405);
if ($m === 'POST' && !$staff) fail('ثبت فاکتور فقط برای حسابداری مجاز است.',403);
$id = filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT);
if (!$id || $id < 1) fail('شماره سفارش معتبر نیست.',422);
$allowed = db(false,static function(array &$state) use($owner,$staff,$id):bool {
    $i=idx($state['orders'],$id);
    return $i>=0 && empty($state['orders'][$i]['deleted']) && ($staff || (int)$state['orders'][$i]['customer_id']===$owner);
});
if (!$allowed) fail('فاکتور پیدا نشد.',404);
$path=$directory.'/'.$id.'.pdf';
if ($m==='POST') {
    if (($_SERVER['HTTP_X_REQUESTED_WITH']??'')!=='XMLHttpRequest') fail('درخواست معتبر نیست.',403);
    $upload=$_FILES['invoice']??[];
    $tmp=$upload['tmp_name']??'';
    if (($upload['error']??null)!==UPLOAD_ERR_OK || !is_uploaded_file($tmp)
        || file_get_contents($tmp,false,null,0,5)!=='%PDF-') fail('فایل PDF فاکتور معتبر نیست.',422);
    if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) fail('ذخیره فایل ممکن نشد.',500);
    $staged=tempnam($directory,'upload-');
    if ($staged===false) fail('ذخیره فایل ممکن نشد.',500);
    try {
        if (!move_uploaded_file($tmp,$staged) || !chmod($staged,0600) || !rename($staged,$path)) throw new RuntimeException('Invoice storage failed');
    } finally { if (is_file($staged)) unlink($staged); }
    out(['order_id'=>$id]);
}
if (!is_file($path)) fail('فاکتور صادرشده پیدا نشد.',404);
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="invoice-'.$id.'.pdf"');
header('X-Content-Type-Options: nosniff');
readfile($path);
exit;
