<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Events\Consumer;
use App\Domain\Events\Cueing;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rules\Kinds\BriefingTime\BriefingTimeKind;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Faktura přešla do splatnosti (#1519, story #1516, ADR 0044): při vystavení dokladu se nad zakázkou dokladu založí
 * odložený podnět `timer`, který přijde na řadu v den po splatnosti ráno v pásmu firmy (hranice `BillingState::Overdue`,
 * `DocumentBilling`). Ráno je čas ranní porady firmy (dohoda `briefing_time`, bez ní 7:00), ne vlastní konstanta.
 * Žádné „+3 dny“ ani „+7 dní“: kdy se ozvat a kdy znovu, rozhodne parťák (`revisit_at`) nad složkou; kód jen budí.
 *
 * Jeden podnět na doklad: `source_ref` je `document:{id}:overdue` (UNIQUE `company_id`, `kind`, `source_ref`), takže
 * opakované zpracování téže události nic nezaloží. Podnět nevznikne pro doklad, který vlastní úhradu nemá (dobropis
 * a jiný opravný doklad), ani pro doklad bez zakázky nebo už bez zbytku k úhradě. Zaplacená či dobropisovaná faktura
 * v době probuzení: složka ji nenese ({@see DocumentBilling}, #1517) a tah mlčí; uzavřenou zakázku bez otevřených
 * dokladů zahodí stráž `closed_subject`.
 */
final readonly class InvoiceOverdueCues implements Consumer
{
    public function __construct(
        private Actions $actions,
        private EventTypes $events,
        private DocumentTypes $types,
        private RulesInEffect $rules,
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
        $type = $this->events->named($event->type);
        $subject = $type instanceof Cueing ? $type->cueSubject($event) : null;
        $document = Document::query()->find($event->aggregateId);
        if ($subject === null || $document === null || $document->due_date === null || $this->types->get($document->doc_type)->corrects() !== null) {
            return;
        }
        if (DocumentBilling::outstanding($document) <= 0) {
            return;
        }
        $day = LocalDate::fromString($document->due_date)->next();
        $time = BriefingTimeKind::time($this->rules->of(BriefingTimeKind::NAME, new RuleTarget, CarbonImmutable::now()) ?? throw new LogicException('Druh briefing_time nemá výchozí větu.'), 'morning');
        [$dueAt] = Company::current()->timezone->day($day)->occurrences($time);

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
        return "document:{$documentId}:overdue";
    }
}
