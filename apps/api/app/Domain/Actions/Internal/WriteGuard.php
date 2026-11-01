<?php

namespace App\Domain\Actions\Internal;

use Illuminate\Support\Facades\DB;

/**
 * Příznak `app.in_action` pro transakci. RLS povolí zápis do firemních tabulek
 * jen s ním, takže zápis mimo `Actions::run` databáze odmítne (ADR 0035, 0038).
 */
final class WriteGuard
{
    private static int $depth = 0;

    public static function open(): void
    {
        // Hloubka se zvýší až po úspěšném SQL: když `set_config` selže (spadlé
        // spojení), nesmí proces zůstat s hloubkou, která už příznak nikdy nenastaví.
        if (self::$depth === 0) {
            DB::select("select set_config('app.in_action', 'on', true)");
        }

        self::$depth++;
    }

    public static function close(): void
    {
        if (--self::$depth === 0) {
            DB::select("select set_config('app.in_action', '', true)");
        }
    }

    /**
     * Po chybě je transakce zablokovaná a rollback vrátí příznak sám;
     * srovnat se musí jen počítadlo v PHP.
     */
    public static function abandon(): void
    {
        self::$depth = max(0, self::$depth - 1);
    }
}
