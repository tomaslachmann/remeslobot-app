<?php

namespace App\Domain\Documents\Pdf\Typst;

use App\Domain\Documents\Pdf\RenderFailed;
use Illuminate\Support\Facades\File;

/**
 * Znaky, které umí vytisknout aspoň jedno písmo složky, přečtené z tabulky `cmap` samotných písem (OpenType). Šablona
 * podle nich nahradí zbytek (`document/parts/printable.typ`), protože PDF/A-3b znak bez tvaru v písmu nepovolí a Typst by
 * PDF nevytvořil. Seznam se nikde nedrží ručně: přidané nebo vyměněné písmo se projeví samo.
 *
 * Písma se sčítají, protože Typst si znak, který zvolené písmo nemá, vezme z jiného písma složky.
 */
final class FontCoverage
{
    /** Tabulky `cmap` pro Unicode: platforma 0, nebo Windows (3) s kódováním 1 (BMP) a 10 (celé Unicode). */
    private const array WINDOWS_UNICODE = [1, 10];

    private const int LAST_CHARACTER = 0x10FFFF;

    /**
     * Rozsahy znaků zapsané pro třídu regexu Typstu (Rust): `\x{20}-\x{7E}\x{A0}-\x{17F}…`.
     *
     * @throws RenderFailed písmo je poškozené nebo ve složce žádné není
     */
    public static function characterClass(string $directory): string
    {
        $characters = [];
        foreach (File::allFiles($directory) as $file) {
            if (in_array(strtolower($file->getExtension()), ['ttf', 'otf'], true)) {
                $characters += self::characters($file->getContents());
            }
        }
        if ($characters === []) {
            throw new RenderFailed('Složka písem PDF nemá žádné písmo se znaky Unicode.');
        }
        ksort($characters);
        $ranges = [];
        foreach (array_keys($characters) as $character) {
            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last][1] === $character - 1) {
                $ranges[$last][1] = $character;
            } else {
                $ranges[] = [$character, $character];
            }
        }

        return implode('', array_map(fn (array $range): string => sprintf('\x{%X}-\x{%X}', ...$range), $ranges));
    }

    /** @return array<int, true> znaky písma jako klíče */
    private static function characters(string $font): array
    {
        $characters = [];
        $cmap = self::cmap($font);
        for ($i = 0, $count = self::uint16($font, $cmap + 2); $i < $count; $i++) {
            $record = $cmap + 4 + 8 * $i;
            $platform = self::uint16($font, $record);
            if ($platform !== 0 && ! ($platform === 3 && in_array(self::uint16($font, $record + 2), self::WINDOWS_UNICODE, true))) {
                continue;
            }
            $table = $cmap + self::uint32($font, $record + 4);
            $characters += match (self::uint16($font, $table)) {
                4 => self::segments($font, $table),
                12 => self::groups($font, $table),
                default => [],
            };
        }

        return $characters;
    }

    private static function cmap(string $font): int
    {
        for ($i = 0, $count = self::uint16($font, 4); $i < $count; $i++) {
            if (substr($font, 12 + 16 * $i, 4) === 'cmap') {
                return self::uint32($font, 12 + 16 * $i + 8);
            }
        }

        throw new RenderFailed('Písmo PDF nemá tabulku znaků.');
    }

    /**
     * Formát 4: úseky znaků do U+FFFF. Znak s číslem tvaru 0 (`.notdef`) písmo nemá.
     *
     * @return array<int, true>
     */
    private static function segments(string $font, int $table): array
    {
        $characters = [];
        $size = self::uint16($font, $table + 6);
        for ($segment = 0; $segment < $size; $segment += 2) {
            $end = self::uint16($font, $table + 14 + $segment);
            $start = self::uint16($font, $table + 16 + $size + $segment);
            $delta = self::uint16($font, $table + 16 + 2 * $size + $segment);
            $offsetAt = $table + 16 + 3 * $size + $segment;
            $offset = self::uint16($font, $offsetAt);
            for ($character = $start; $character <= $end; $character++) {
                $glyph = $offset === 0 ? $character : self::uint16($font, $offsetAt + $offset + 2 * ($character - $start));
                if (($offset === 0 || $glyph !== 0) && (($glyph + $delta) & 0xFFFF) !== 0) {
                    $characters[$character] = true;
                }
            }
        }

        return $characters;
    }

    /**
     * Formát 12: skupiny znaků z celého Unicode.
     *
     * @return array<int, true>
     */
    private static function groups(string $font, int $table): array
    {
        $characters = [];
        for ($i = 0, $count = self::uint32($font, $table + 12); $i < $count; $i++) {
            $group = $table + 16 + 12 * $i;
            $start = self::uint32($font, $group);
            $end = self::uint32($font, $group + 4);
            $glyph = self::uint32($font, $group + 8);
            if ($end > self::LAST_CHARACTER) {
                throw self::damaged();
            }
            for ($character = $start; $character <= $end; $character++) {
                if ($glyph + $character - $start !== 0) {
                    $characters[$character] = true;
                }
            }
        }

        return $characters;
    }

    private static function uint16(string $font, int $offset): int
    {
        if ($offset + 1 >= strlen($font)) {
            throw self::damaged();
        }

        return (ord($font[$offset]) << 8) | ord($font[$offset + 1]);
    }

    private static function uint32(string $font, int $offset): int
    {
        return (self::uint16($font, $offset) << 16) | self::uint16($font, $offset + 2);
    }

    private static function damaged(): RenderFailed
    {
        return new RenderFailed('Písmo PDF je poškozené, tabulka znaků nejde přečíst.');
    }
}
