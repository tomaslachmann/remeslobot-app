<?php

namespace App\Domain\Appointments\Limits\AssistantNeverConfirms;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\HardLimit;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Parties\Parties;

/**
 * Pevná hranice (datový model §9.1): parťák, který nejedná za uživatele (rozhovor se
 * zákazníkem), nepřevede termín do domluveného bez povolení oblasti. Potvrzuje řemeslník (sám,
 * nebo parťák za něj, když ho o to požádá nebo má oblast povolenou, #212) a zákazník, každý za
 * sebe. S povolením oblasti v rozsahu zákazníka termínu (strop brány, #344) potvrdí parťák i
 * v rozhovoru se zákazníkem, za stranu řemeslníka (zakladatel 3. 11. 2026: „Potvrdit i držet čas
 * na práci“).
 *
 * Za kterou stranu parťák jedná, říká jediný bod: strana z modulu parťáka (`AssistantParty::side()`).
 * Hranice se ho ptá přes {@see Parties::of()}, podmínku povolení neopakuje (#753). Tady vzniká stopa
 * `RejectedHardLimit` v záznamu příkazů pro potvrzení. Každou cestu do domluveného (i podržení
 * s povolením) ověří stejný bod ještě {@see AppointmentStates::apply()}.
 *
 * Úzká výjimka (#1083, zakladatel 15. 11. 2026: „Odpovědí v rozhovoru (Recommended)“): na jasné „ano“ zákazníka
 * parťák potvrdí za stranu zákazníka termín čekající na zákazníka, jehož čas řemeslník sám schválil. Je to jiný typ
 * akce ({@see AcceptOfferedTime}) a hranici hlídá jediný bod {@see AppointmentStates::acceptOffer()}.
 *
 * Termín, který se kryje s jiným čekajícím termínem pracovníka, parťák nepotvrdí ani s povolením:
 * srážku dvou zákazníků rozhodne řemeslník (zakladatel 3. 11. 2026: „Navrhnout optimalni reseni
 * a zeptat se jestli souhlasi nebo co chce zmenit zase brat v potaz vse“, #352). Tuto část hlídá
 * {@see CollisionGuard} v transakci potvrzení pod zámkem pracovníka, ne hranice před transakcí
 * (review #348, kolo 3, L1): jinak by souběžné podržení mezi kontrolou a potvrzením tiše prohrálo.
 */
final readonly class AssistantNeverConfirms implements HardLimit
{
    public function __construct(private Parties $parties) {}

    public function check(Actor $actor, Action $action): ?string
    {
        if ($actor->kind !== ActorKind::Assistant || ! $action instanceof ConfirmAppointment) {
            return null;
        }

        return $this->parties->of($actor)->side($actor) === null ? 'Termín potvrzuje řemeslník a zákazník, parťák jen s povolením oblasti.' : null;
    }
}
