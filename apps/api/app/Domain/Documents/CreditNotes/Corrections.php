<?php

namespace App\Domain\Documents\CreditNotes;

use App\Domain\Actions\Rejection;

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
     * @throws Rejection `$code`, když vstup není neprázdný seznam oprav `{line, quantity, amount}`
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
        if (! is_array($correction) || array_diff(array_keys($correction), ['line', 'quantity', 'amount']) !== [] || ! array_key_exists('line', $correction)) {
            throw new Rejection($code, 'Oprava má pole line a quantity, nebo amount.');
        }
        $line = $correction['line'];
        $quantity = $correction['quantity'] ?? null;
        $amount = $correction['amount'] ?? null;
        if (! is_int($line) || $line < 1 || ! (is_string($quantity) || $quantity === null) || ! (is_int($amount) || $amount === null)) {
            throw new Rejection($code, 'Oprava má pořadí položky od 1, množství jako text a částku v haléřích.');
        }

        return ['line' => $line, 'quantity' => $quantity, 'amount' => $amount];
    }
}
