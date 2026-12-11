<?php

namespace App\Domain\Documents\Story\Sources;

use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Story\StorySource;
use App\Domain\Documents\Story\StoryStep;
use App\Domain\Events\EventLog;

/**
 * Krok „oprava dobropisem“ (`correction`): každý vystavený dobropis k dokladu s časem svého vystavení z logu (stejné hodiny jako ostatní
 * kroky) a ID dobropisu.
 */
final readonly class CreditNoteSource implements StorySource
{
    public const string KIND = 'correction';

    public function __construct(private EventLog $log) {}

    public function steps(Document $document): array
    {
        /** @var list<string> $credits */
        $credits = Document::query()->where('original_document_id', $document->id)->where('state', Document::ISSUED)->pluck('id')->all();
        $steps = [];
        foreach ($this->log->latestOf(DocumentIssued::class, $credits) as $credit => $issued) {
            $steps[] = new StoryStep(self::KIND, $issued->occurredAt, $issued->seq, documentId: $credit);
        }

        return $steps;
    }
}
