<?php

namespace App\Support\Queue;

use App\Support\Database\Wakeup;
use Illuminate\Console\Command;
use Illuminate\Queue\Events\WorkerIdle;
use Illuminate\Support\Facades\Event;

/**
 * Worker jedné fronty s nastavením z `config/queue.php` (`workers`): `queue:work` se spojením,
 * timeoutem, počtem pokusů a backoffem té fronty. Běží trvale (služba `worker-{fronta}` v docker-compose,
 * v produkci pod supervisorem, #119); po hodině skončí a správce procesů ho pustí znovu,
 * aby se uvolnila paměť. Na SIGTERM dokončí rozpracovaný job a skončí.
 *
 * Na prázdné frontě nespí pevně: čeká, až ho zařazení jobu do jeho fronty probudí
 * ({@see Wakeup}), nejvýš `--sleep` sekund (#357).
 */
final class RunWorkerCommand extends Command
{
    /** Po kolika sekundách worker skončí a nechá se spustit znovu (uvolnění paměti). */
    private const MAX_TIME = 3600;

    protected $signature = 'workers:run
        {queue : fronta z config/queue.php (workers.queues)}
        {--sleep=3 : nejdéle kolik sekund čekat na probuzení, když je fronta prázdná}
        {--stop-when-empty : zpracuje, co ve frontě je, a skončí (jen pro testy)}';

    protected $description = 'Pustí worker jedné fronty s jejím timeoutem a počtem pokusů';

    public function handle(QueueWorkers $workers): int
    {
        $worker = $workers->worker((string) $this->argument('queue'));
        $sleep = is_numeric($this->option('sleep')) ? max(0, (int) $this->option('sleep')) : 3;
        $stopWhenEmpty = $this->option('stop-when-empty') === true;

        if (! $stopWhenEmpty) {
            // Laravel prázdnou frontu ohlásí (WorkerIdle) a pak by spal; čekání převezme probuzení.
            $channel = $workers->channel($worker->queue);
            Event::listen(WorkerIdle::class, fn () => Wakeup::wait($channel, $sleep));
        }

        return $this->call('queue:work', [
            'connection' => $worker->connection,
            '--queue' => $worker->queue,
            '--timeout' => $worker->timeout,
            '--tries' => $worker->tries,
            '--backoff' => implode(',', $worker->backoff),
            '--sleep' => $stopWhenEmpty ? $sleep : 0,
            '--max-time' => self::MAX_TIME,
            '--stop-when-empty' => $stopWhenEmpty,
        ]);
    }
}
