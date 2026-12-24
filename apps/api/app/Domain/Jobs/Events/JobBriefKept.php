<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Jobs\Briefs\BriefSide;

/**
 * Zápis poptávky zakázky se přepsal (#1717). Text v logu není (ADR 0040), je jen u zápisu; událost nese jen stranu
 * zápisu. Je tu proto, aby změnu poznala paměť nástrojů: čtení zakázky zápis nese, a bez události by po jeho přepsání
 * nezastaralo a částka z něj by dál platila za nezměněnou. Podnět k zamyšlení to není.
 */
final class JobBriefKept implements EventType, LinksAggregates
{
    use BelongsToJob;

    public function name(): string
    {
        return 'job.brief_kept';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['side' => Field::oneOf(...BriefSide::cases())];
    }
}
