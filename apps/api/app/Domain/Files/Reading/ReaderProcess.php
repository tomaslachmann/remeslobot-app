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

    /** Adresní prostor procesu; halda pandocu má vlastní, nižší mez. */
    private const int MEMORY_BYTES = 4 * 1024 * 1024 * 1024;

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
        $text = self::output(['pandoc', '+RTS', '-M1G', '-RTS', '--sandbox', '--from', $format, '--to', 'gfm', '--wrap=none', $path]);

        return $text === null ? null : preg_replace(['/(?<=\S) {2,}/', '/-{4,}/'], [' ', '---'], $text);
    }

    /**
     * Výstup nástroje; `null`, když soubor nepřečetl nebo se nevešel do mezí.
     *
     * @param  list<string>  $command
     */
    public static function output(array $command): ?string
    {
        $process = new Process([
            'env', '-i', 'PATH=/usr/local/bin:/usr/bin:/bin', 'LANG=C.UTF-8', 'HOME=/nonexistent',
            'prlimit', '--as='.self::MEMORY_BYTES, '--', ...$command,
        ], timeout: self::TIMEOUT);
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
