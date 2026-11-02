<?php

namespace App\Support\Queue;

/**
 * Nastavení workeru jedné fronty z `config/queue.php` (`workers.queues`).
 */
final readonly class WorkerSettings
{
    public function __construct(
        public string $connection,
        public string $queue,
        /** Nejdelší běh jobu v sekundách; job bez vlastního timeoutu dostane tenhle. */
        public int $timeout,
        /** Počet pokusů pro joby bez vlastního `tries` nebo `retryUntil()`. */
        public int $tries,
    ) {}
}
