<?php

namespace App\Domain\Crystallization\Values\Day;

use App\Domain\Crystallization\Values\StructuredValue;

/** Den bez času v pásmu firmy („pokládka u Svobody v pondělí“). */
final readonly class DayValue extends StructuredValue
{
    public const string NAME = 'day';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return ['day' => ['type' => 'string', 'description' => 'den ve tvaru YYYY-MM-DD, když řemeslník čas neřekl']];
    }
}
