<?php

use App\Support\Queue\QueueWorkers;

/*
 * Kanál probuzení fronty (#357) je tabulka fronty, `:` a jméno fronty. Postgres jméno kanálu
 * nad 63 bajtů (NAMEDATALEN − 1) v `pg_notify` odmítne, takže selže zápis jobu i transakce,
 * ve které je, a `LISTEN` by ho tiše zkrátil.
 */
it('kanál probuzení každé fronty se vejde do 63 bajtů jména v Postgresu', function () {
    $workers = app(QueueWorkers::class);

    expect($workers->queues())->not->toBeEmpty();
    foreach ($workers->queues() as $queue) {
        expect(strlen($workers->channel($queue)))->toBeLessThanOrEqual(63, "Kanál fronty {$queue} je delší než 63 bajtů.");
    }
});
