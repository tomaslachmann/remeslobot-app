<?php

namespace App\Domain\Proposals\CardPreview;

use App\Domain\Assistant\Tools\JobDetails\Documents\JobDocuments;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Totals\SpokenPercent;
use Illuminate\Support\Str;

/**
 * Náhled dokladu na kartě ({@see DocumentCardPreview}) jako fakta pro model (#1717, živé ověření 18. 12. 2026 B1'):
 * položky v tvaru položek dokladu z nástrojů (`name`, `quantity`, `unit`, `unit_price`, `total`, jako
 * `JobDocuments::lines()`), základ, DPH, celkem a k úhradě. Částky jen ve tvaru k vyslovení ({@see SpokenAmount}), nic
 * se nepočítá: všechno je ze snímku na kartě. Položek nejvýš {@see self::MAX_LINES}, kolik se nevešlo, říká
 * `lines_not_listed`, ať karta s dlouhým dokladem nenafoukne historii ani podklady kontroly.
 */
final class SpokenCardPreview
{
    /** Kolik položek karta nejvýš nese (moje rozhodnutí, #1717): krátký doklad celý, dlouhý jen začátek s počtem zbytku. */
    public const int MAX_LINES = 10;

    /** Částky náhledu, jeho položek a rekapitulace ({@see DocumentCardPreview::of()}). */
    private const array AMOUNTS = ['unit_price', 'base', 'vat', 'total', 'cash_rounding', 'payable'];

    private const string RATE_BP = 'vat_rate_bp';

    /**
     * @param  array<array-key, mixed>  $preview  náhled ze vstupu karty (`payable` volitelně, jinak tvar {@see DocumentCardPreview::of()})
     * @param  string  $currency  měna, ve které částky říká text karty (výchozí jako {@see SpokenAmount::of()})
     * @return array<string, mixed> prázdné, když náhled položky nemá
     */
    public static function facts(array $preview, string $currency = 'CZK'): array
    {
        $lines = is_array($preview['lines'] ?? null) ? array_values($preview['lines']) : [];
        if ($lines === []) {
            return [];
        }
        $listed = [];
        foreach (array_slice($lines, 0, self::MAX_LINES) as $line) {
            $listed[] = is_array($line) ? self::line($line, $currency) : [];
        }
        /** @var array<string, mixed> $totals */
        $totals = $preview;

        return [
            'lines' => $listed,
            ...(count($lines) > self::MAX_LINES ? ['lines_not_listed' => count($lines) - self::MAX_LINES] : []),
            ...SpokenAmount::totals($totals, $currency),
            ...SpokenAmount::payableField($totals, $currency),
        ];
    }

    /**
     * Celý náhled ze vstupu karty, jak ho dostane model v obsahu karty: částky v korunách a sazba v procentech (`vat_rate`
     * místo `vat_rate_bp`), ostatní údaje náhledu beze změny. Co náhled není, nechá být (uložený obsah jiného tvaru).
     */
    public static function forModel(mixed $preview): mixed
    {
        if (! is_array($preview)) {
            return $preview;
        }
        foreach (['lines', 'recap'] as $rows) {
            if (is_array($preview[$rows] ?? null)) {
                $preview[$rows] = array_map(fn (mixed $row): mixed => is_array($row) ? self::row($row) : $row, $preview[$rows]);
            }
        }

        return SpokenAmount::fields($preview, self::AMOUNTS);
    }

    /**
     * @param  array<array-key, mixed>  $row  položka náhledu nebo řádek rekapitulace
     * @return array<array-key, mixed>
     */
    private static function row(array $row): array
    {
        $rate = $row[self::RATE_BP] ?? null;

        return [...SpokenAmount::fields(array_diff_key($row, [self::RATE_BP => true]), self::AMOUNTS), 'vat_rate' => is_int($rate) ? SpokenPercent::of($rate) : null];
    }

    /**
     * Tvar jedné položky pro model, jediná definice pro karty i detail dokladu ({@see JobDocuments::lines()}): `unit_price`
     * je jednotková cena BEZ DPH, `total` cena celé položky (u plátce s DPH). Označení u položky nemá ani detail dokladu,
     * proto ho nemají ani fakta karty.
     *
     * @param  array<array-key, mixed>  $line  `name`, `quantity` (řetězec), `unit`, `unit_price` a `total` (haléře), např. položka náhledu ({@see DocumentCardPreview::line()})
     * @return array<string, string>
     */
    public static function line(array $line, string $currency): array
    {
        return array_filter([
            'name' => is_string($line['name'] ?? null) ? Str::squish($line['name']) : null,
            'quantity' => is_string($line['quantity'] ?? null) ? $line['quantity'] : null,
            'unit' => is_string($line['unit'] ?? null) ? $line['unit'] : null,
            'unit_price' => is_int($line['unit_price'] ?? null) ? SpokenAmount::of($line['unit_price'], $currency) : null,
            'total' => is_int($line['total'] ?? null) ? SpokenAmount::of($line['total'], $currency) : null,
        ], fn (?string $value) => $value !== null);
    }
}
