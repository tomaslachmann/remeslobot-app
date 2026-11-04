<?php

namespace App\Domain\Crystallization\Values\Number;

use App\Domain\Crystallization\Values\StructuredValue;

/** Číslo: množství, hodiny jako desetinné číslo v hodinách, rozměry v milimetrech (návrh §3.2). */
final readonly class NumberValue extends StructuredValue
{
    public const string NAME = 'number';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return ['value' => ['type' => 'number']];
    }
}
