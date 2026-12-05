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

if (!function_exists('gp_customer_address')) {
    /** Supply a synthetic address without loading the production router. */
    function gp_customer_address(array $customer): string
    {
        return 'نشانی آزمایشی';
    }
}

$order = [
    'id' => 1,
    'number' => 'TEST-BIJAK',
    'created_at' => '2026-12-05',
    'items' => [['product' => 'کارتخوان آزمایشی I90', 'qty' => 100],
        ['product' => 'کارتخوان آزمایشی V77', 'qty' => 50]],
    'package_text' => 'کارتخوان آزمایشی مدل I90، کارتخوان آزمایشی مدل V77، رول حرارتی آزمایشی ۱۴ متری',
    'notes' => "۱۰ کارتن رول آزمایشی ۱۴ متری\nمدل آزمایشی H9 Pro <urgent> &",
];
$_SERVER['HTTP_HOST'] = 'example.test';
require $argv[2];
$previewFile = $argv[3];

// Capture the same response buffer used by the authenticated print route.
ob_start(static function (string $html) use ($order, $previewFile): string {
    $rendered = (new GpBijakNotes())->render($html, $order['notes']);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">'.$rendered, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $notes = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " dispatchSheet ")]'
        .'//*[contains(concat(" ", normalize-space(@class), " "), " dispatchCard ")]'
        .'/*[contains(concat(" ", normalize-space(@class), " "), " gp-bijak-notes ")]');
    if ($notes === false || $notes->length !== 1
        || strpos($notes->item(0)->textContent, $order['notes']) === false
        || strpos($rendered, '&lt;urgent&gt; &amp;') === false
        || (new GpBijakNotes())->render($html, '') !== $html) {
        fwrite(STDERR, "Saved order notes are missing from the printable details column.\n");
        exit(1);
    }
    file_put_contents($previewFile, $rendered);
    return "Synthetic order notes verified in the live dispatch template.\n";
});
gp_print_order_dispatch_slips($order, [], [], ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 150], []);
ob_end_flush();
