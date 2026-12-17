<?php

namespace App\Domain\Drawer\Records\Quotes;

use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;
use App\Domain\Events\StoredEvent;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\Events\QuoteCreated;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\Events\QuoteWithdrawn;
use App\Domain\Quotes\Quote;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;

/**
 * Příběh nabídky (#1535, příběh 139): co se s ní stalo a kdy, z událostí `Quote*` nad jejím agregátem od nejstarší
 * (kroky se stejným časem jdou podle pořadí v logu). Krok je stálý kód (`created`, `edited`, `sent`, `accepted`,
 * `declined`, `withdrawn`), čas v pásmu firmy a číslo verze, které se týkal. Důvod odmítnutí ani částky v příběhu nejsou
 * (log nese jen vazby a číslo verze, ADR 0040). Druh kroku je kód z tabulky událostí, nic se podle něj nevětví. Čte
 * ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class QuoteStory
{
    /** @var array<class-string<EventType>, string> událost nabídky => kód kroku */
    private const array STEPS = [
        QuoteCreated::class => 'created',
        QuoteEdited::class => 'edited',
        QuoteSent::class => 'sent',
        QuoteAccepted::class => 'accepted',
        QuoteDeclined::class => 'declined',
        QuoteWithdrawn::class => 'withdrawn',
    ];

    public function __construct(private EventLog $log) {}

    /** @return list<array{kind: string, at: string, revision_no: int|null}> */
    public function of(Quote $quote, Timezone $timezone): array
    {
        /** @var list<array{StoredEvent, string}> $events */
        $events = [];
        foreach (self::STEPS as $event => $kind) {
            foreach ($this->log->matching($event, aggregateId: $quote->id) as $stored) {
                $events[] = [$stored, $kind];
            }
        }
        usort($events, fn (array $a, array $b) => $a[0]->seq <=> $b[0]->seq);

        return array_map(function (array $step) use ($timezone): array {
            [$stored, $kind] = $step;
            $number = $stored->payload['revision_no'] ?? null;

            return ['kind' => $kind, 'at' => IsoTimeRange::instantIn($stored->occurredAt, $timezone), 'revision_no' => is_int($number) ? $number : null];
        }, $events);
    }
}
