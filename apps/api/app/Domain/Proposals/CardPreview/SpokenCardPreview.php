<?php

namespace App\Domain\Proposals\CardPreview;

use App\Domain\Assistant\Tools\JobDetails\Documents\JobDocuments;
use App\Domain\Documents\Totals\SpokenAmount;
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
     * Tvar jedné položky pro model z položky karty, stejný jako u položky vystaveného dokladu ({@see JobDocuments::lines()}): `unit_price`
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
