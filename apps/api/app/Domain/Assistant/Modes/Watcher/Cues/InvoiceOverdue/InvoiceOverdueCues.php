<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Events\Consumer;
use App\Domain\Events\CueSubject;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Faktura přešla do splatnosti (#1519, story #1516, ADR 0044): při vystavení dokladu se nad zakázkou dokladu (u dokladu jen na člověka v jeho místnosti, ADR 0002) založí
 * odložený podnět `timer`, který přijde na řadu v den po splatnosti ráno v pásmu firmy (hranice `BillingState::Overdue`,
 * `DocumentBilling`). Ráno je čas ranní porady firmy (dohoda `briefing_time`, bez ní 7:00), ne vlastní konstanta.
 * Žádné „+3 dny“ ani „+7 dní“: kdy se ozvat a kdy znovu, rozhodne parťák (`revisit_at`) nad složkou; kód jen budí.
 *
 * Jeden podnět na doklad: `source_ref` je `document:{id}:overdue` (UNIQUE `company_id`, `kind`, `source_ref`), takže
 * opakované zpracování téže události nic nezaloží. Podnět nevznikne pro doklad, který vlastní úhradu nemá (dobropis
 * a jiný opravný doklad), ani pro doklad bez zakázky a bez místnosti člověka, nebo už bez zbytku k úhradě. Zaplacená či dobropisovaná faktura
 * v době probuzení: složka ji nenese ({@see DocumentBilling}, #1517) a tah mlčí; uzavřenou zakázku bez otevřených
 * dokladů zahodí stráž `closed_subject`. Vypnuté hlídání ({@see OverdueInvoices}) podnět zahodí až při probuzení.
 */
final readonly class InvoiceOverdueCues implements Consumer
{
    private const string PREFIX = 'document:';

    private const string SUFFIX = ':overdue';

    public function __construct(
        private Actions $actions,
        private DocumentTypes $types,
        private Briefings $briefings,
    ) {}

    public function name(): string
    {
        return 'assistant.invoice_overdue_cues';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(DocumentIssued::class)) {
            return;
        }
        $document = Document::query()->findOrFail($event->aggregateId);
        $subject = self::subject($document);
        if ($subject === null || $document->due_date === null || $this->types->get($document->doc_type)->corrects() !== null) {
            return;
        }
        if (DocumentBilling::outstanding($document) <= 0) {
            return;
        }
        $day = LocalDate::fromString($document->due_date)->next();
        $dueAt = $this->briefings->at($day, 'morning', CarbonImmutable::now());

        $this->actions->run(Actor::system($event->companyId), new RecordCue(
            $subject->type,
            $subject->id,
            CueKind::Timer,
            self::sourceRef($document->id),
            $dueAt->toIso8601ZuluString('microsecond'),
            (string) $day,
        ));
    }

    public static function sourceRef(string $documentId): string
    {
        return self::PREFIX.$documentId.self::SUFFIX;
    }

    /** Vznikl podnět z faktury po splatnosti? */
    public static function isSource(string $sourceRef): bool
    {
        return str_starts_with($sourceRef, self::PREFIX) && str_ends_with($sourceRef, self::SUFFIX);
    }

    /** Doklad se zakázkou budí nad zakázkou, doklad jen na člověka (ADR 0002) v jeho místnosti; bez místnosti podnět není. */
    private static function subject(Document $document): ?CueSubject
    {
        if ($document->job_id !== null) {
            return CueSubject::job($document->job_id);
        }
        $room = $document->person_id === null ? null : RoomCustomer::roomIdOfPerson($document->person_id);

        return $room === null ? null : CueSubject::room($room);
    }
}
