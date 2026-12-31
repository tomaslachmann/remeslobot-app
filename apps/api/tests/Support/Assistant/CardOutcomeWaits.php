<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\InvocationTrail;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\EventLogWait;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\EventWait;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Events\EventConsumers;
use Closure;

/**
 * Čekání nástroje odpovědi větou na výsledek karty (#1821) v testech: worker konzumentů tu neběží, takže „probuzení“
 * zápisem do logu zastoupí jedno kolo konzumentů ({@see self::worker()}). {@see self::stalled()} je worker, který do
 * stropu nic nestihne, {@see self::real()} skutečné čekání. Napřed {@see self::install()} (před prvním tahem testu:
 * nástroje drží čekání z konstruktoru), pak se chování přepíná bez nové vazby.
 */
final class CardOutcomeWaits
{
    /** Kolikrát nástroj čekal od posledního přepnutí. */
    public static int $waits = 0;

    /** @var (Closure(float): bool)|null */
    private static ?Closure $wait = null;

    /** Naváže zástupce čekání a pustí worker ({@see self::worker()}). */
    public static function install(): void
    {
        app()->instance(EventWait::class, new class implements EventWait
        {
            public function wait(float $seconds): bool
            {
                CardOutcomeWaits::$waits++;

                return CardOutcomeWaits::waitFor($seconds);
            }
        });
        // Nástroje drží čekání z konstruktoru a registr nástrojů vzniká už při startu aplikace: postaví se znovu.
        app()->forgetInstance(TurnTools::class);
        self::worker();
    }

    /**
     * Během čekání doběhnou konzumenti, dokud mají co zpracovat, jako by běžel worker: výsledek karty potřebuje víc kol a
     * strop čekání běží ve skutečném čase, takže by na pomalém stroji po jednom kole vypršel. `$meanwhile` se pustí před
     * prvním kolem (třeba ťuknutí na jinou kartu během čekání).
     */
    public static function worker(?Closure $meanwhile = null): void
    {
        self::switch(function () use (&$meanwhile): bool {
            if ($meanwhile !== null) {
                [$run, $meanwhile] = [$meanwhile, null];
                $run();
            }

            $processed = 0;
            while (($round = app(EventConsumers::class)->run()) > 0) {
                $processed += $round;
            }

            return $processed > 0;
        });
    }

    /** Worker do stropu nic nestihne: čekání skončí bez výsledku. */
    public static function stalled(): void
    {
        self::switch(fn (): bool => false);
    }

    /**
     * Výsledek dorazí až se stropem: první čekání (začátek poslechu) nic nepřinese, ve druhém doběhnou konzumenti, ale
     * skončí jako na stropu (bez probuzení).
     */
    public static function tooLate(): void
    {
        self::switch(function (): bool {
            if (self::$waits > 1) {
                while (app(EventConsumers::class)->run() > 0);
            }

            return false;
        });
    }

    /** Skutečné čekání na zápis do logu událostí; worker neběží, takže až na strop. */
    public static function real(): void
    {
        self::switch(fn (float $seconds): bool => (new EventLogWait)->wait($seconds));
    }

    /** @internal zástupce čekání z {@see self::install()} */
    public static function waitFor(float $seconds): bool
    {
        if (self::$wait === null) {
            return false;
        }
        // V provozu kartu provádí jiný proces. Tady ji provádí proces tahu, takže co během čekání provedl, se ze stopy
        // příkazů zase odebere: volání nástroje to za vlastní akce nemá (#2373).
        $trail = app(InvocationTrail::class);
        $mark = $trail->mark();

        try {
            return (self::$wait)($seconds);
        } finally {
            (fn () => array_splice($this->ids, max(0, $mark - $this->dropped)))->call($trail);
        }
    }

    /** @param  Closure(float): bool  $wait */
    private static function switch(Closure $wait): void
    {
        self::$waits = 0;
        self::$wait = $wait;
    }
}
