<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions;

/** Pevný výčet důvodů rozhodnutí (#224). Stejné hodnoty hlídá CHECK `assistant_decisions_reason_check`. */
enum DecisionReason: string
{
    case NothingNew = 'nothing_new';
    case AlreadyHandled = 'already_handled';
    case WaitingForCustomer = 'waiting_for_customer';
    case WaitingForTradesman = 'waiting_for_tradesman';
    case OutsideHours = 'outside_hours';
    case AgreementForbids = 'agreement_forbids';
    /** Jen z kódu: tah skončil, aniž by model rozhodl (#1094). Model ho zvolit nesmí. */
    case NoDecision = 'no_decision';
    case Other = 'other';

    /**
     * Důvody, které smí zvolit model.
     *
     * @return list<string>
     */
    public static function choosable(): array
    {
        return array_values(array_map(
            fn (self $reason) => $reason->value,
            array_filter(self::cases(), fn (self $reason) => $reason !== self::NoDecision),
        ));
    }

    /** Důvod z volání modelu: co není v {@see self::choosable()} (i `no_decision`), je `other`. */
    public static function fromModel(mixed $value): self
    {
        return is_string($value) && in_array($value, self::choosable(), true) ? self::from($value) : self::Other;
    }
}
