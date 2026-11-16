<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;

/**
 * Fronta testů, která joby tahu Hlídače (`watcher`) jen zapíše a nespustí; ostatní joby jdou dál
 * na skutečnou frontu (`sync`). Na databázové frontě se job z podnětu commitne s akcí, která ho
 * poslala ({@see WakeCue}), a vezme ho až worker. Na `sync` by tah myšlení běžel hned uvnitř té
 * akce, s vnořenými akcemi a voláním modelu v testech, které o myšlení nejsou (#1093).
 *
 * Test, který tah Hlídače chce, ho pustí sám (`Turns::run`, `RunAssistantTurn::handle`), nebo si
 * frontu předefinuje vlastním `Queue::fake()`.
 */
final class WatcherJobsQueue extends QueueFake
{
    public static function install(): void
    {
        Queue::swap(new self(app(), [], Queue::getFacadeRoot()));
    }

    /** Vrátí skutečnou frontu: test, který čte joby myšlení přímo z ní (`queue_jobs`). */
    public static function uninstall(): void
    {
        $queue = Queue::getFacadeRoot();
        Queue::swap($queue instanceof self ? $queue->queue : $queue);
    }

    public function shouldFakeJob($job)
    {
        return ($job instanceof RunAssistantTurn || $job instanceof RecoverAssistantTurn) && $job->mode === AssistantMode::Watcher;
    }
}
