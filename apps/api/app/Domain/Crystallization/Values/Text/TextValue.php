<?php

namespace App\Domain\Crystallization\Values\Text;

use App\Domain\Crystallization\Values\StructuredValue;

/** Krátký text tak, jak ho řemeslník řekl (k čemu termín je). Kód ho nečte. */
final readonly class TextValue extends StructuredValue
{
    public const string NAME = 'text';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return ['said' => ['type' => 'string', 'description' => 'krátce, jak to řemeslník řekl']];
    }

    protected function nonEmpty(): array
    {
        return ['said'];
    }
}
