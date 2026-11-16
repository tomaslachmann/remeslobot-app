<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use App\Support\Time\DatabaseClock;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Hodiny posunou okamžik při každém čtení o sekundu. */
final class TickingClock
{
    /** Okamžik hodin databáze, které tikají ({@see self::database()}); `null` = netikají. */
    private static ?CarbonImmutable $database = null;

    /** Spojení, na kterém už posluchač tikání je: každý test má nové, posluchač se na jedno přidá jednou. */
    private static ?Connection $listening = null;

    public static function mutable(CarbonImmutable $start): void
    {
        Carbon::setTestNow(self::advance($start));
    }

    public static function immutable(CarbonImmutable $start): void
    {
        CarbonImmutable::setTestNow(self::advance($start));
    }

    /**
     * Hodiny databáze (`app_clock()`, #756 A5) posunou okamžik o sekundu před každým čtením z aplikace;
     * první čtení vrátí `$start` + 1 s. Čas, který si vezme trigger zprávy, se neposouvá.
     */
    public static function database(CarbonImmutable $start): void
    {
        self::$database = $start;
        $connection = DB::connection(Connections::APP);
        if (self::$listening === $connection) {
            return;
        }
        self::$listening = $connection;
        $connection->beforeExecuting(function (string $query): void {
            if (self::$database !== null && str_contains($query, 'app_clock()')) {
                self::$database = self::$database->addSecond();
                DatabaseClock::freeze(self::$database);
            }
        });
    }

    /** @return Closure(): CarbonImmutable */
    private static function advance(CarbonImmutable $start): Closure
    {
        return function () use (&$start) {
            return $start = $start->addSecond();
        };
    }

    public static function reset(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        self::$database = null;
    }
}
