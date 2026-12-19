<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\Schema\Field;

/**
 * Karta požádala řemeslníka `requested_by` o podpis zařízení (#1810, ADR 0049 zásada 7): při vzniku z jeho pokynu
 * v rozhovoru, nebo když větou souhlasil s kartou, která podpis chce. Není to odpověď, karta dál čeká. Jeho slova
 * v payloadu nejsou (ADR 0040), čtou se z karty.
 */
final class ProposalSignatureRequested implements EventType, LeavesRecordUnchanged
{
    public function name(): string
    {
        return 'proposal.signature_requested';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'proposal';
    }

    public function payload(): array
    {
        return ['requested_by' => Field::id()];
    }
}
