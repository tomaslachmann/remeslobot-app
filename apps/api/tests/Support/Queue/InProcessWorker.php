<?php

namespace Tests\Support\Queue;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\Worker;
use LogicException;
use Override;

/**
 * Worker Laravelu pro test, který pouští `workers:run` uvnitř procesu testů (#372). Limit paměti
 * workeru (`--memory`) hlídá paměť celého procesu, jenže proces paralelního Pestu má po předchozích
 * testech zabranou paměť, se kterou worker nemá nic společného: nad limitem by worker skončil po
 * prvním jobu kódem 12 místo na prázdné frontě. Tenhle worker proto počítá jen paměť, kterou proces
 * zabral od chvíle, kdy worker vznikl, jako by běžel ve vlastním procesu jako v docker-compose.
 * Všechno ostatní přebírá z workeru, kterého aplikace vyrobí (správce front, události, obsluhu výjimek,
 * údržbu i úklid scoped instancí mezi joby), takže mezi joby se chová jako produkční worker.
 */
final class InProcessWorker extends Worker
{
    /** Paměť procesu v MB, když worker vznikl. */
    private readonly float $baseline;

    /** Vymění worker, kterým `queue:work` zpracovává joby; volat před spuštěním workeru. */
    public static function swap(Application $app): void
    {
        $app->extend('queue.worker', fn (Worker $worker): self => new self(
            $worker->manager instanceof QueueManager ? $worker->manager : throw new LogicException('Worker aplikace nemá QueueManager.'),
            $worker->events,
            $worker->exceptions,
            $worker->isDownForMaintenance,
            $worker->resetScope,
        ));
    }

    public function __construct(
        QueueManager $manager,
        Dispatcher $events,
        ExceptionHandler $exceptions,
        callable $isDownForMaintenance,
        ?callable $resetScope,
    ) {
        parent::__construct($manager, $events, $exceptions, $isDownForMaintenance, $resetScope);
        $this->baseline = parent::currentMemoryUsage();
    }

    #[Override]
    protected function currentMemoryUsage(): float
    {
        return parent::currentMemoryUsage() - $this->baseline;
    }
}
