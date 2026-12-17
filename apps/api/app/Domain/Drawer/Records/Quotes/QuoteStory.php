<?php

namespace App\Domain\Drawer\Records\Quotes;

use App\Domain\Actions\ActorKind;
use App\Domain\Documents\Story\StoryStep;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;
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
 * `declined`, `withdrawn`), čas v pásmu firmy, číslo verze, které se týkal, a `by`: kdo krok provedl (`customer`,
 * `tradesman`, `system`; odmítnutí zákazníkem × odmítnutí při ztrátě zakázky, které provede řemeslník, #1534). Řazení a pásmo sdílí {@see StoryStep}
 * s příběhem dokladu (#1511). Důvod odmítnutí ani částky v příběhu nejsou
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

    private const string TRADESMAN = 'tradesman';

    /**
     * Kdo krok provedl podle aktéra události: zákazník přes odkaz v portálu, systém (odmítnutí při ztrátě zakázky,
     * #1534); ostatní aktéři (řemeslník, Bára za něj) jsou řemeslník.
     *
     * @var array<string, string>
     */
    private const array BY = [ActorKind::CustomerLink->value => 'customer', ActorKind::System->value => 'system'];

    public function __construct(private EventLog $log) {}

    /** @return list<array{kind: string, at: string, revision_no: int|null, by: string}> */
    public function of(Quote $quote, Timezone $timezone): array
    {
        $steps = [];
        foreach (self::STEPS as $event => $kind) {
            foreach ($this->log->matching($event, aggregateId: $quote->id) as $stored) {
                $number = $stored->payload['revision_no'] ?? null;
                $steps[] = new StoryStep($kind, $stored->occurredAt, $stored->seq, revisionNo: is_int($number) ? $number : null, by: self::BY[$stored->actorKind] ?? self::TRADESMAN);
            }
        }

        // Řazení a pásmo sdílí příběh dokladu ({@see StoryStep::ordered()}).
        return array_map(fn (StoryStep $step) => ['kind' => $step->kind, 'at' => IsoTimeRange::instantIn($step->at, $timezone), 'revision_no' => $step->revisionNo, 'by' => $step->by ?? self::TRADESMAN], StoryStep::ordered($steps, $timezone->name));
    }
}
