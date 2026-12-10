<?php

namespace App\Services\EMemo;

use App\Models\EMemo\Memo;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * The QR code on a printed memo. It holds only the address of the memo's
 * read-only view: nothing of the memo itself, and opening it still asks the
 * reader to sign in and checks that they are on the memo.
 */
class MemoQrCode
{
    public function for(Memo $memo): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($this->svg(route('ememo.preview', $memo)));
    }

    /** Each run of dark squares is its own rectangle, which browsers and the PDF writer draw alike. */
    private function svg(string $text): string
    {
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $size = $matrix->getWidth();
        $path = '';
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($matrix->get($x, $y) !== 1) {
                    continue;
                }
                $start = $x;
                while ($x + 1 < $size && $matrix->get($x + 1, $y) === 1) {
                    $x++;
                }
                $path .= sprintf('M%d %dh%dv1h-%dz', $start + 4, $y + 4, $x - $start + 1, $x - $start + 1);
            }
        }
        // Four clear squares all round, which scanners need.
        $full = $size + 8;

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$full.'" height="'.$full.'" viewBox="0 0 '.$full.' '.$full.'" shape-rendering="crispEdges">'
            .'<rect width="'.$full.'" height="'.$full.'" fill="#ffffff"/><path fill="#000000" d="'.$path.'"/></svg>';
    }
}
