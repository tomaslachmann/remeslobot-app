<?php

namespace App\Support\Memo;

use Closure;

/**
 * Hodnoty, které se spočítají jednou za ohraničený běh (třeba jeden výpis karet) a pak se vezmou z paměti:
 * firma, hodiny databáze a z nich odvozený čas pro všechny položky výpisu najednou, se stejným „teď“.
 * Mimo {@see self::run()} se nic nepamatuje a každé volání počítá znovu, takže hodnota nepřežije běh, ve
 * kterém vznikla (žádný stav mezi požadavky ani joby workeru).
 */
final class ScopedMemo
{
    /** @var array<string, mixed>|null zapamatované hodnoty běhu; `null` = žádný běh */
    private static ?array $values = null;

    /**
     * Spustí `$work` jako jeden běh. Vnořený běh sdílí paměť vnějšího, i co spočítá on, zůstane vnějšímu;
     * paměť uklidí jen běh, který ji založil (i když spadne).
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    public static function run(Closure $work): mixed
    {
        $owner = self::$values === null;
        self::$values ??= [];

        try {
            return $work();
        } finally {
            if ($owner) {
                self::$values = null;
            }
        }
    }

    /**
     * Hodnota pod klíčem `$key` z běhu, nebo ji spočítá `$compute` (v běhu si ji zapamatuje).
     *
     * @template T
     *
     * @param  Closure(): T  $compute
     * @return T
     *
     * @param-immediately-invoked-callable $compute
     */
    public static function remember(string $key, Closure $compute): mixed
    {
        if (self::$values === null) {
            return $compute();
        }
        if (! array_key_exists($key, self::$values)) {
            self::$values[$key] = $compute();
        }

        /** @var T */
        return self::$values[$key];
    }
}
