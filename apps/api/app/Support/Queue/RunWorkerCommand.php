<?php

namespace App\Support\Queue;

use Illuminate\Console\Command;

/**
 * Worker jedné fronty s nastavením z `config/queue.php` (`workers`): `queue:work` se spojením,
 * timeoutem, počtem pokusů a backoffem té fronty. Běží trvale (služba `worker-{fronta}` v docker-compose,
 * v produkci pod supervisorem, #119); po hodině skončí a správce procesů ho pustí znovu,
 * aby se uvolnila paměť. Na SIGTERM dokončí rozpracovaný job a skončí.
 */
final class RunWorkerCommand extends Command
{
    /** Po kolika sekundách worker skončí a nechá se spustit znovu (uvolnění paměti). */
    private const MAX_TIME = 3600;

    protected $signature = 'workers:run
        {queue : fronta z config/queue.php (workers.queues)}
        {--sleep=3 : kolik sekund čekat, když je fronta prázdná}
        {--stop-when-empty : zpracuje, co ve frontě je, a skončí (jen pro testy)}';

    protected $description = 'Pustí worker jedné fronty s jejím timeoutem a počtem pokusů';

    public function handle(QueueWorkers $workers): int
    {
        $worker = $workers->worker((string) $this->argument('queue'));

        return $this->call('queue:work', [
            'connection' => $worker->connection,
            '--queue' => $worker->queue,
            '--timeout' => $worker->timeout,
            '--tries' => $worker->tries,
            '--backoff' => implode(',', $worker->backoff),
            '--sleep' => is_numeric($this->option('sleep')) ? max(0, (int) $this->option('sleep')) : 3,
            '--max-time' => self::MAX_TIME,
            '--stop-when-empty' => $this->option('stop-when-empty') === true,
        ]);
    }
}
