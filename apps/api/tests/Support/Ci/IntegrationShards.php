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
        $parts = $this->parts($tests);
        $total = count($parts);

        $processes = [];
        foreach ($parts as $index => $part) {
            $shard = $index + 1;
            $process = new BoundedProcess(
                [PHP_BINARY, 'vendor/bin/pest', ...$part, '--compact', "--log-junit={$this->report($shard)}"],
                null,
                ['DB_PORT' => (string) $this->ports[$index]],
            );
            // Část trvá minuty a mez jí dává `timeout-minutes` jobu.
            $process->setTimeout(null);
            $process->start(function (string $type, string $output) use ($shard) {
                echo preg_replace('/^(?=.)/m', "[{$shard}] ", $output);
            });
            $processes[$shard] = $process;
        }

        $failed = false;
        // Čte se ze všech částí naráz: při čekání na jednu by log ostatní neukázal a část s plnou
        // rourou by stála.
        while ($processes !== []) {
            foreach ($processes as $shard => $process) {
                if ($process->isRunning()) {
                    continue;
                }
                $code = $process->wait();
                echo "Část {$shard}/{$total} skončila kódem {$code}.\n";
                $failed = $failed || $code !== 0;
                unset($processes[$shard]);
            }
            usleep(100_000);
        }
        if ($failed) {
            return 1;
        }

        return $this->verifyComplete($expected, $total);
    }

    /**
     * Argumenty Pestu pro každou část. Celou sadu dělí `--shard`. Vybrané soubory se rozdají
     * ručně: část, na kterou při `--shard` nevyjde žádný soubor, pustí celý cíl znovu.
     *
     * @param  list<string>|null  $tests
     * @return list<list<string>>
     */
    private function parts(?array $tests): array
    {
        $total = count($this->ports);
        if ($tests === null) {
            return array_map(fn (int $shard) => ['--testsuite=Integration', "--shard={$shard}/{$total}"], range(1, $total));
        }

        return array_chunk($tests, (int) ceil(count($tests) / $total));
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
