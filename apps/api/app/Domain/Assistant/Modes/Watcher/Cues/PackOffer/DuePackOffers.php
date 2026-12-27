<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\PackOffer;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Exports\DuePackOffer;

/** Zralý podnět nabídky balíku pro účetní ({@see PackOfferCues}, #2442) předá kódu, který řemeslníka osloví. */
final readonly class DuePackOffers implements Consumer
{
    public function __construct(private DuePackOffer $offer) {}

    public function name(): string
    {
        return 'assistant.pack_offers';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(CueUpdated::class) || ($event->payload['drop_reason'] ?? null) !== CueDropReason::PackOffered->value) {
            return;
        }
        $sourceRef = AssistantCue::query()->whereKey($event->aggregateId)->value('source_ref');
        $exportId = is_string($sourceRef) ? PackOfferCues::exportId($sourceRef) : null;
        if ($exportId !== null) {
            $this->offer->offer($exportId);
        }
    }
}
