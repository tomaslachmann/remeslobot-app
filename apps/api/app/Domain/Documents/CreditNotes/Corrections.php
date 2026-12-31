<?php

namespace App\Domain\Documents\CreditNotes;

use App\Domain\Actions\Rejection;
use App\Domain\Quotes\Discount\Discount;

/**
 * Opravy dobropisu ze vstupu zvenku (návrh ke schválení, nástroj Báry; #54): tvar seznamu oprav, jak ho čte
 * {@see CreditNoteContent::of()}. Hlídá jen strukturu; jestli položka na faktuře je a oprava se do ní vejde, rozhodne
 * obsah dobropisu.
 *
 * @phpstan-import-type Correction from CreditNoteContent
 */
final class Corrections
{
    /**
     * @return list<Correction>
     *
     * @throws Rejection `$code`, když vstup není neprázdný seznam oprav `{line, quantity, amount, amount_vat}`
     */
    public static function from(mixed $value, string $code): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            throw new Rejection($code, 'Opravy jsou neprázdný seznam položek.');
        }

        return array_map(fn (mixed $correction) => self::correction($correction, $code), $value);
    }

    /**
     * @return Correction
     *
     * @throws Rejection
     */
    private static function correction(mixed $correction, string $code): array
    {
        if (! is_array($correction) || array_diff(array_keys($correction), ['line', 'quantity', 'amount', 'amount_vat']) !== [] || ! array_key_exists('line', $correction)) {
            throw new Rejection($code, 'Oprava má pole line a quantity, nebo amount.');
        }
        $line = $correction['line'];
        $quantity = $correction['quantity'] ?? null;
        $amount = $correction['amount'] ?? null;
        $vat = $correction['amount_vat'] ?? null;
        if (! is_int($line) || $line < 1 || ! (is_string($quantity) || $quantity === null) || ! (is_int($amount) || $amount === null)) {
            throw new Rejection($code, 'Oprava má pořadí položky od 1, množství jako text a částku v haléřích.');
        }

        if (! in_array($vat, [null, Discount::WITHOUT_VAT], true)) {
            throw new Rejection($code, 'Částka opravy je s DPH, nebo výslovně bez DPH.');
        }

        // U opravy množstvím nic neznamená.
        return ['line' => $line, 'quantity' => $quantity, 'amount' => $amount, 'amount_vat' => $amount === null ? null : $vat];
    }
}
