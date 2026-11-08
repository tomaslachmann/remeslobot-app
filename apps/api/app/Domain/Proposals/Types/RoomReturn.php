<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Actions\Action;

/** Co se stane s otevřeným návrhem, když se vrátí přiřazení místnosti: říká modul druhu nebo obsahu (#692). */
final readonly class RoomReturn
{
    private function __construct(public bool $closes, public ?Action $then = null) {}

    public static function keep(): self
    {
        return new self(false);
    }

    /** @param Action|null $then co musí po zavření ještě proběhnout, ať nic nezůstane viset */
    public static function close(?Action $then = null): self
    {
        return new self(true, $then);
    }
}
