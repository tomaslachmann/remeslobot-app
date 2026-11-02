<?php

namespace Tests\Support;

use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * Samostatný proces aplikace proti testovací databázi: souběžný požadavek, druhá replika
 * scheduleru, worker, který spadne. Skript dostane zavedenou aplikaci v `$app` a argumenty
 * v `$argv[1…]`.
 */
final class AppProcess
{
    /** Proces musí mířit na testovací databázi i přes `DB_*_URL` z lokálního `.env`. */
    private const ENV = [
        'APP_ENV' => 'testing', 'DB_DATABASE' => 'remeslobot_test', 'DB_URL' => '',
        'DB_OWNER_URL' => '', 'DB_RETENTION_URL' => '',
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
        $process = new Process([PHP_BINARY, '-r', self::BOOTSTRAP.$script, ...$args], base_path(), $env + self::ENV);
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
}
