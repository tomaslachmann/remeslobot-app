<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Samostatný proces aplikace proti testovací databázi: souběžný požadavek, druhá replika
 * scheduleru, worker, který spadne. Skript dostane zavedenou aplikaci v `$app` a argumenty
 * v `$argv[1…]`. Horní mez běhu má sdílenou s ostatními podprocesy testů ({@see BoundedProcess}).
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

    private const LOAD = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';

        PHP;

    private const BOOT = <<<'PHP'
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        PHP;

    /**
     * `$beforeBoot` běží nad vytvořenou, ještě nezavedenou aplikací v `$app` (háky před startem
     * poskytovatelů, třeba registrace modulu jen pro test).
     *
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    public static function start(string $script, array $args = [], array $env = [], string $beforeBoot = ''): Process
    {
        $database = ['DB_DATABASE' => DB::connection(Connections::APP)->getDatabaseName()];
        $code = self::LOAD.$beforeBoot.self::BOOT.$script;
        $process = new BoundedProcess([PHP_BINARY, '-r', $code, ...$args], base_path(), $env + $database + self::ENV);
        $process->start();

        return $process;
    }

    /**
     * Spustí proces a počká, až skončí; i když ho zabije signál (pak `hasBeenSignaled()`).
     *
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    public static function run(string $script, array $args = [], array $env = [], string $beforeBoot = ''): Process
    {
        $process = self::start($script, $args, $env, $beforeBoot);
        try {
            $process->wait();
        } catch (ProcessSignaledException) {
            // Pád procesu je tu výsledek, který test ověřuje, ne chyba.
        }

        return $process;
    }

    /**
     * Celý výstup procesu: standardní výstup a za ním chybový. Nezachycenou výjimku vypíše PHP
     * v příkazové řádce na standardní výstup, proto zpráva o selhání procesu potřebuje oba.
     */
    public static function output(Process $process): string
    {
        return $process->getOutput().$process->getErrorOutput();
    }

    /**
     * Počká, až `$count` spojení s `application_name` = `$applicationName` (proces si ho nastaví
     * sám) čeká v databázi na zámek. Skončí chybou, když některý proces skončí dřív nebo když
     * do $seconds nečekají všechna. Při null platí jen mez podprocesů. Chyba uvádí, kolik
     * spojení na zámku čekalo naposledy. Při chybě
     * procesy zastaví ({@see self::waitUntil()}). Čte `pg_stat_activity` spojením vlastníka
     * (i v jeho transakci).
     *
     * @param  list<Process>  $processes
     */
    public static function waitUntilBlocked(string $applicationName, int $count, array $processes, ?int $seconds = 10): void
    {
        $waiting = 0;
        self::waitUntil(
            function () use ($applicationName, $count, &$waiting) {
                $waiting = self::sessions($applicationName, "wait_event_type = 'Lock'");

                return $waiting === $count;
            },
            $processes,
            function () use ($applicationName, $count, &$waiting) {
                return "Na zámek čeká {$waiting} z {$count} procesů {$applicationName}";
            },
            $seconds,
        );
    }

    /**
     * Kolik spojení s `application_name` = `$applicationName` právě splňuje podmínku `$where`
     * nad `pg_stat_activity` (čerstvý snímek, spojení vlastníka).
     */
    public static function sessions(string $applicationName, string $where): int
    {
        $owner = DB::connection(Connections::OWNER);
        $owner->statement('select pg_stat_clear_snapshot()');

        return (int) $owner->scalar("select count(*) from pg_stat_activity where application_name = ? and ({$where})", [$applicationName]);
    }

    /**
     * Počká, až `$done` vrátí něco jiného než `null` nebo `false`, a vrátí to. Skončí chybou
     * `$failure`, když některý z `$processes` skončí dřív nebo když se to do `$seconds` nestane.
     * Closure jako `$failure` sestaví text až při chybě, takže může uvést poslední stav.
     * Při null se použije mez běhu podprocesů a aspoň jeden musí být zadaný.
     *
     * Když čekání selže (i výjimkou z `$done`), zastaví před vyhozením chyby všechny `$processes`
     * ({@see self::stop()}). Výjimka by jinak držela odkaz na pole procesů, takže by je nezastavil
     * ani destruktor `Process`, a běžely by dál do dalších testů (#417).
     *
     * @template T
     *
     * @param  callable(): T  $done
     * @param  list<Process>  $processes
     * @param  string|Closure(): string  $failure
     * @return T
     */
    public static function waitUntil(callable $done, array $processes, string|Closure $failure, ?int $seconds = 10): mixed
    {
        if ($seconds === null && $processes === []) {
            throw new InvalidArgumentException('Čekání bez vlastní lhůty potřebuje podproces.');
        }
        $deadline = $seconds === null ? null : microtime(true) + $seconds;

        try {
            while (($result = $done()) === null || $result === false) {
                foreach ($processes as $process) {
                    if (! $process->isRunning()) {
                        throw new RuntimeException(self::failure($failure).': proces skončil. '.self::output($process));
                    }
                    $process->checkTimeout();
                }
                if ($deadline !== null && microtime(true) > $deadline) {
                    throw new RuntimeException(self::failure($failure)." do {$seconds} s.");
                }
                usleep(10_000);
            }
        } catch (Throwable $e) {
            self::stop($processes);

            throw $e;
        }

        return $result;
    }

    /**
     * Zastaví procesy: všechny běžící dostanou SIGTERM najednou a ty, které do `$seconds` neskončí,
     * SIGKILL. Celé zastavení tak trvá nejvýš jednu lhůtu, ne lhůtu na každý proces. Na už
     * skončeném procesu nic nedělá.
     *
     * @param  list<Process>  $processes
     */
    public static function stop(array $processes, float $seconds = 10): void
    {
        foreach ($processes as $process) {
            try {
                $process->signal(SIGTERM);
            } catch (ExceptionInterface) {
                // Proces už neběží: není co zastavit.
            }
        }
        $deadline = microtime(true) + $seconds;
        foreach ($processes as $process) {
            // Počká na zbytek společné lhůty a pak pošle SIGKILL.
            $process->stop(max(0, $deadline - microtime(true)));
        }
    }

    /** @param  string|Closure(): string  $failure */
    private static function failure(string|Closure $failure): string
    {
        return $failure instanceof Closure ? $failure() : $failure;
    }
}
