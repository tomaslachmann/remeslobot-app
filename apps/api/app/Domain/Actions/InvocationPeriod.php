<?php

namespace App\Domain\Actions;

/**
 * Období mezi dvěma událostmi logu, pro záznamy příkazů i události (#1570): po události `$after` a před událostí `$until`,
 * `null` je bez meze. Porovnávají se ID: záznam příkazu i událost mají uuid7, tedy pořadí podle vzniku i uvnitř jedné
 * sekundy, na kterou se zaokrouhluje `created_at` záznamu (jako {@see InvocationHistory}). Stejně se poznají i soubory (#1569).
 */
final readonly class InvocationPeriod
{
    public function __construct(public ?string $after = null, public ?string $until = null) {}

    /**
     * Totéž co {@see self::covers()} jako podmínka dotazu na řádky, jejichž `$id` (sloupec nebo výraz SQL) je uuid7.
     *
     * @param  literal-string  $id
     * @return array{literal-string, list<string|null>} SQL a jeho hodnoty
     */
    public function condition(string $id = 'id'): array
    {
        return [
            "(cast(? as uuid) is null or {$id} > cast(? as uuid)) and (cast(? as uuid) is null or {$id} < cast(? as uuid))",
            [$this->after, $this->after, $this->until, $this->until],
        ];
    }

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
