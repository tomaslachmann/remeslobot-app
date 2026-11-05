<?php

namespace App\Domain\Crystallization\Values\Item;

use App\Domain\Crystallization\Values\StructuredValue;

/**
 * Položka ceníku: jen její `item_id` a jak ji řemeslník řekl, nikdy částka (ADR 0042: peníze
 * z ceníku, ne z řeči).
 */
final readonly class ItemValue extends StructuredValue
{
    public const string NAME = 'item';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return [
            'item_id' => ['type' => 'string', 'description' => 'id položky ceníku z kontextu firmy; položku, kterou ceník nemá, vrať jako free_item'],
            'said_name' => ['type' => 'string', 'description' => 'jak řemeslník položku řekl'],
        ];
    }

    protected function nonEmpty(): array
    {
        return ['item_id'];
    }

    protected function referenceField(): string
    {
        return 'item_id';
    }

    protected function rowNameField(): string
    {
        return 'said_name';
    }
}
