<?php

namespace App\Domain\HandoverProtocols\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * PDF podepsaného předávacího protokolu je vyrenderované a uložené (#1952): soubor v modulu Files a řádek
 * `handover_protocol_renders`, který se už nemění. Log nese jen vazby (zakázka, soubor, záznam renderu), obsah
 * protokolu ani PDF ne (ADR 0040).
 */
final class HandoverProtocolPdfRendered implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToHandoverProtocol;

    public function name(): string
    {
        return 'handover_protocol.pdf_rendered';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'file_id' => Field::id(), 'render_id' => Field::id()];
    }
}
