<?php

namespace App\Domain\Rooms\Outbound\Stops;

use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Rechecks\ExplainsStop;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;

/**
 * Proč zpráva zákazníkovi neodešla, jako fakt pro Báru (#2064, živá zkouška 34): kód stažení zákazem zákazníka
 * ({@see ClaimMessage}) převedený na větu, ať ho Bára nemusí odvozovat z dnešních pravidel (zákaz se mezitím mohl zrušit).
 * Jedna definice pro rozhovor s řemeslníkem (karta a zpráva), složku Hlídače, čtení zprávy a výčet zpráv, které po
 * zákazu neodejdou ({@see StoppedQueue}). Přeověření si větu nese samo
 * ({@see ExplainsStop}, #1522); jiné kódy (lhůta, okno zpráv, přeověření bez věty) fakt nemají a zůstávají jen kódem.
 */
final class StopFacts
{
    /** @var array<string, string> */
    private const array FACTS = [
        ClaimMessage::CONTACT_REFUSED => 'Neodešla, protože zákazník nechce, aby mu parťák sám psal.',
        ClaimMessage::AGREEMENT_FORBIDS => 'Neodešla, protože řemeslník se zákazníkem má dohodu, že mu parťák sám nepíše.',
        ClaimMessage::AGREEMENT_ASKS => 'Neodešla, protože řemeslník chce být u takové zprávy napřed dotázán. Odejde, až ji pustí svým pokynem.',
        ClaimMessage::SILENT_MODE => 'Neodešla, protože u zákazníka platí „mluvím jen já“: píše mu jen řemeslník.',
        ClaimMessage::REPLY_SHOWN_FIRST => 'Neodešla rovnou, protože řemeslník chce odpovědi zákazníkovi nejdřív vidět; dostane ji ke schválení na kartě.',
    ];

    /** Fakt ke kódu `$reason`, nebo `null` u kódu, který fakt nemá. */
    public static function why(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }
        $fact = self::FACTS[$reason] ?? null;
        $recheck = $fact === null ? app(Rechecks::class)->find($reason) : null;

        return $recheck instanceof ExplainsStop ? $recheck->whyNotSent() : $fact;
    }
}
