<?php

namespace App\Support\Queue;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use LogicException;

/**
 * Fronty, které obsluhují workery (`config/queue.php`, `workers`), a pravidlo, které je drží
 * pohromadě: každý job doběhne nebo ho worker ukončí aspoň o rezervu dřív, než ho fronta po
 * `retry_after` pustí znovu. Jinak by vedle běžícího jobu (třeba tahu parťáka) naběhla jeho
 * druhá kopie a model by se zavolal dvakrát.
 */
final class QueueWorkers
{
    /** @return list<string> */
    public function queues(): array
    {
        return array_keys($this->definitions());
    }

    public function worker(string $queue): WorkerSettings
    {
        $definition = $this->definitions()[$queue]
            ?? throw new InvalidArgumentException("Fronta {$queue} nemá worker; známé fronty: ".implode(', ', $this->queues()).'.');

        $settings = new WorkerSettings(
            $this->connection($queue), $queue, (int) $definition['timeout'], (int) $definition['tries'], array_map(intval(...), $definition['backoff']),
        );
        $this->assertFits($settings->timeout, "Worker fronty {$queue}", $queue);

        return $settings;
    }

    /**
     * Odmítne timeout, který se s rezervou nevejde do `retry_after` spojení workerů.
     *
     * @param  string  $subject  kdo timeout má (pro chybovou hlášku)
     */
    public function assertFits(int $timeout, string $subject, ?string $queue = null): void
    {
        $retryAfter = $this->retryAfter($queue);
        $reserve = Config::integer('queue.workers.reserve');

        if ($timeout + $reserve > $retryAfter) {
            throw new LogicException("{$subject} má timeout {$timeout} s, ale fronta ho po retry_after {$retryAfter} s pustí znovu; "
                ."timeout musí být aspoň o {$reserve} s kratší.");
        }
    }

    /**
     * Kanál, kterým databáze po commitu zařazení jobu probudí worker fronty `$queue` (#357,
     * trigger `notify_insert` nad tabulkou fronty). Trigger má jen `queue_jobs`, jiná tabulka
     * fronty probouzení vypne (viz `config/queue.php`). Postgres jméno kanálu delší než 63 bajtů
     * odmítne, a s ním zápis jobu; hlídá to `QueueChannelsTest`.
     */
    public function channel(string $queue): string
    {
        return Config::string('queue.connections.'.$this->connection($queue).'.table').':'.$queue;
    }

    public function retryAfter(?string $queue = null): int
    {
        return Config::integer('queue.connections.'.$this->connection($queue).'.retry_after');
    }

    private function connection(?string $queue): string
    {
        $default = Config::string('queue.workers.connection');

        return $queue === null ? $default : ($this->definitions()[$queue]['connection'] ?? $default);
    }

    /** @return array<string, array{connection?: string, timeout: int, tries: int, backoff: list<int>}> */
    private function definitions(): array
    {
        /** @var array<string, array{connection?: string, timeout: int, tries: int, backoff: list<int>}> */
        return Config::array('queue.workers.queues');
    }
}
