<?php

namespace App\Domain\Quotes\Discount\Targets;

use App\Domain\Quotes\Content\QuoteLine;

/**
 * Na co sleva platí (celá nabídka, jedna položka): modul v {@see Targets}. Cíl říká jen, kterých položek se sleva týká
 * a jak se její řádek jmenuje; řádek slevy stojí hned za poslední z nich.
 */
interface DiscountTarget
{
    /** Jméno cíle v uložené slevě (`target`). */
    public static function key(): string;

    /**
     * Cíl z uložené slevy; `null`, když ho z ní nejde přečíst.
     *
     * @param  array<string, mixed>  $stored
     */
    public static function from(array $stored): ?self;

    /**
     * Co si cíl v uložené slevě drží vedle {@see self::key()}.
     *
     * @return array<string, int>
     */
    public function data(): array;

    /** Klíč řádku položky, na kterou sleva je; `null`, když je ze všech položek. */
    public function itemKey(): ?int;

    /**
     * Pořadí položek (od 0), na které sleva platí; prázdné, když cíl v nabídce není.
     *
     * @param  list<QuoteLine>  $items
     * @return list<int>
     */
    public function scope(array $items): array;

    /**
     * Název řádku slevy z jejího pojmenování: „Sleva 10 %“, „Sleva 10 % – Obklad“ (název položky, jak je teď v `$items`).
     *
     * @param  list<QuoteLine>  $items
     */
    public function title(string $discount, array $items): string;

    /**
     * Za slevou ve větě pro Báru: nic, nebo „ na položku „Obklad““ (název položky v `$items`).
     *
     * @param  list<QuoteLine>  $items
     */
    public function spoken(array $items): string;
}
