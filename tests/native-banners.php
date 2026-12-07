<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/native-banners.php';
function check(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
$service = new GpNativeBanners(GpNativeBannerPolicy::load(__DIR__.'/../config/native-banners.yaml'));
$state = ['orders' => [['id' => 999]], 'settings' => ['order_intake_enabled' => false]];
$one = ['id'=>'one', 'title'=>'بنر اول', 'description'=>'توضیحات', 'image_url'=>'/assets/example.png', 'target'=>'catalog', 'enabled'=>true];
$two = array_merge($one, ['id'=>'two', 'enabled'=>false]);
$saved = $service->replace($state, ['revision'=>0, 'items'=>[$two, $one]]);
check($saved['revision'] === 1 && count($saved['items']) === 2, 'Admin reads all items');
check(array_column($service->read($state)['items'], 'id') === ['one'], 'Public reads only enabled items in saved order');
check($state['orders'] === [['id'=>999]] && $state['settings']['order_intake_enabled'] === false, 'Preserve unrelated state');
$before = $state;
foreach ([
    ['revision'=>0, 'items'=>[]],
    ['revision'=>1, 'items'=>[$one, $one]],
    ['revision'=>1, 'items'=>[array_merge($one, ['enabled'=>'true'])]],
    ['revision'=>1, 'items'=>[array_merge($one, ['image_url'=>'https://evil.example/x.png'])]],
    ['revision'=>1, 'items'=>[array_merge($one, ['image_url'=>'/assets/../config.php'])]],
    ['revision'=>1, 'items'=>[array_merge($one, ['target'=>'javascript:alert(1)'])]],
    ['revision'=>1, 'items'=>[array_merge($one, ['title'=>str_repeat('ا',161)])]],
    ['revision'=>1, 'items'=>array_fill(0,21,$one)],
] as $invalid) {
    try { $service->replace($state, $invalid); throw new RuntimeException('Invalid input accepted'); }
    catch (DomainException $error) { check(in_array($error->getCode(), [409,422], true), 'Expected validation or conflict'); }
    check($state === $before, 'Rejected input must not write');
}
$service->replace($state, ['revision'=>1, 'items'=>[$one, array_merge($two, ['enabled'=>true])]]);
check(array_column($service->read($state)['items'], 'id') === ['one','two'], 'Reorder and enable');
$service->replace($state, ['revision'=>2, 'items'=>[]]);
check($service->read($state)['items'] === [], 'Deleting all banners is supported');

final class BannerResponse extends RuntimeException {
    public $payload;
    public function __construct(int $status, $payload) { parent::__construct('', $status); $this->payload=$payload; }
}
$role = 'customer'; $body = []; $state = [];
function auth(array $roles = []): array {
    global $role;
    if ($role === '' || ($roles && !in_array($role,$roles,true))) fail('denied', $role === '' ? 401 : 403);
    return ['username'=>'fixture'];
}
function input(): array {global $body;return $body;}
function fail(string $message, int $status): void {throw new BannerResponse($status, $message);}
function out($payload): void {throw new BannerResponse(200, $payload);}
function db(bool $write, callable $callback) {global $state;return $callback($state);}
function route(string $path, string $method): BannerResponse {
    $p=$path; $m=$method;
    try { include __DIR__.'/../lib/native-banners-route.php'; }
    catch (BannerResponse $response) {return $response;}
    throw new RuntimeException('Route failed to respond');
}
$_SERVER['CONTENT_TYPE']='application/json';
check(route('/api/native/banners/manage','GET')->getCode()===403,'Customers cannot manage');
check(route('/api/native/banners/manage','POST')->getCode()===403,'Customers cannot mutate');
check(route('/api/native/banners','POST')->getCode()===405,'Feed is read-only');
$role=''; check(route('/api/native/banners','GET')->getCode()===401,'Feed requires session');
$role='admin'; $body=['revision'=>0,'items'=>[$one]];
$_SERVER['HTTP_ORIGIN']='https://evil.example';
check(route('/api/native/banners/manage','POST')->getCode()===403,'Reject foreign origin');
$_SERVER['HTTP_ORIGIN']='https://ghadirpartner.ir';
check(route('/api/native/banners/manage','POST')->getCode()===200,'Admin can save');
check(route('/api/native/banners/manage','POST')->getCode()===409,'Reject stale admin edits');
check(route('/api/native/banners','GET')->payload['items'][0]['title']==='بنر اول','Feed returns saved data');
echo "PASS: banner validation, ordering, enable/delete, conflicts, auth and unrelated-state preservation\n";
