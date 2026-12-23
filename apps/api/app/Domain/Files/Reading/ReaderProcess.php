<?php

namespace App\Domain\Files\Reading;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Nástroj, který čte cizí (nedůvěryhodný) soubor (#2284): běží ve vlastním procesu s mezí času, paměti a délky výstupu
 * a s prázdným prostředím (`env -i`), takže nevidí klíče aplikace. Argumenty jsou pole, žádný shell.
 */
final class ReaderProcess
{
    /** Nejdelší čtení jednoho souboru (s): po dobu čtení čeká tah řemeslníka. */
    private const int TIMEOUT = 30;

    /** Nejvíc paměti jednoho čtení: u pandocu halda, u ostatních nástrojů adresní prostor. */
    private const int MEMORY_BYTES = 1024 * 1024 * 1024;

    /** Adresní prostor pandocu: běhové prostředí Haskellu si ho rezervuje víc, než kolik paměti smí použít. */
    private const int PANDOC_ADDRESS_SPACE = 4 * self::MEMORY_BYTES;

    /** Víc výstupu se nečte a nástroj se zastaví: do textu pro model se vejde zlomek ({@see FileText::MAX_CHARS}). */
    private const int OUTPUT_BYTES = 2 * 1024 * 1024;

    /** Kód `env` a `prlimit` pro nenalezený program: chybí nástroj v obrazu, ne poškozený soubor. */
    private const int NOT_FOUND = 127;

    /**
     * Dokument z balíku Office (`$format` = vstupní formát pandocu) jako text s tabulkami v Markdownu. `--sandbox`
     * nepustí pandoc k jinému souboru ani na síť. Výplň sloupců se zruší, jinak by jedna dlouhá buňka spotřebovala
     * délku textu mezerami.
     */
    public static function pandoc(string $format, string $path): ?string
    {
        $text = self::output(
            ['pandoc', '+RTS', '-M'.self::MEMORY_BYTES, '-RTS', '--quiet', '--sandbox', '--from', $format, '--to', 'gfm', '--wrap=none', $path],
            self::PANDOC_ADDRESS_SPACE,
        );

        return $text === null ? null : preg_replace(['/(?<=\S) {2,}/', '/-{4,}/'], [' ', '---'], $text);
    }

    /**
     * Výstup nástroje; `null`, když soubor nepřečetl nebo se nevešel do mezí.
     *
     * @param  list<string>  $command
     * @param  int  $addressSpace  mez adresního prostoru v bajtech
     * @param  float  $timeout  nejdelší běh v sekundách
     */
    public static function output(array $command, int $addressSpace = self::MEMORY_BYTES, float $timeout = self::TIMEOUT): ?string
    {
        $process = new Process([
            'env', '-i', 'PATH=/usr/local/bin:/usr/bin:/bin', 'LANG=C.UTF-8', 'HOME=/nonexistent',
            'prlimit', '--as='.$addressSpace, '--', ...$command,
        ], timeout: $timeout);
        $output = '';
        try {
            $process->start();
            foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
                $output .= $chunk;
                if (strlen($output) > self::OUTPUT_BYTES) {
                    $process->stop(0);

                    return $output;
                }
            }
            $process->wait();
        } catch (ProcessTimedOutException) {
            return null;
        }
        if ($process->getExitCode() === self::NOT_FOUND) {
            throw new RuntimeException('Nástroj '.$command[0].' nebo prlimit v prostředí chybí.');
        }

        return $process->isSuccessful() ? $output : null;
    }
}
