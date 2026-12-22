<?php

namespace App\Domain\HandoverProtocols\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\HandoverProtocols\Actions\DiscardHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\Job;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro předávací protokoly (#1569, ADR 0040): nepodepsaný protokol u jeho zakázky se zahodí
 * stejně jako na pokyn řemeslníka ({@see DiscardHandoverProtocol}), i s odkazy na fotky; popis práce a výhrady
 * jsou volný text a prázdný protokol databáze nedrží. Podepsaný protokol je doklad o předání a zůstane beze změny.
 *
 * Zakázka se zamyká před protokolem, jako u podpisu ({@see SignHandoverProtocol}): souběžný podpis buď doběhne
 * a protokol zůstane jako podepsaný, nebo počká a protokol už nenajde. Nový protokol k zakázce vymazaného nevznikne
 * ({@see DraftHandoverProtocol}).
 */
final readonly class HandoverProtocolsErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'handover_protocols';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $jobIds = Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->lock('for no key update')->pluck('id')->all();
        $unsigned = HandoverProtocol::query()->whereIn('job_id', $jobIds)->whereNull('signed_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($unsigned as $protocol) {
            // Vnitřek akce, ne `Actions::run`: zahození je součást běžícího výmazu a jeho záznamu příkazu.
            (new DiscardHandoverProtocol($protocol->id, $protocol->version))->handle($context);
        }
    }
}
