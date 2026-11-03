<?php

namespace App\Domain\Appointments\Limits\AssistantNeverConfirms;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\HardLimit;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\LostHolds;

/**
 * Pevná hranice (datový model §9.1): parťák, který nejedná za uživatele (rozhovor se
 * zákazníkem), nepřevede termín do domluveného bez povolení oblasti. Potvrzuje řemeslník (sám,
 * nebo parťák za něj, když ho o to požádá nebo má oblast povolenou, #212) a zákazník, každý za
 * sebe. S povolením oblasti v rozsahu zákazníka termínu (strop brány, #344) potvrdí parťák i
 * v rozhovoru se zákazníkem, za stranu řemeslníka (zakladatel 3. 11. 2026: „Potvrdit i držet čas
 * na práci“), ale ne termín, jehož domluva by uvolnila jiné čekající podržení: srážku rozhodne
 * řemeslník otázkou, dřívější podržení čas dostane (#27, rozhodnutí 3; manažer k review #348,
 * kolo 2, B2). Povolení v rozsahu jednoho zákazníka tak nezmění termín jiného.
 *
 * Srážka se čte před transakcí akce, bez zámku pracovníka. Podržení, které vznikne souběžně
 * mezi kontrolou a potvrzením, je pozdější než potvrzovaný termín, takže prohraje i podle #27.
 * Srážku dvou zákazníků parťák nerozhodne sám ani s povolením (zakladatel 3. 11. 2026: „Navrhnout
 * optimalni reseni a zeptat se jestli souhlasi nebo co chce zmenit zase brat v potaz vse“); návrh
 * řešení řemeslníkovi přinese #352. Totéž u návrhu času hlídá `ProposeAppointmentTime`.
 */
final readonly class AssistantNeverConfirms implements HardLimit
{
    public function __construct(private LostHolds $lostHolds) {}

    public function check(Actor $actor, Action $action): ?string
    {
        if ($actor->kind !== ActorKind::Assistant || $actor->actsForUser() || ! $action instanceof ConfirmAppointment) {
            return null;
        }
        if (! $actor->actsWithGrant()) {
            return 'Termín potvrzuje řemeslník a zákazník, parťák jen s povolením oblasti.';
        }

        return $this->lostHolds->ifAgreed(AggregateLookup::find(Appointment::class, $action->appointmentId)) === []
            ? null
            : 'Termín se kryje s jiným čekajícím podržením; srážku rozhodne řemeslník.';
    }
}
