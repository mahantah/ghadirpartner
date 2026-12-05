<?php

declare(strict_types=1);

require_once dirname(__DIR__).'/lib/bijak-notes.php';

$printer = new GpBijakNotes();
$sheet = '<html><body><div class="dispatchSheet"><div>کالا</div></div>'
    .'<script>const text = "<div class=dispatchSheet>";</script>'
    .'<section class="dispatchSheet"><div>جمع سفارش</div></section><div class="toolbar"></div></body></html>';
$note = "با مشتری تماس بگیرید\n<urgent> &";
$printed = $printer->render($sheet, $note);
if (substr_count($printed, 'gp-bijak-notes') !== 1
    || strpos($printed, 'جمع سفارش</div><div class="gp-bijak-notes"') === false
    || strpos($printed, "&lt;urgent&gt; &amp;</div></div></section>") === false
    || strpos($printed, "بگیرید\n&lt;urgent") === false
    || $printer->render($sheet, " \n") !== $sheet
    || $printer->render($printed, $note) !== $printed) {
    throw new RuntimeException('Unexpected dispatch print notes.');
}
$legacy = '<div class="sheet"><div class="notes"><b>توضیحات سفارش:</b><br>ارسال فوری</div></div>';
if ($printer->render($legacy, 'ارسال فوری') !== $legacy) {
    throw new RuntimeException('Existing notes must not be duplicated.');
}
$dispatch = '<section class="sheet dispatchSheet"><div class="dispatchGrid">'
    .'<div class="dispatchLeft">بارکد</div><div class="rightCard dispatchCard">'
    .'<section class="packageCard"><div>مشخصات مرسوله</div></section></div></div></section>';
$dispatchNotes = $printer->render($dispatch, 'در شعبه تحویل شود');
if (strpos($dispatchNotes, '</div></section><div class="gp-bijak-notes"') === false
    || strpos($dispatchNotes, 'در شعبه تحویل شود</div></div></div></div></section>') === false) {
    throw new RuntimeException('Dispatch description must follow the package rows inside the grid.');
}

echo "Bijak notes inside printable sheet verified.\n";
