<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use Closure;
use Illuminate\Support\Facades\Bus;

/**
 * Joby tahu Hlídače (`watcher`), které v testech spustí fronta, se jen zapíšou do {@see self::$deferred}
 * a nespustí (#1093). Testy běží na frontě `sync`: job z podnětu by tam běžel hned uvnitř akce, která
 * ho poslala ({@see WakeCue}), a zabrání podnětů (akce s idempotenčním klíčem `cues:take:{turn_id}`)
 * by jako vnořená akce vždy spadlo na `WriteGuard`. Každý podnět by tak v cizím testu nechal řetěz
 * selhaných tahů až po strop kol a `critical`. V produkci se job na databázové frontě commitne s akcí
 * a vezme ho až worker, mimo ni.
 *
 * `Queue::fake()` joby zapíše a nespustí jako dřív, tahle roura se ho netýká. Test, který tah Hlídače
 * chce, ho pustí sám (`Turns::run`, `RunAssistantTurn::handle`): přímé volání `handle()` jde mimo frontu
 * i mimo rouru.
 */
final class WatcherJobsDeferred
{
    /** @var list<RunAssistantTurn|RecoverAssistantTurn> joby Hlídače, které fronta v testu nespustila */
    public static array $deferred = [];

    public static function install(): void
    {
        self::$deferred = [];
        Bus::pipeThrough([self::class]);
    }

    public function handle(object $job, Closure $next): mixed
    {
        if (($job instanceof RunAssistantTurn || $job instanceof RecoverAssistantTurn) && $job->mode === AssistantMode::Watcher) {
            self::$deferred[] = $job;

            return null;
        }

        return $next($job);
    }
}
