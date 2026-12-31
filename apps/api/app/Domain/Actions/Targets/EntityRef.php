<?php

namespace App\Domain\Actions\Targets;

/**
 * Odkaz na entitu firmy, které se úkon týká nebo na které platí dohoda: jméno typu (typ rozsahu dohod, CONTEXT:
 * Rozsah) a ID. Nic dalšího o entitě neříká; co k ní patří, ví modul jejího typu.
 */
final readonly class EntityRef
{
    public string $id;

    public function __construct(public string $type, string $id)
    {
        $this->id = strtolower($id);
    }

    public function is(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }
}
