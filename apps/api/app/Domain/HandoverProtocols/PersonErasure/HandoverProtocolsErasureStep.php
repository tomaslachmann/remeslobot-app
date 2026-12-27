<?php

namespace App\Domain\HandoverProtocols\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\HandoverProtocols\Actions\DiscardHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\EditHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDrafted;
use App\Domain\HandoverProtocols\Events\HandoverProtocolEdited;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\PersonErasure\JobTenure;
use App\Domain\Jobs\PersonErasure\JobTenures;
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
 *
 * U zakázky, která mezitím přešla na jiného zákazníka, se zahodí protokol, jehož text naposled někdo napsal, dokud byla
 * vymazaného ({@see JobTenures}, #1570). Protokol, kterému od té doby někdo změnil popis práce nebo výhrady, patří novému
 * zákazníkovi a zůstane celý; změna jen fotek text nemění. Přepsané zakázky zamyká předem krok zakázek.
 *
 * Popis práce a výhrady zmizí i ze vstupů příkazů, které je zapsaly nebo zkusily zapsat (#1570), i u podepsaného
 * a dřív zahozeného protokolu: znění, které zákazník podepsal, drží neměnný protokol, ne vstup. U přepsané zakázky jen
 * ze vstupů z doby, kdy byla vymazaného.
 */
final readonly class HandoverProtocolsErasureStep implements ErasureStep
{
    public function __construct(private EventLog $events, private JobTenures $tenures) {}

    public function name(): string
    {
        return 'handover_protocols';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $jobIds = JobCustomer::lockJobsOf($personIds);
        $former = $this->tenures->formerOfPersons($personIds);
        $formerJobIds = array_merge([], ...array_map(fn (JobTenure $tenure): array => $tenure->jobIds, $former));
        $unsigned = HandoverProtocol::query()->whereIn('job_id', [...$jobIds, ...$formerJobIds])->whereNull('signed_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($unsigned as $protocol) {
            if (! in_array($protocol->job_id, $jobIds, true) && ! $this->writtenDuring($former, $protocol)) {
                continue;
            }
            // Vnitřek akce, ne `Actions::run`: zahození je součást běžícího výmazu a jeho záznamu příkazu.
            (new DiscardHandoverProtocol($protocol->id, $protocol->version))->handle($context);
        }
        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            $protocolIds = $this->protocolsOf($tenure->jobIds);
            InvocationInput::redact($context, DraftHandoverProtocol::class, ['jobId' => $tenure->jobIds], during: $tenure->period);
            InvocationInput::redact($context, EditHandoverProtocol::class, ['protocolId' => $protocolIds], during: $tenure->period);
            InvocationInput::redact($context, SignHandoverProtocol::class, ['protocolId' => $protocolIds], during: $tenure->period);
        }
    }

    /**
     * Všechny protokoly, které u zakázek kdy vznikly, i zahozené: ty zná už jen log událostí.
     *
     * @param  list<string>  $jobIds
     * @return list<string>
     */
    private function protocolsOf(array $jobIds): array
    {
        $protocolIds = [];
        foreach ($jobIds as $jobId) {
            foreach ($this->events->matching(HandoverProtocolDrafted::class, ['job_id' => $jobId]) as $drafted) {
                $protocolIds[] = $drafted->aggregateId;
            }
        }

        return $protocolIds;
    }

    /**
     * Napsal dnešní text protokolu někdo, dokud zakázka patřila vymazávanému? Naposled ho napsala poslední změna popisu
     * práce nebo výhrad, a když žádná není, založení.
     *
     * @param  list<JobTenure>  $tenures
     */
    private function writtenDuring(array $tenures, HandoverProtocol $protocol): bool
    {
        $edits = array_filter(
            $this->events->matching(HandoverProtocolEdited::class, aggregateId: $protocol->id),
            fn (StoredEvent $edit): bool => array_any((array) $edit->payload['fields'], fn (mixed $field): bool => in_array($field, ['work', 'reservations'], true)),
        );
        $written = end($edits) ?: $this->events->latest(HandoverProtocolDrafted::class, $protocol->id);

        return $written !== null && array_any($tenures, fn (JobTenure $tenure): bool => in_array($protocol->job_id, $tenure->jobIds, true) && $tenure->period->covers($written->id));
    }
}
