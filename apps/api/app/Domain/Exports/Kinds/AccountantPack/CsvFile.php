<?php

namespace App\Domain\Exports\Kinds\AccountantPack;

use App\Domain\Units\Money\MoneyInput;
use App\Support\Time\LocalDate;
use RuntimeException;

/**
 * Tabulka CSV pro český Excel: UTF-8 se značkou BOM (jinak rozbije diakritiku), středník mezi sloupci, desetinná
 * čárka, datum `31.10.2026` a konce řádků CRLF. Buňky skládají jen {@see self::text()}, {@see self::money()}
 * a {@see self::date()}.
 */
final class CsvFile
{
    private const string BOM = "\xEF\xBB\xBF";

    /**
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     */
    public static function of(array $header, array $rows): string
    {
        $stream = fopen('php://temp', 'w+b') ?: throw new RuntimeException('Tabulku nejde založit.');
        try {
            foreach ([$header, ...$rows] as $row) {
                if (fputcsv($stream, $row, ';', '"', '', "\r\n") === false) {
                    throw new RuntimeException('Řádek tabulky nejde zapsat.');
                }
            }
            $contents = stream_get_contents($stream, offset: 0);
        } finally {
            fclose($stream);
        }

        return self::BOM.($contents === false ? throw new RuntimeException('Tabulku nejde přečíst.') : $contents);
    }

    /**
     * Text od lidí (jméno odběratele, dodavatel z účtenky). Excel by text začínající těmito znaky spustil jako
     * vzorec, apostrof z něj udělá obyčejný text.
     */
    public static function text(?string $text): string
    {
        $text = trim($text ?? '');

        return $text !== '' && str_contains('=+-@', $text[0]) ? "'{$text}" : $text;
    }

    /**
     * Haléře jako číslo s čárkou („-1234,50“), jen celočíselně; neznámá částka je prázdná buňka. Dělí se vždy stem, i
     * u měny bez setin (JPY): v setinách ji zapsal vstup nákladu ({@see MoneyInput}).
     */
    public static function money(?int $amount): string
    {
        return $amount === null ? '' : sprintf('%s%d,%02d', $amount < 0 ? '-' : '', abs(intdiv($amount, 100)), abs($amount % 100));
    }

    /** Den `Y-m-d` jako `31.10.2026`; neznámý den je prázdná buňka. */
    public static function date(?string $date): string
    {
        if ($date === null) {
            return '';
        }
        $day = LocalDate::fromString($date);

        return sprintf('%02d.%02d.%04d', $day->day, $day->month, $day->year);
    }
}
