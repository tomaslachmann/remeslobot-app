<?php

use App\Support\Tenancy\Connections;

/*
 * Workery aplikace (#118): každá fronta má vlastní proces `php artisan workers:run {fronta}`
 * (služba `worker-{fronta}` v docker-compose), aby dlouhý tah parťáka nezdržel Hlídač ani push.
 * `timeout` je nejdelší běh jobu ve frontě v sekundách (job bez vlastního timeoutu dostane
 * tenhle); `tries` platí jen pro joby bez vlastního `tries` nebo `retryUntil()`; `backoff`
 * (sekundy před 1., 2., 3.… opakováním po výjimce) pro joby bez vlastního `backoff`, aby se
 * selhání, které stojí peníze (volání modelu), neopakovalo hned dokola.
 */
$workers = [
    // Tah parťáka (#29): několik volání modelu a nástrojů. 180 s čeká na potvrzení zakladatelem.
    'assistant' => ['timeout' => 180, 'tries' => 3, 'backoff' => [15, 60, 180]],
    // Hlídač (#39).
    'watcher' => ['timeout' => 120, 'tries' => 3, 'backoff' => [10, 60, 300]],
    // Ostatní: push, odchozí zprávy, úklid.
    'default' => ['timeout' => 60, 'tries' => 3, 'backoff' => [10, 60, 300]],
];

// Skládání velkého archivu má vlastní limit. Pád tahu parťáka tak dál čeká jen na původní retry_after.
$exports = ['connection' => 'database_exports', 'timeout' => 900, 'tries' => 3, 'backoff' => [30, 120]];

/*
 * Rezerva mezi nejdelším timeoutem a `retry_after`: worker zamrzlý job ukončí dřív, než ho
 * fronta pustí znovu, takže dvě kopie téhož jobu nikdy neběží vedle sebe (dokumentace
 * Laravelu: timeout aspoň o několik sekund kratší než retry_after).
 */
$reserve = 30;

$database = [
    'driver' => 'database',
    // Ne `jobs`: tak se jmenuje tabulka zakázek (CONTEXT: Zakázka, kód Job).
    'table' => env('DB_QUEUE_TABLE', 'queue_jobs'),
    'queue' => env('DB_QUEUE', 'default'),
    // Odvozené z workerů výš; job, který vlastním timeoutem přesáhne, odmítne test (QueueWorkers).
    // Po pádu workeru se rozpracovaný job spustí znovu až po této době.
    'retry_after' => max(array_column($workers, 'timeout')) + $reserve,
    'after_commit' => false,
    'connection' => env('DB_QUEUE_CONNECTION'),
];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        // Probouzení workerů (#357) počítá s výchozím spojením a tabulkou `queue_jobs`: `Wakeup`
        // poslouchá na výchozím spojení a trigger `notify_insert` visí jen na `queue_jobs`.
        // Jiné DB_QUEUE_CONNECTION nebo DB_QUEUE_TABLE probouzení tiše vypne a zbude polling.
        'database' => $database,

        // Stejná tabulka i databázová transakce jako StartExport, delší rezervace jen pro worker exportů.
        'database_exports' => [
            ...$database,
            'queue' => 'exports',
            'retry_after' => $exports['timeout'] + $reserve,
        ],

        // Tatáž tabulka a workery, jen se zařazuje spojením logu: job přežije rollback volajícího
        // (dopsání útraty, `RecoverCompanySpend`). Zpracovává ho worker spojení `database`.
        'database_log' => [
            ...$database,
            'connection' => Connections::LOG,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    // Spojení, které workery obsluhují, a jejich fronty (viz začátek souboru).
    'workers' => [
        'connection' => 'database',
        'reserve' => $reserve,
        'queues' => [...$workers, 'exports' => $exports],
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
