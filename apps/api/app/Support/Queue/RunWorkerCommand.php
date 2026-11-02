<?php

namespace App\Support\Queue;

use Illuminate\Console\Command;

/**
 * Worker jedné fronty s nastavením z `config/queue.php` (`workers`): `queue:work` se spojením,
 * timeoutem a počtem pokusů té fronty. Běží trvale (služba `worker-{fronta}` v docker-compose,
 * v produkci pod supervisorem, #119); po hodině skončí a správce procesů ho pustí znovu,
 * aby se uvolnila paměť. Na SIGTERM dokončí rozpracovaný job a skončí.
 */
final class RunWorkerCommand extends Command
{
    /** Po kolika sekundách worker skončí a nechá se spustit znovu (uvolnění paměti). */
    private const MAX_TIME = 3600;

    protected $signature = 'workers:run
        {queue : fronta z config/queue.php (workers.queues)}
        {--stop-when-empty : zpracuje, co ve frontě je, a skončí}';

    protected $description = 'Pustí worker jedné fronty s jejím timeoutem a počtem pokusů';

    public function handle(QueueWorkers $workers): int
    {
        $worker = $workers->worker((string) $this->argument('queue'));

        return $this->call('queue:work', [
            'connection' => $worker->connection,
            '--queue' => $worker->queue,
            '--timeout' => $worker->timeout,
            '--tries' => $worker->tries,
            '--max-time' => self::MAX_TIME,
            '--stop-when-empty' => $this->option('stop-when-empty') === true,
        ]);
    }
}
