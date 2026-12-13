<?php

namespace App\Domain\Rooms\Outbound;

/**
 * Výsledek „místnost člověka, kam mu psát“ ({@see ReachableRoom::forPerson()}): místnost, nebo důvod, proč ji člověk
 * nemá. Důvod rozlišuje, jestli nemá žádný kontakt (pomůže ho zapsat), nebo nějaký má, ale teď na něj nejde psát
 * (zápis kontaktu nepomůže). Kódy, podle kterých aplikace jedná; kontrakt je vypíše ve výčtu `RejectionCode`.
 */
final readonly class PersonRoom
{
    /** Člověk nemá zapsaný žádný kontakt. */
    public const string NO_CONTACT = 'person_no_contact';

    /** Člověk kontakt má, ale teď na něj zprávu doručit nejde (třeba e-mail bez doručujícího ovladače). */
    public const string UNREACHABLE = 'person_unreachable';

    private function __construct(public ?string $roomId, public ?string $refusal) {}

    public static function room(string $roomId): self
    {
        return new self($roomId, null);
    }

    /** @param  self::NO_CONTACT|self::UNREACHABLE  $code */
    public static function refused(string $code): self
    {
        return new self(null, $code);
    }
}
