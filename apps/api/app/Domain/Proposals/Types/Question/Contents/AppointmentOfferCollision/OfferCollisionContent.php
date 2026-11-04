<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentOfferCollision;

use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\Question\Contents\Collision\CollisionQuestion;

/**
 * Podržení se kryje s dřívější nabídkou nebo přesunem řemeslníka jinému zákazníkovi, který čeká
 * na zákazníka: „Novák chce středu 9:00, kterou jsi nabídl Dvořákovi. Navrhuju: Dvořákovi nabídka
 * platí, Novákovi nabídnu úterý 12:00 nebo středu 8:00.“ Vzniká u podržení parťáka s povolením
 * oblasti, které by jinak bylo rovnou domluvené (review #348, kolo 4, S1): srážku dvou zákazníků
 * rozhodne řemeslník, ne parťák ani lhůta (zakladatel 3. 11. 2026, #352). Obsah a možnosti viz
 * {@see CollisionQuestion}; `kept_appointment_id` je nabídka, kterou za zákazníka potvrdit nejde.
 * `accept` proto podržení uvolní jako prohranou srážku (`lost_collision`, stejně jako u dvou
 * podržení, takže mu Hlídač nabídne jiné časy) a nabídka zůstane beze změny (rozhodnutí manažera
 * z „proste idealni asistent“). Že čas dostane dřívější nabídka, je moje rozhodnutí (implementace)
 * stejně jako u dvou podržení.
 *
 * TODO(#352): otázku nahradí návrh řešení parťáka, se kterým řemeslník souhlasí, nebo ho změní;
 * jiné časy zákazníkovi podržení pak nabídne parťák.
 */
final readonly class OfferCollisionContent extends CollisionQuestion
{
    public function name(): string
    {
        return 'appointment_offer_collision';
    }

    protected function accepted(array $payload): CommandCall
    {
        return new CommandCall('release_lost_collision', [
            'appointment_id' => $payload['appointment_id'],
            'version' => $payload['version'],
            'winner_appointment_id' => $payload['kept_appointment_id'],
        ]);
    }
}
