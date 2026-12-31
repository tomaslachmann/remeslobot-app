<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\Proposal;
use Carbon\CarbonImmutable;

/** Odložený příkaz, který po souhlasu pošle jednu zprávu zákazníkovi a ví, do kdy platí a jestli ještě čeká (#465, #2550). */
interface SendsApprovedMessage extends InformsCustomer
{
    /**
     * Do kdy platí zpráva, kterou by souhlas teď poslal; `null` bez platnosti.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function validUntil(array $input, Proposal $proposal): ?CarbonImmutable;

    /**
     * Do kdy schválená zpráva ještě čeká na dobu zpráv (`held_until`); `null`, když už odešla, vrátila se nebo nečeká.
     * Fakt pro slova rozhodnutí, ať Bára neřekne, že zpráva odešla.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function waitingUntil(array $input, Proposal $proposal): ?CarbonImmutable;
}
