<?php

namespace App\Domain\Rooms\Outbound\Stops;

use App\Domain\Rooms\Outbound\Actions\ClaimMessage;

/**
 * Proč zpráva zákazníkovi neodešla, jako fakt pro Báru (#2064, živá zkouška 34): kód stažení zákazem zákazníka
 * ({@see ClaimMessage}) převedený na větu, ať ho Bára nemusí odvozovat z dnešních pravidel (zákaz se mezitím mohl zrušit).
 * Jedna definice pro rozhovor s řemeslníkem (karta a zpráva), složku Hlídače, čtení zprávy a výčet zpráv, které po
 * zákazu neodejdou ({@see StoppedQueue}). Jiné kódy (lhůta, okno zpráv, přeověření) fakt nemají a zůstávají jen kódem.
 */
final class StopFacts
{
    /** @var array<string, string> */
    private const array FACTS = [
        ClaimMessage::CONTACT_REFUSED => 'Neodešla, protože zákazník nechce, aby mu parťák sám psal.',
        ClaimMessage::AGREEMENT_FORBIDS => 'Neodešla, protože řemeslník se zákazníkem má dohodu, že mu parťák sám nepíše.',
        ClaimMessage::SILENT_MODE => 'Neodešla, protože u zákazníka platí „mluvím jen já“: píše mu jen řemeslník.',
    ];

    /** Fakt ke kódu `$reason`, nebo `null` u kódu, který fakt nemá. */
    public static function why(?string $reason): ?string
    {
        return $reason === null ? null : (self::FACTS[$reason] ?? null);
    }
}
