<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * Samostatný proces aplikace proti testovací databázi: souběžný požadavek, druhá replika
 * scheduleru, worker, který spadne. Skript dostane zavedenou aplikaci v `$app` a argumenty
 * v `$argv[1…]`.
 */
final class AppProcess
{
    /**
     * Proces musí mířit na testovací databázi i přes `DB_*_URL` z lokálního `.env`; na tutéž
     * jako test, i když má při `pest --parallel` každý proces vlastní.
     */
    private const ENV = [
        'APP_ENV' => 'testing', 'DB_URL' => '', 'DB_OWNER_URL' => '', 'DB_RETENTION_URL' => '',
    ];

    private const BOOTSTRAP = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        PHP;

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    public static function start(string $script, array $args = [], array $env = []): Process
    {
        $database = ['DB_DATABASE' => DB::connection(Connections::APP)->getDatabaseName()];
        $process = new Process([PHP_BINARY, '-r', self::BOOTSTRAP.$script, ...$args], base_path(), $env + $database + self::ENV);
        $process->start();

        return $process;
    }

    /**
     * Spustí proces a počká, až skončí; i když ho zabije signál (pak `hasBeenSignaled()`).
     *
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    public static function run(string $script, array $args = [], array $env = []): Process
    {
        $process = self::start($script, $args, $env);
        try {
            $process->wait();
        } catch (ProcessSignaledException) {
            // Pád procesu je tu výsledek, který test ověřuje, ne chyba.
        }

        return $process;
    }

    /**
     * Počká, až `$count` spojení s `application_name` = `$applicationName` (proces si ho nastaví
     * sám) čeká v databázi na zámek. Skončí chybou, když některý proces skončí dřív nebo když
     * do 10 s nečekají všechna. Čte `pg_stat_activity` spojením vlastníka (i v jeho transakci).
     *
     * @param  list<Process>  $processes
     */
    public static function waitUntilBlocked(string $applicationName, int $count, array $processes): void
    {
        $owner = DB::connection(Connections::OWNER);
        $deadline = microtime(true) + 10;

        do {
            $owner->statement('select pg_stat_clear_snapshot()');
            $blocked = (int) $owner->scalar(
                "select count(*) from pg_stat_activity where application_name = ? and wait_event_type = 'Lock'",
                [$applicationName],
            );
            if ($blocked === $count) {
                return;
            }
            foreach ($processes as $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException('Souběžný proces skončil před zámkem: '.$process->getOutput().$process->getErrorOutput());
                }
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException("Na zámek čeká {$blocked} z {$count} procesů {$applicationName}.");
    }
}
