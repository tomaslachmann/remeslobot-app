<?php

namespace App\Domain\Papers\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Papers\Actions\EditPaper;

/** Dokument dostal další verzi; log nese jen kódy změněných částí ({@see EditPaper::FIELDS}). */
final class PaperEdited implements EventType, LinksAggregates
{
    use BelongsToPaper;

    public function name(): string
    {
        return 'paper.edited';
    }

    public function payload(): array
    {
        return [...self::owner(), 'number' => Field::integer(), 'fields' => Field::subsetOf(...EditPaper::FIELDS), 'block_count' => Field::integer()];
    }
}
