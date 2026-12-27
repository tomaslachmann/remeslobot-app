<?php

namespace App\Domain\Proposals\CardPreview;

use App\Domain\Quotes\Content\QuoteLine;
use App\Support\Json\CanonicalJson;

/**
 * Položky a součty dokladu pro kartu schválení („Poslat nabídku?“ #1532, „Poslat znovu?“): tentýž tvar, jaký nese
 * náhled karty faktury (`InvoiceCardInput`), takže jedna komponenta v mobilu ukáže všechny. Nic se nepočítá: částky
 * jsou ze snímku součtů dokladu nebo verze nabídky (`DocumentTotals`), tentýž zdroj jako portál a PDF (ADR 0039).
 * Položky jsou v pořadí výpočtu, částka položky je na stejném indexu v `totals.lines`.
 */
final class DocumentCardPreview
{
    /**
     * @param  list<array<string, mixed>|object>  $lines  položky v pořadí (řádky `quote_lines` nebo `document_lines`)
     * @param  array<string, mixed>  $totals  snímek součtů
     * @param  string  $recipient  komu doklad patří, tak jak to říká věta karty (čte ho čtečka)
     * @return array<string, mixed>
     */
    public static function of(array $lines, array $totals, string $recipient): array
    {
        $computed = is_array($totals['lines'] ?? null) ? array_values($totals['lines']) : [];
        $items = [];
        foreach ($lines as $index => $line) {
            $row = (array) $line;
            $items[] = self::line($row, is_array($computed[$index] ?? null) ? $computed[$index] : null, ($row['vat_estimated'] ?? false) === true);
        }

        return ['payable' => $totals['payable'] ?? null, 'recipient' => $recipient, 'lines' => $items, ...self::figures($totals)];
    }

    /**
     * Položka náhledu: jediné místo, kde se skládá (karta faktury i karty nabídky a opětovného poslání).
     *
     * @param  array<array-key, mixed>  $row  položka dokladu
     * @param  array<array-key, mixed>|null  $computed  položka ze snímku součtů na stejném indexu
     * @return array<string, mixed>
     */
    public static function line(array $row, ?array $computed, bool $estimated): array
    {
        return [
            'name' => $row['name'] ?? null,
            'quantity' => is_scalar($row['quantity'] ?? null) ? (string) $row['quantity'] : null,
            'unit' => $row['unit'] ?? null,
            'unit_price' => $row['unit_price'] ?? null,
            'vat_code' => $row['vat_code'] ?? null,
            'vat_rate_bp' => $row['vat_rate_bp'] ?? null,
            'vat_estimated' => $estimated,
            'total' => $computed['total'] ?? null,
            // Řádek slevy tvoří kód (#2444): karta ho ukáže, ale upravit ho nejde a mezi upravené položky se neposílá.
            ...(($row['origin'] ?? null) === QuoteLine::DISCOUNT ? ['discount' => true] : []),
        ];
    }

    /**
     * Rekapitulace a součty ze snímku.
     *
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    public static function figures(array $totals): array
    {
        return [
            'recap' => $totals['recap'] ?? [],
            'base' => $totals['base'] ?? null,
            'vat' => $totals['vat'] ?? null,
            'total' => $totals['total'] ?? null,
            'cash_rounding' => $totals['cash_rounding'] ?? null,
        ];
    }

    /**
     * Znění zprávy zákazníkovi z náhledu ve vstupu karty (`preview.message`, #2020, #1978); `null`, když zpráva neodejde
     * (bez kanálu) nebo ho vstup nenese.
     *
     * @param  array<string, mixed>  $input  vstup karty s `preview`
     */
    public static function message(array $input): ?string
    {
        $message = is_array($input['preview'] ?? null) ? $input['preview']['message'] ?? null : null;

        return is_string($message) ? $message : null;
    }

    /**
     * Souhlasí `$stored` (z karty) s `$current` ze stejných zdrojů? Porovnává se kanonicky, ať na pořadí klíčů po
     * uložení do JSON nezáleží.
     *
     * @param  array<array-key, mixed>  $stored
     * @param  array<array-key, mixed>  $current
     */
    public static function matches(array $stored, array $current): bool
    {
        return CanonicalJson::encode($stored) === CanonicalJson::encode($current);
    }
}
