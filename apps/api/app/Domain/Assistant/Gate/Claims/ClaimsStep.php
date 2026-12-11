<?php

namespace App\Domain\Assistant\Gate\Claims;

use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Internal\CallActor;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;

/**
 * Krok brány podle scénáře (sloupec scénáře tabulky, návrh §1.4, §2.3, #625): odpověď zákazníkovi
 * rozhodne podle tvrzení, o která se opírá. Každé tvrzení ověřené scénářem ({@see ReplyClaims})
 * rozhodne třída rizika svého druhu ({@see ClaimKind::riskType()}) za aktéra volání ({@see CallActor}, stejně jako
 * krok třídy rizika, #1927) v rozsahu zákazníka
 * tahu a platí nejpřísnější: cena bez povolení oblasti jde na návrh, s povolením odejde a řemeslník
 * dostane zprávu, odpověď, která nic nového neslibuje, odejde sama. Krok se podle druhu nevětví.
 *
 * Nástroj rozhodnutí ověří znovu nad svým snímkem scénáře proti stropu verdiktu z brány: cena, která
 * mezi krokem a nástrojem dostala oporu, bez karty neodejde ani po obnově tahu.
 *
 * Odpověď s tvrzením bez opory krok pustí bez názoru: návrh z ní nevznikne a nástroj ji odmítne
 * podle druhu ({@see ClaimKind::endsTurnWithoutSupport()}): další pokus, nebo předání. Tvrzení mimo
 * scénář tak zákazník neuslyší ani s povolením oblasti (zakladatel 7. 11. 2026: „Nikdy, kritérium
 * přepsat (Recommended)“). Ostatní nástroje krok pustí bez názoru, tvrzení nemají.
 *
 * „Navrhni“ založí kartu s odpovědí, kterou nástroj složil a zkontroloval stejně jako při odeslání
 * ({@see ReplyCustomerTool::defer()}, #630); zákazník mezitím dostane šablonu a tah končí.
 *
 * TODO(#1281): tvrzení z myšlení (A4) potřebují rozhraní místo `instanceof ReplyCustomerTool` a místnost i kanál ze
 * stejného zdroje, jaký dává nástroj jádru (`CheckedTextScope`): {@see ReplyClaims::of()} čte místnost subjektu tahu
 * a kanál vstupu tahu, takže by u tahu z podnětů hodil výjimku nebo počítal strop pro jiného zákazníka (review #1347 L3).
 */
final readonly class ClaimsStep implements GateStep
{
    public function __construct(private CallActor $actors) {}

    public function name(): string
    {
        return 'claims';
    }

    /** Odpověď bez tvrzení (doptávání) rozhodne bez scénáře: nic nového neslibuje. */
    public function decide(GateCall $call): StepVerdict
    {
        if (! $call->tool() instanceof ReplyCustomerTool || ReplyClaims::claims($call->call) === []) {
            return StepVerdict::pass();
        }
        $claims = app(ReplyClaims::class);
        [, $resolved] = $claims->of($call->call, $call->turn);
        $decision = $claims->decision($resolved, $this->actors->of($call->mode, $call->turn, $call->tool(), $call->call), $call->person());

        return $decision === null ? StepVerdict::pass() : StepVerdict::of($decision);
    }
}
