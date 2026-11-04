<?php

namespace App\Domain\Crystallization\Values\Unit;

use App\Domain\Crystallization\Values\StructuredValue;

/**
 * Jednotka množství. Běžné metry se nepoužívají, délky jsou v metrech (ADR 0042).
 *
 * TODO(#123): hodnota bude enum z pevného seznamu jednotek, který určí #123; zatím text.
 */
final readonly class UnitValue extends StructuredValue
{
    public const string NAME = 'unit';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return ['value' => ['type' => 'string']];
    }

    protected function nonEmpty(): array
    {
        return ['value'];
    }
}
