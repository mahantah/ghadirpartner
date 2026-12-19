<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__.'/../lib/sales-channels.php';

try {
    $config = __DIR__.'/../config/';
    $policy = json_decode(file_get_contents($config.'sales-channels.yaml'), true, 512, JSON_THROW_ON_ERROR);
    $retirement = json_decode(file_get_contents($config.'warehouse-retirement.yaml'), true, 512, JSON_THROW_ON_ERROR);
    $state = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $channels = new GpSalesChannels($state, $policy, $retirement);
    $counts = $channels->audit($state);
    echo json_encode($counts, JSON_THROW_ON_ERROR).PHP_EOL;
    unset($counts['wholesale_stock'], $counts['retail_stock'], $counts['outside']);
    exit(array_sum($counts) === 0 ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, "Invalid snapshot or channel configuration.\n");
    exit(2);
}
