<?php

declare(strict_types=1);

require $argv[1];

if (!function_exists('jalali_date_value')) {
    /** Supply a fixed date without loading the production router. */
    function jalali_date_value($value): string
    {
        return '۱۴۰۵/۰۹/۱۴';
    }
}

$order = [
    'id' => 1,
    'number' => 'TEST-BIJAK',
    'created_at' => '2026-12-05',
    'items' => [['product' => 'کالای آزمایشی', 'qty' => 1]],
    'notes' => "یادداشت آزمایشی\n<urgent> &",
];
$_SERVER['HTTP_HOST'] = 'example.test';
gp_print_order_dispatch_slips($order, [], [], [], []);
