<?php

namespace App\Support\Json;

use InvalidArgumentException;

/**
 * Kanonický JSON podle RFC 8785 (JSON Canonicalization Scheme): stejná data dají na serveru
 * i v telefonu stejné bajty, takže se nad nimi dá počítat otisk a podpis. Klíče objektů
 * jsou seřazené podle jednotek UTF-16, řetězce escapované jen nezbytně (uvozovka, zpětné
 * lomítko, řídicí znaky), čísla ve tvaru ECMAScriptu (`1.0` → `1`, `1e21` → `1e+21`).
 * Společné testovací vektory jsou v `packages/contracts/signatures/jcs.json`.
 *
 * PHP pole bez klíčů (i prázdné) je pole JSON, pole s klíči objekt.
 */
final class CanonicalJson
{
    /** Největší celé číslo, které double (číslo JSON v telefonu) drží přesně. */
    private const int MAX_EXACT_INTEGER = 9007199254740992;

    public static function encode(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => abs($value) <= self::MAX_EXACT_INTEGER ? (string) $value : self::number((float) $value),
            is_float($value) => self::number($value),
            is_string($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR),
            is_array($value) && array_is_list($value) => '['.implode(',', array_map(self::encode(...), $value)).']',
            is_array($value) => self::object($value),
            default => throw new InvalidArgumentException('Kanonický JSON nezná hodnotu '.get_debug_type($value).'.'),
        };
    }

    /**
     * @param  array<array-key, mixed>  $object
     */
    private static function object(array $object): string
    {
        $keys = array_map(strval(...), array_keys($object));
        usort($keys, fn (string $a, string $b) => strcmp(self::utf16($a), self::utf16($b)));

        return '{'.implode(',', array_map(fn (string $key) => self::encode($key).':'.self::encode($object[$key]), $keys)).'}';
    }

    private static function utf16(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }

    /**
     * Číslo jako ECMAScript `Number.prototype.toString` (RFC 8785 §3.2.2.3): nejkratší
     * zápis, který se přečte zpátky na stejný double.
     */
    private static function number(float $number): string
    {
        if (! is_finite($number)) {
            throw new InvalidArgumentException('Kanonický JSON nezná NaN ani nekonečno.');
        }
        if ($number == 0.0) {
            return '0';
        }

        // Nejkratší zápis dá PHP (serialize_precision -1); tady se jen přeskládá.
        $shortest = json_encode(abs($number), JSON_THROW_ON_ERROR);
        [$mantissa, $exponent] = array_pad(explode('e', strtolower($shortest)), 2, '0');
        [$whole, $fraction] = array_pad(explode('.', $mantissa), 2, '');
        $digits = ltrim($whole.$fraction, '0');
        // Desetinná čárka stojí za `$point` číslicemi (hodnota = 0.číslice × 10^point).
        $point = strlen($whole) - (strlen($whole.$fraction) - strlen(ltrim($whole.$fraction, '0'))) + (int) $exponent;
        $digits = rtrim($digits, '0');
        $count = strlen($digits);

        $text = match (true) {
            $count <= $point && $point <= 21 => $digits.str_repeat('0', $point - $count),
            $point > 0 && $point <= 21 => substr($digits, 0, $point).'.'.substr($digits, $point),
            $point > -6 && $point <= 0 => '0.'.str_repeat('0', -$point).$digits,
            default => $digits[0].($count > 1 ? '.'.substr($digits, 1) : '').'e'.($point - 1 >= 0 ? '+' : '-').abs($point - 1),
        };

        return ($number < 0 ? '-' : '').$text;
    }
}
