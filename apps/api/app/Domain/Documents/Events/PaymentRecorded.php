<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Files\Events\LinksJobFromPayload;

/**
 * Platba vznikla s alokací na doklad (CONTEXT: Platba; #52). Log nese vazbu na zakázku nebo člověka dokladu
 * ({@see DocumentOwner}), na doklad a zdroj platby; částka v něm není (peníze vidí jen vlastník a log čtou i projekce pro ostatní).
 */
final class PaymentRecorded implements ChangesLinkedRecord, Cueing, LinksAggregates
{
    use CuesDocumentJob, LinksJobFromPayload;

    public function name(): string
    {
        return 'payment.recorded';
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
        return [...DocumentOwner::fields(), 'document_id' => Field::id(), 'source' => Field::oneOf('manual', 'bank')];
    }

    /** Platba i její storno mění, kolik na dokladu zbývá. */
    public function linkedRecords(): array
    {
        return ['document_id'];
    }
}
