<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\Schema\Field;

/**
 * Komu doklad patří, jak to nesou události dokladu a jeho plateb: zakázka, nebo bez ní přímo člověk (ADR 0002,
 * #1884). Vyplněné je právě jedno, hlídá to CHECK `documents_customer_check`; událost jen opisuje doklad.
 */
final class DocumentOwner
{
    /**
     * @return array{job_id: Field, person_id: Field}
     */
    public static function fields(): array
    {
        return ['job_id' => Field::id()->nullable(), 'person_id' => Field::id()->nullable()];
    }
}
