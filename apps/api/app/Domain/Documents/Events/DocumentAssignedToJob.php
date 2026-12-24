<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Doklad bez zakázky se přiřadil k zakázce téhož zákazníka (#1882). Payload nese obě vazby naráz: `job_id` nové zakázky
 * (událost je tak na časové ose zakázky) a `person_id` člověka, kterému doklad patřil dosud, typ dokladu a počet
 * opravných dokladů, které šly s ním. Dřívější události dokladu zůstávají, jak byly (log se jen připisuje).
 */
final class DocumentAssignedToJob implements ChangesLinkedRecord, EventType, LinksAggregates
{
    use BelongsToDocument;

    public function name(): string
    {
        return 'document.assigned_to_job';
    }

    public function payload(): array
    {
        return [...DocumentOwner::fields(), 'doc_type' => Field::code(), 'corrections' => Field::integer()];
    }

    /** Přiřazený koncept nese i čtení zakázky, ke které přibyl. */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
