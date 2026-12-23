<?php

namespace App\Domain\Actions;

/**
 * Období mezi dvěma událostmi logu, pro záznamy příkazů i události (#1570): po události `$after` a před událostí `$until`,
 * `null` je bez meze. Porovnávají se ID: záznam příkazu i událost mají uuid7, tedy pořadí podle vzniku i uvnitř jedné
 * sekundy, na kterou se zaokrouhluje `created_at` záznamu (jako {@see InvocationHistory}).
 */
final readonly class InvocationPeriod
{
    public function __construct(public ?string $after = null, public ?string $until = null) {}

    /** Vznikla věc s tímto ID (uuid7) v období? */
    public function covers(string $id): bool
    {
        return ($this->after === null || strcmp($id, $this->after) > 0) && ! $this->endedBefore($id);
    }

    /** Vznikla věc s tímto ID (uuid7) až po konci období? */
    public function endedBefore(string $id): bool
    {
        return $this->until !== null && strcmp($id, $this->until) > 0;
    }
}
