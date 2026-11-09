<?php

namespace App\Support\Text;

/**
 * Text zkrácený na začátek tak, jak ho vidí člověk: řez nerozdělí písmeno ani emoji.
 */
final class Shortened
{
    /**
     * Prvních `$length` znaků. Tvrdý strop jsou čtyři kódové body na znak: jeden znak má v Unicode
     * neomezeně kombinujících značek, jen takový se rozdělí.
     */
    public static function to(string $text, int $length): string
    {
        $cut = grapheme_substr($text, 0, $length);

        return mb_substr($cut === false ? $text : $cut, 0, $length * 4);
    }
}
