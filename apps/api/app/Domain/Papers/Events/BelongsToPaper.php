<?php

namespace App\Domain\Papers\Events;

use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Files\Events\LinksJobFromPayload;

/**
 * Společné pro události dokumentu: druh agregátu, komu dokument patří (zakázka, nebo člověk) a vazba `job_id`
 * ({@see LinksJobFromPayload}). Název, bloky ani strany do logu nepatří (ADR 0040). Třída s touto vlastností
 * implementuje {@see LinksAggregates}.
 */
trait BelongsToPaper
{
    use LinksJobFromPayload;

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'paper';
    }

    /** @return array{job_id: Field, person_id: Field} */
    private static function owner(): array
    {
        return ['job_id' => Field::id()->nullable(), 'person_id' => Field::id()->nullable()];
    }
}
