<?php
declare(strict_types=1);
final class IntakeFixtureResponse extends RuntimeException {
    public array $body;
    public function __construct(array $body, int $status) { parent::__construct('fixture', $status); $this->body=$body; }
}
$fixture=['settings'=>['sender_name'=>'fixture'],'orders'=>[['id'=>1]]];
$actor=['username'=>'fixture','roles'=>['customer']];
$body=[];
function out(array $data): void { throw new IntakeFixtureResponse($data, 200); }
function fail(string $message, int $status=400): void { throw new IntakeFixtureResponse(['error'=>$message],$status); }
function auth(array $roles=[]): array {
    global $actor;
    if ($roles && !array_intersect($roles,$actor['roles'])) fail('Forbidden',403);
    return $actor;
}
function input(): array { global $body; return $body; }
function now(): string { return 'fixture-time'; }
function db(bool $write, callable $callback): array {
    global $fixture;
    return $callback($fixture);
}
function runRoute(string $method): IntakeFixtureResponse {
    $p='/api/order-intake';$m=$method;
    try { include __DIR__.'/../lib/order-intake-route.php'; }
    catch(IntakeFixtureResponse $response) { return $response; }
    throw new RuntimeException('Route did not respond');
}
$_SERVER['CONTENT_TYPE']='application/json';
$body=['enabled'=>false];
if(runRoute('POST')->getCode()!==403)throw new RuntimeException('Customer modified intake');
if(!runRoute('GET')->body['enabled'])throw new RuntimeException('Default status changed');
$actor['roles']=['admin'];
$body=['enabled'=>'false'];
if(runRoute('POST')->getCode()!==422)throw new RuntimeException('String boolean accepted');
$body=['enabled'=>false];
if(runRoute('POST')->body['enabled'])throw new RuntimeException('Admin closure failed');
if(runRoute('GET')->body['enabled'])throw new RuntimeException('Closure was not persisted');
if($fixture['orders']!==[['id'=>1]])throw new RuntimeException('Orders changed');
echo "Intake authorization and persistence passed\n";
