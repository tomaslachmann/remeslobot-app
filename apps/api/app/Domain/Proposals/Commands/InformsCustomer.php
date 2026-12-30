<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Allowances\CustomerInformed;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use Carbon\CarbonImmutable;

/**
 * Odložený příkaz, po kterém se to má zákazník dozvědět zprávou (#2549). Z ověřeného vstupu řekne, jaká zpráva po souhlasu
 * odejde a do kdy má smysl; dohoda podle toho kartu nevyřídí, když by zpráva odešla pozdě nebo nikdy
 * ({@see CustomerInformed}). Příkaz, který sám nic neposílá (podržení a přesun termínu), řekne jen čas; zprávu k němu má jiný krok
 * téže karty.
 */
interface InformsCustomer extends DeferredCommand
{
    /**
     * Okna zpráv ({@see MessageWindow}), se kterými po souhlasu odejdou zprávy zákazníkovi; `[]`, když žádná.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public function messageWindows(array $input): array;

    /**
     * Časy, do kterých se to zákazník musí dozvědět (začátek termínu, o kterém zpráva mluví, nebo lhůta na jeho potvrzení); `[]`, když žádný není.
     *
     * @param  array<string, mixed>  $input
     * @return list<CarbonImmutable>
     *
     * @throws Rejection čas nebo lhůtu nejde určit
     */
    public function mustKnowBy(array $input): array;
}
