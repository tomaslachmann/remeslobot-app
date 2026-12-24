<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Files\Events\LinksJobFromPayload;

/**
 * Platba je stornovaná (CONTEXT: Platba; #52 část C): stopa v historii zakázky, že řemeslník platbu vzal zpět
 * a doklad je znovu k úhradě. Jako u {@see PaymentRecorded} bez částky; kdo storno potvrdil, nese aktér události.
 */
final class PaymentReversed implements ChangesLinkedRecord, Cueing, LinksAggregates
{
    use CuesDocumentJob, LinksJobFromPayload;

    public function name(): string
    {
        return 'payment.reversed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'payment';
    }

    public function payload(): array
    {
        return [...DocumentOwner::fields(), 'document_id' => Field::id()];
    }

    /** Platba i její storno mění, kolik na dokladu zbývá. */
    public function linkedRecords(): array
    {
        return ['document_id'];
    }
}
