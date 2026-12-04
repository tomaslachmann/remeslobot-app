<?php

namespace App\Domain\Sms\Usage;

/**
 * Kolik částí SMS zabere text (#1035). Strukturované počítání znaků, ne zpracování jazyka: text, který se celý
 * vejde do tabulky GSM 03.38 (základní znaky po 1 septetu, rozšířené po 2), jde v kódování GSM-7 (160 znaků
 * v jedné SMS, 153 na část delší zprávy); jinak v UCS-2 (70 a 67 16bitových jednotek, znak mimo základní rovinu
 * má 2). Znak se mezi části nedělí. Diakritika se nemění (rozhodnutí zakladatele 12. 11. 2026): „ě“ nebo „č“
 * z textu dělá UCS-2.
 */
final class SmsParts
{
    private const string GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** Rozšířené znaky GSM: po escape znaku, tedy za 2 septety. */
    private const string GSM_EXTENDED = "\f^{}\\[~]|€";

    public static function count(string $text): int
    {
        $characters = mb_str_split($text);
        $widths = self::gsmWidths($characters);
        [$single, $part] = $widths === null ? [70, 67] : [160, 153];
        $widths ??= array_map(fn (string $character): int => mb_ord($character) > 0xFFFF ? 2 : 1, $characters);

        if (array_sum($widths) <= $single) {
            return 1;
        }
        $parts = 1;
        $used = 0;
        foreach ($widths as $width) {
            if ($used + $width > $part) {
                $parts++;
                $used = 0;
            }
            $used += $width;
        }

        return $parts;
    }

    /**
     * Šířka každého znaku v septetech GSM-7; `null`, když se text do GSM-7 nevejde.
     *
     * @param  list<string>  $characters
     * @return list<int>|null
     */
    private static function gsmWidths(array $characters): ?array
    {
        $widths = [];
        foreach ($characters as $character) {
            if (str_contains(self::GSM_BASIC, $character)) {
                $widths[] = 1;
            } elseif (str_contains(self::GSM_EXTENDED, $character)) {
                $widths[] = 2;
            } else {
                return null;
            }
        }

        return $widths;
    }
}
