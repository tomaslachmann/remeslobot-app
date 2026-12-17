<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\QuoteChanges;

use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\SubjectJobs;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Events\Cueing;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Quotes\Events\BelongsToQuote;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Postřeh „co se stalo s nabídkami“ (#1533, story #47 UC-3, UC-8): události nabídek na zakázkách ohniska složky (u člověka
 * jeho otevřené zakázky, {@see SubjectJobs}), nad kterými se Bára zamýšlí (typ je {@see Cueing}: odeslání, přijetí,
 * odmítnutí, stažení). Přijatá nabídka v otevřených věcech už není, a tak by se Bára o přijetí jinak nedozvěděla;
 * podnět jí řekne jen to, že se něco stalo (ADR 0044: co se u subjektu stalo, ukáže složka).
 *
 * Řádek nese jméno události, kdo ji způsobil (`by`, druh aktéra: zákazník přes odkaz, nebo řemeslník, který zakázku
 * uzavřel a nabídka se tím odmítla, review #1981), číslo verze a částku k úhradě ze snímku verze, které se událost
 * týká, s větou o dani ({@see QuoteRevision::spokenPayable()}, jako v portálu). Částku tak Bára řemeslníkovi řekne
 * z faktů, ne z hlavy. Kód nic nevykládá, jen vybírá pole. Důvod odmítnutí z portálu (#1542) je text zákazníka:
 * nese ho poslední řádek nabídky jako `customer_words` (stejné označení jako u karet, #1995), ať Bára řemeslníkovi
 * řekne i proč. Důvod má jen odmítnutá nabídka a poslední podnět takové nabídky je vždy to odmítnutí (nové odeslání
 * důvod maže, `SendQuote`), takže starší odmítnutí téže nabídky ho nedostane. Složka firmy postřeh nemá: odeslané
 * nabídky firmy jsou v otevřených věcech.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class QuoteChanges implements ObservationSource
{
    public const string NAME = 'quote_changes';

    public function __construct(
        private EventLog $log,
        private EventTypes $types,
        private SubjectJobs $jobs,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $aggregate = $this->types->get(QuoteSent::class)->aggregate();
        $events = array_values(array_filter(
            $this->log->ofJobs($aggregate, $this->jobs->ids($focus), $since, $limit),
            fn (StoredEvent $event): bool => $this->types->named($event->type) instanceof Cueing,
        ));
        $revisions = QuoteRevision::query()->whereIn('id', array_map(fn (StoredEvent $event) => self::payload($event)['revision_id'], $events))->get()->keyBy('id');
        $last = [];
        foreach ($events as $event) {
            $last[$event->aggregateId] = $event->id;
        }
        /** @var array<string, string> $reasons */
        $reasons = Quote::query()->whereIn('id', array_keys($last))->whereNotNull('decline_reason')->pluck('decline_reason', 'id')->all();

        return array_map(function (StoredEvent $event) use ($timezone, $revisions, $last, $reasons): array {
            $payload = self::payload($event);
            $payable = $revisions->get($payload['revision_id'])?->spokenPayable();
            $words = $last[$event->aggregateId] === $event->id ? ($reasons[$event->aggregateId] ?? null) : null;

            return [
                'at' => IsoTimeRange::instantIn($event->occurredAt, $timezone),
                'ref' => (new RecordAddress(QuotesRecordKind::NAME, $event->aggregateId))->toString(),
                'event' => $event->type,
                'by' => $event->actorKind,
                'revision_no' => $payload['revision_no'],
                ...($payable === null ? [] : ['payable' => $payable]),
                ...($words === null ? [] : ['customer_words' => $words]),
            ];
        }, $events);
    }

    /**
     * Vazby události nabídky ({@see BelongsToQuote}).
     *
     * @return array{job_id: string, revision_id: string, revision_no: int}
     */
    private static function payload(StoredEvent $event): array
    {
        /** @var array{job_id: string, revision_id: string, revision_no: int} $payload schéma typu události */
        $payload = $event->payload;

        return $payload;
    }
}
