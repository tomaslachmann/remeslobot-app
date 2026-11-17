<?php

namespace App\Domain\Crystallization\Values\Clear;

use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\ValueKind;

/** `{ kind: 'clear' }` ve `changes`: slot se vyprázdní. Odlišuje „smazáno“ od „beze změny“. */
final readonly class ClearValue implements ValueKind
{
    public const string NAME = 'clear';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return [];
    }

    public function valid(array $data): bool
    {
        return true;
    }

    public function value(array $data): ?SlotValue
    {
        return null;
    }

    public function fitsEverySlot(): bool
    {
        return true;
    }

    public function reference(array $data): ?Reference
    {
        return null;
    }

    public function rowName(array $data): ?string
    {
        return null;
    }
}
