<?php

namespace App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\CollisionResolution;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Registry\Named;

/**
 * Strana srážky podle toho, na koho čekající termín čeká (#352): jméno modulu je hodnota stavu termínu
 * ({@see AppointmentState}). Modul říká, jakým odloženým příkazem termín čas dostane a jakým o něj přijde,
 * když druhému zákazníkovi jiný čas nenabízíme. Pořadí kroků skládá {@see CollisionResolution}; podle stavu
 * se nevětví, modul si vybere z registru.
 */
interface CollisionSide extends Named
{
    /**
     * Kroky, kterými termín čas dostane; prázdné, když ho už drží a jen zůstane platit.
     *
     * @return list<CommandCall>
     */
    public function wins(Appointment $appointment): array;

    /**
     * Kroky, kterými termín čas prohraje s termínem `$winner` bez nabídky jiného času; poběží po krocích
     * vítěze. `$winnerAgreed`: vítěz se kroky domluví, takže prohraná podržení uvolní systém sám.
     *
     * @return list<CommandCall>
     */
    public function loses(Appointment $appointment, Appointment $winner, bool $winnerAgreed): array;
}
