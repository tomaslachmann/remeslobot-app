<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentCollision;

use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\Question\Contents\Collision\CollisionQuestion;

/**
 * Dvě čekající podržení na stejný čas (rozhodnutí zakladatele 3 v #27): „Novák i Dvořák chtějí
 * úterý 10:00. Navrhuju: Novák úterý 10:00, Dvořákovi nabídnu středu 9:00 nebo čtvrtek 14:00.“
 * Obsah a možnosti viz {@see CollisionQuestion}; `kept_appointment_id` je dřívější podržení.
 * `accept` ho potvrdí za řemeslníka; pozdější tím prohraje a uvolní se hned (`lost_collision`,
 * zakladatel 3. 11. 2026, bod 8). Nabídku jiných časů zákazníkovi přinese pravidlo Hlídače
 * v samostatném ticketu. Že čas dostane dřívější podržení, je moje rozhodnutí (implementace)
 * podle příkladu zakladatele.
 */
final readonly class CollisionContent extends CollisionQuestion
{
    public function name(): string
    {
        return 'appointment_collision';
    }

    protected function accepted(array $payload): CommandCall
    {
        return new CommandCall('confirm_appointment', ['appointment_id' => $payload['kept_appointment_id'], 'version' => $payload['kept_version']]);
    }
}
