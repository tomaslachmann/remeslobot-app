<?php

namespace App\Domain\Crystallization\Values\Time;

use App\Domain\Crystallization\Values\StructuredValue;

/**
 * Den a čas v pásmu firmy (návrh §3.2). Řekl-li řemeslník jen den, je to `day`. Tvar dne a času
 * hlídají pravidla otázkou (nečitelný čas), ne převod.
 */
final readonly class TimeValue extends StructuredValue
{
    public const string NAME = 'time';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return [
            'day' => ['type' => 'string', 'description' => 'den ve tvaru YYYY-MM-DD'],
            'time' => ['type' => 'string', 'description' => 'čas ve tvaru HH:MM, 24hodinový'],
        ];
    }
}
