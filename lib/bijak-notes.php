<?php

declare(strict_types=1);

/** Add the order note inside the printable sheet so batch printing includes it. */
final class GpBijakNotes
{
    /** Preserve the existing layout and add the note to the last dispatch sheet. */
    public function render(string $html, string $note): string
    {
        $note = trim($note);
        if ($note === '') {
            return $html;
        }

        // Locate container boundaries without reserializing the print template or its scripts.
        preg_match_all('~<!--[\s\S]*?-->|<(script|style)\b[^>]*>[\s\S]*?</\1\s*>|</?(div|section|article)\b[^>]*>~i', $html, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $containers = [];
        $last = [];
        $dispatchCard = null;
        foreach ($tokens as $token) {
            $tag = strtolower($token[2][0] ?? '');
            if ($tag === '') {
                continue;
            }
            [$markup, $offset] = $token[0];
            if (strpos($markup, '</') !== 0) {
                preg_match('~\bclass\s*=\s*(["\x27])(.*?)\1~is', $markup, $classes);
                $classList = preg_split('/\s+/', trim($classes[2] ?? '')) ?: [];
                $containers[] = [$tag, $offset, array_intersect(['dispatchSheet', 'dispatchCard', 'sheet'], $classList)];
                continue;
            }
            $container = end($containers);
            if ($container === false || $container[0] !== $tag) {
                continue;
            }
            array_pop($containers);
            foreach ($container[2] as $class) {
                $last[$class] = [$container[1], $offset];
            }
        }
        $sheet = $last['dispatchSheet'] ?? $last['sheet'] ?? null;
        if (isset($last['dispatchCard'], $last['dispatchSheet'])
            && $last['dispatchCard'][0] > $last['dispatchSheet'][0]
            && $last['dispatchCard'][1] < $last['dispatchSheet'][1]) {
            // Keep the text in the printed details column, below its package rows.
            $dispatchCard = $last['dispatchCard'];
        }
        if ($sheet === null) {
            return $html;
        }

        [$start, $end] = $sheet;
        $existing = substr($html, $start, $end - $start);
        if (strpos($existing, 'توضیحات سفارش') !== false
            && strpos($existing, htmlspecialchars($note, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) !== false) {
            return $html;
        }
        // Fix the note size so mobile text inflation cannot push the slip onto a second sheet.
        $notes = '<div class="gp-bijak-notes" style="margin-top:1mm;padding:0.75mm 1.25mm;'
            .'border:1px solid #9aa8b5;border-radius:1mm;font-size:9pt;line-height:1.2;'
            .'-webkit-text-size-adjust:none;text-size-adjust:none;overflow-wrap:anywhere;break-inside:avoid">'
            .'<strong>توضیحات سفارش</strong><div style="white-space:pre-wrap" dir="auto">'
            .htmlspecialchars($note, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</div></div>';
        return substr_replace($html, $notes, $dispatchCard[1] ?? $end, 0);
    }
}
