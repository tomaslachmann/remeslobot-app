<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use Closure;
use Illuminate\Support\Facades\Bus;

/**
 * Joby tahu Hlídače (`watcher`), které v testech spustí fronta, nic neudělají. Na databázové frontě
 * se job z podnětu commitne s akcí, která ho poslala ({@see WakeCue}), a vezme ho až worker. Na `sync`
 * by tah myšlení běžel hned uvnitř té akce, s vnořenými akcemi a voláním modelu v testech, které
 * o myšlení nejsou (#1093). `Queue::fake()` joby dál zapíše a nespustí jako dřív.
 *
 * Test, který tah Hlídače chce, ho pustí sám (`Turns::run`, `RunAssistantTurn::handle`): přímé
 * volání `handle()` jde mimo frontu i mimo tuhle rouru.
 */
final class WatcherJobsDeferred
{
    public static function install(): void
    {
        Bus::pipeThrough([self::class]);
    }

    public function handle(object $job, Closure $next): mixed
    {
        $watcher = ($job instanceof RunAssistantTurn || $job instanceof RecoverAssistantTurn) && $job->mode === AssistantMode::Watcher;

        return $watcher ? null : $next($job);
    }
}
