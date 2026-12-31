<?php

namespace App\Domain\Assistant\Tools\ProposeCreditNote;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\CreditNotes\Corrections;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Units\Money\MoneyInput;

/**
 * Opravy dobropisu, jak je poslal model nástroje `propose_credit_note` (#2068): vrácenou částku (`amount`) posílá jako
 * číslo, jak zní ({@see MoneyInput}, 500 Kč = 500), a tady se převede na haléře, ve kterých opravy čte
 * {@see Corrections}. Tvar oprav hlídá až {@see Corrections}; tady jen částka. Neplatná částka je rada modelu, nikdy
 * `null`: oprava by pak tiše přišla o částku.
 */
final class SaidCorrections
{
    /** Co je pole `amount`; jednotku doplní {@see MoneyInput::schema()}. TODO(#746): změna textu pro model bez evalu. */
    private const string AMOUNT_MEANING = 'Kolik peněz z položky zákazník dostane zpět, když řemeslník řekl částku: „vrať mu z obkladu 500“ → 500, i když má faktura ceny bez DPH; daň ani slevu nepřepočítávej. Když řekl množství, null.';

    /** Co je pole `amount_vat` ({@see Discount::WITHOUT_VAT}, stejné jako u slevy z nabídky). TODO(#746): změna textu pro model bez evalu. */
    private const string VAT_MEANING = 'Jen u amount: without_vat, jen když řemeslník výslovně řekl, že je částka bez DPH. Jinak null: částka je s DPH, přesně tolik zákazník dostane.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID_AMOUNT = CreditNoteTarget::NOT_PROPOSED.MoneyInput::INVALID;

    /** Pole schématu `corrections[].amount` a `corrections[].amount_vat`. */
    public static function amountFields(): string
    {
        return MoneyInput::field('amount', self::AMOUNT_MEANING, nullable: true)
            .',"amount_vat":'.json_encode(['type' => ['string', 'null'], 'enum' => [Discount::WITHOUT_VAT, null], 'description' => self::VAT_MEANING], StrictSchema::JSON_FLAGS);
    }

    /** Opravy s částkou v haléřích, nebo rada modelu ({@see ToolOutcome}); co není seznam oprav, nechá beze změny pro {@see Corrections}. */
    public static function toMinorUnits(mixed $corrections): mixed
    {
        if (! is_array($corrections)) {
            return $corrections;
        }
        $converted = [];
        foreach ($corrections as $key => $correction) {
            if (is_array($correction) && ($correction['amount'] ?? null) !== null) {
                $amount = MoneyInput::minorUnits($correction['amount']);
                if ($amount === null) {
                    return ToolOutcome::error(self::INVALID_AMOUNT);
                }
                $correction['amount'] = $amount;
            }
            $converted[$key] = $correction;
        }

        return $converted;
    }
}
