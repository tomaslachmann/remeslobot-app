<?php

namespace App\Support\Time;

use App\Support\Tenancy\Connections;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Zastavené hodiny databáze (#756 A5): `app_clock()` na spojení aplikace vrátí okamžik `$at`, dokud se
 * nepustí. Z `app_clock()` bere čas trigger zpráv místnosti i `RoomTimeline::clock()`, tedy odchozí
 * zprávy a rozhodnutí o návrzích. Simulace času jen v Carbonu by je míjela.
 *
 * Jen pro simulovaný čas: testy a běh evalů (doručení zprávy v jejím čase). Hodiny databáze z `now()`
 * a výchozích hodnot sloupců (třeba `assistant_turns.created_at`) nesleduje. V provozu hodiny zastavit
 * nejde: zastavené `created_at` by rozbilo pořadí místnosti. Kdo smí, hlídá navíc arch test
 * `ModuleBoundariesTest`. Nastavení platí na celé sezení spojení (ne jen transakci), protože doručení
 * v evalu projde víc transakcí; v transakci, která se vrátí, se vrátí i ono.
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

    /**
     * Pustí `$work` s hodinami databáze zastavenými v `$at` (`null` = beze změny) a pak vrátí přesně
     * předchozí stav: zastavené v témž okamžiku, nebo běžící.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    public static function during(?CarbonInterface $at, Closure $work): mixed
    {
        if ($at === null) {
            return $work();
        }
        $previous = DB::connection(Connections::APP)->scalar("select coalesce(current_setting('app.clock', true), '')");
        self::freeze($at);

        try {
            return $work();
        } finally {
            self::set(is_string($previous) ? $previous : '');
        }
    }

    private static function set(string $value): void
    {
        if (app()->isProduction()) {
            throw new LogicException('Hodiny databáze v provozu zastavit nejde.');
        }
        DB::connection(Connections::APP)->select("select set_config('app.clock', ?, false)", [$value]);
    }
}
