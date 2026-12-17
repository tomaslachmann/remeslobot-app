<?php

namespace App\Domain\Assistant\Tools\ProposeCreditNote;

use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\CreditNotes\Corrections;
use App\Domain\Units\Money\MoneyInput;

/**
 * Opravy dobropisu, jak je poslal model nástroje `propose_credit_note` (#2068): slevu z položky (`amount`) posílá jako
 * číslo, jak zní ({@see MoneyInput}, 500 Kč = 500), a tady se převede na haléře, ve kterých opravy čte
 * {@see Corrections}. Tvar oprav hlídá až {@see Corrections}; tady jen částka. Neplatná částka je rada modelu, nikdy
 * `null`: oprava by pak tiše přišla o slevu.
 */
final class SaidCorrections
{
    /** Co je pole `amount`; jednotku doplní {@see MoneyInput::schema()}. TODO(#746): změna textu pro model bez evalu. */
    private const string AMOUNT_MEANING = 'Sleva z položky ve stejném základu jako ceny položek na faktuře (u plátce výpis faktury říká, jestli jsou s DPH, nebo bez); když si nejsi jistý, zeptej se; jinak null.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID_AMOUNT = CreditNoteTarget::NOT_PROPOSED.MoneyInput::INVALID;

    /** Pole schématu `corrections[].amount`. */
    public static function amountField(): string
    {
        return MoneyInput::field('amount', self::AMOUNT_MEANING, nullable: true);
    }

    /** Opravy se slevou v haléřích, nebo rada modelu ({@see ToolOutcome}); co není seznam oprav, nechá beze změny pro {@see Corrections}. */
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
