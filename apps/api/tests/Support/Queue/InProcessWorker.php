<?php

namespace Tests\Support\Queue;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\Worker;

/**
 * Worker Laravelu pro test, který pouští `workers:run` uvnitř procesu testů (#372). Limit paměti
 * workeru (`--memory`) hlídá paměť celého procesu, jenže proces paralelního Pestu má po předchozích
 * testech zabranou paměť, se kterou worker nemá nic společného: nad limitem by worker skončil po
 * prvním jobu kódem 12 místo na prázdné frontě. Tenhle worker proto počítá jen paměť, kterou proces
 * zabral od chvíle, kdy worker vznikl, jako by běžel ve vlastním procesu jako v docker-compose.
 * Jinak je to worker aplikace beze změny.
 */
final class InProcessWorker extends Worker
{
    /** Paměť procesu v MB, když worker vznikl. */
    private readonly float $baseline;

    /** Vymění worker, kterým `queue:work` zpracovává joby; volat těsně před spuštěním workeru. */
    public static function swap(Application $app): void
    {
        $app->instance('queue.worker', new self(
            $app->make('queue'), $app->make('events'), $app->make(ExceptionHandler::class), $app->isDownForMaintenance(...),
        ));
    }

    public function __construct(QueueManager $manager, Dispatcher $events, ExceptionHandler $exceptions, callable $isDownForMaintenance)
    {
        parent::__construct($manager, $events, $exceptions, $isDownForMaintenance);
        $this->baseline = parent::currentMemoryUsage();
    }

    protected function currentMemoryUsage(): float
    {
        return parent::currentMemoryUsage() - $this->baseline;
    }
}
