<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Skipped;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Events\Consumer;
use App\Domain\Events\CoversSkippedCue;
use App\Domain\Events\EventLog;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;

/**
 * Pojistka za myšlení (review #1344 S1, #231): podnět z události, který stráž zahodila nebo sloučila do porady
 * ({@see CueVerdict::drop()}, {@see CueVerdict::mergeInto()}), vlastní tah nedostane. Pojistky ({@see CoversSkippedCue})
 * pak dostanou jeho událost a samy poznají, co z ní musí vzniknout i bez myšlení (oznámení řemeslníkovi o změně
 * termínu). Odložený podnět (dávka, odklad) i podnět, který vzal tah, pojistku nevolá: o něm rozhodne myšlení.
 *
 * Konzument, ne krok ve stráži: pojistka zapisuje vlastním příkazem s klíčem z ID události, který uvnitř příkazu
 * stráže mít nesmí (vnořená akce je bez klíče), a její chyba nezastaví přijetí podnětu.
 */
final readonly class SkippedCueCovers implements Consumer
{
    /** Stavy podnětu, ke kterému už myšlení nedojde. */
    private const array SKIPPED = [CueStatus::Dropped, CueStatus::Merged];

    public function __construct(
        private EventLog $events,
        /** @var iterable<CoversSkippedCue> */
        private iterable $covers = [],
    ) {}

    public function name(): string
    {
        return 'assistant.skipped_cues';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $status = $event->payload['status'] ?? null;
        if (! $event->is(CueUpdated::class) || ! is_string($status) || ! in_array(CueStatus::tryFrom($status), self::SKIPPED, true)) {
            return;
        }
        // Zdrojem jen podnětu z události je ID události; porada a budíky mají vlastní zdroj.
        $source = AssistantCue::query()->whereKey($event->aggregateId)->where('kind', CueKind::Event)->value('source_ref');
        $skipped = is_string($source) ? $this->events->findById($source) : null;
        if ($skipped === null) {
            return;
        }
        foreach ($this->covers as $cover) {
            $cover->cover($skipped);
        }
    }
}
