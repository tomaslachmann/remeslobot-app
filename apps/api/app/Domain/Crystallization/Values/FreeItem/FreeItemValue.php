<?php

namespace App\Domain\Crystallization\Values\FreeItem;

use App\Domain\Crystallization\Values\StructuredValue;

/** Položka mimo ceník („baterie čtrnáct set“): jen jak ji řemeslník řekl (příběh 95). */
final readonly class FreeItemValue extends StructuredValue
{
    public const string NAME = 'free_item';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return ['said_name' => ['type' => 'string', 'description' => 'jak řemeslník položku mimo ceník řekl']];
    }

    protected function nonEmpty(): array
    {
        return ['said_name'];
    }

    protected function rowNameField(): string
    {
        return 'said_name';
    }
}
