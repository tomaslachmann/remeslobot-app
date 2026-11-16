<?php

namespace App\Support\Time;

use App\Support\Tenancy\Connections;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Zastavené hodiny databáze (#756 A5): `app_clock()` na spojení aplikace vrátí okamžik `$at`, dokud se
 * nepustí. Z `app_clock()` bere čas trigger zpráv místnosti i `RoomTimeline::clock()`, tedy odchozí
 * zprávy a rozhodnutí o návrzích. Simulace času jen v Carbonu by je míjela.
 *
 * Jen pro simulovaný čas: testy a běh evalů (doručení zprávy v jejím čase). Hodiny databáze z `now()`
 * a výchozích hodnot sloupců (třeba `assistant_turns.created_at`) nesleduje. Aplikace v provozu hodiny
 * nezastavuje; kdo smí, hlídá arch test `ModuleBoundariesTest`. Nastavení platí do
 * konce spojení, v transakci, která se vrátí, se vrátí i ono.
 */
final class DatabaseClock
{
    public static function freeze(CarbonInterface $at): void
    {
        self::set($at->format('Y-m-d H:i:s.uP'));
    }

    /** Hodiny databáze zase běží. */
    public static function reset(): void
    {
        self::set('');
    }

    /** Hodiny databáze podle `$at`: zastavené v něm, nebo běžící (`null`). */
    public static function follow(?CarbonInterface $at): void
    {
        $at === null ? self::reset() : self::freeze($at);
    }

    private static function set(string $value): void
    {
        DB::connection(Connections::APP)->select("select set_config('app.clock', ?, false)", [$value]);
    }
}
