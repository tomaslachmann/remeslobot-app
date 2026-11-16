<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Hodiny databáze v testu (#756 A5): `app_clock()` na spojení aplikace zastaví v okamžiku `$at`, jako
 * Carbon zastaví hodiny PHP. Z nich bere čas trigger zpráv místnosti i `RoomTimeline::clock()`.
 * Nastavení platí do konce spojení; ve Feature testech i transakce testu, takže se samo vrátí.
 */
final class DatabaseClock
{
    public static function freeze(CarbonImmutable $at): void
    {
        self::set($at->format('Y-m-d H:i:s.uP'));
    }

    /** Hodiny databáze zase běží. */
    public static function reset(): void
    {
        self::set('');
    }

    private static function set(string $value): void
    {
        DB::connection(Connections::APP)->select("select set_config('app.clock', ?, false)", [$value]);
    }
}
