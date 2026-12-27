<?php

namespace App\Domain\Quotes\Discount\Targets;

use App\Domain\Actions\Rejection;
use App\Domain\Quotes\Content\QuoteLine;

/**
 * Na co sleva platí (celá nabídka, jedna položka): modul v {@see Targets}. Cíl říká jen, kterých položek se sleva týká
 * a jak se její řádek jmenuje; řádek slevy stojí hned za poslední z nich.
 */
interface DiscountTarget
{
    /** Kód odmítnutí: cíl v nabídce nejde určit jednoznačně. */
    public const string AMBIGUOUS = 'discount_target_ambiguous';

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
     * @return array<string, string>
     */
    public function data(): array;

    /**
     * Pořadí položek (od 0), na které sleva platí; prázdné, když cíl v nabídce není.
     *
     * @param  list<QuoteLine>  $items
     * @return list<int>
     *
     * @throws Rejection {@see self::AMBIGUOUS}
     */
    public function scope(array $items): array;

    /** Název řádku slevy z jejího pojmenování: „Sleva 10 %“, „Sleva 10 % – Obklad“. */
    public function title(string $discount): string;

    /** Za slevou ve větě pro Báru: nic, nebo „ na položku „Obklad““. */
    public function spoken(): string;

    /**
     * Týž cíl po úpravě, která položky jen přepsala a jejich pořadí nechala (karta): názvy před ní a po ní.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    public function following(array $before, array $after): self;
}
