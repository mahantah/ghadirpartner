<?php
declare(strict_types=1);
require_once __DIR__.'/offer-redemption.php';
header('Cache-Control: private, no-store');
$actor = auth();
if (is_customer_user($actor) || !array_intersect(['admin','finance','sales'],$actor['roles'] ?? [])) {
    fail('دسترسی مجاز نیست.',403);
}
$reportId = filter_var($_GET['usage_offer_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$reportId) fail('شناسه طرح معتبر نیست.',422);
out(db(false, static function(array $state) use ($reportId): array {
    foreach ($state['special_offers'] ?? [] as $offer) {
        if ((int)$offer['id'] === $reportId && empty($offer['deleted'])) {
            return ['usages'=>GpOfferRedemption::report($state,$reportId)];
        }
    }
    fail('طرح پیدا نشد.',404);
}));
