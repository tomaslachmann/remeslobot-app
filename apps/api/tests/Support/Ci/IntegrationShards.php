<?php

namespace Tests\Support\Ci;

use RuntimeException;
use Tests\Support\BoundedProcess;

/**
 * Pustí testy Integration ve více částech současně, každou proti vlastnímu serveru Postgresu
 * (#834). Vlastní server je nutný: konzumenti událostí čtou pod `pg_snapshot_xmin`, který je
 * společný celému serveru, takže uvnitř jedné části běží testy pořád sériově jako dřív.
 */
final readonly class IntegrationShards
{
    /** @param  list<int>  $ports  port Postgresu každé části */
    public function __construct(private array $ports, private string $reports) {}

    /**
     * @param  list<string>|null  $tests  null znamená celou sadu
     * @return int návratový kód běhu
     */
    public function run(?array $tests): int
    {
        if ($tests === []) {
            echo "Změna se testů Integration netýká, žádný se nepouští.\n";

            return 0;
        }
        $target = $tests ?? ['--testsuite=Integration'];
        $expected = $this->listed($target);
        $total = count($this->ports);

        $processes = [];
        foreach ($this->ports as $index => $port) {
            $shard = $index + 1;
            $process = new BoundedProcess(
                [PHP_BINARY, 'vendor/bin/pest', ...$target, "--shard={$shard}/{$total}", '--compact', "--log-junit={$this->report($shard)}"],
                null,
                ['DB_PORT' => (string) $port],
            );
            // Část trvá minuty a mez jí dává `timeout-minutes` jobu.
            $process->setTimeout(null);
            $process->start(function (string $type, string $output) use ($shard) {
                echo preg_replace('/^(?=.)/m', "[{$shard}] ", $output);
            });
            $processes[$shard] = $process;
        }

        $failed = false;
        foreach ($processes as $shard => $process) {
            $code = $process->wait();
            echo "Část {$shard}/{$total} skončila kódem {$code}.\n";
            $failed = $failed || $code !== 0;
        }
        if ($failed) {
            return 1;
        }

        return $this->verifyComplete($expected, $total);
    }

    private function report(int $shard): string
    {
        return "{$this->reports}/integration-{$shard}.xml";
    }

    /**
     * Kolik testů cíl obsahuje; části ho musí pokrýt celý.
     *
     * @param  list<string>  $target
     */
    private function listed(array $target): int
    {
        $process = new BoundedProcess([PHP_BINARY, 'vendor/bin/pest', ...$target, '--list-tests']);
        $process->mustRun();

        return preg_match_all('/^ - /m', (string) preg_replace('/\e\[[0-9;]*m/', '', $process->getOutput()));
    }

    private function verifyComplete(int $expected, int $total): int
    {
        $ran = JunitReport::read(array_map($this->report(...), range(1, $total)))->count();
        if ($expected === 0 || $ran !== $expected) {
            throw new RuntimeException("Části pustily {$ran} testů, cíl jich má {$expected}: test se ztratil nebo běžel dvakrát.");
        }
        echo "Části pustily všech {$ran} testů cíle.\n";

        return 0;
    }
}
