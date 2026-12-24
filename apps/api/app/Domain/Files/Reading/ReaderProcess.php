<?php

namespace App\Domain\Files\Reading;

use App\Support\Text\Shortened;
use RuntimeException;

/**
 * Nástroj, který čte cizí (nedůvěryhodný) soubor (#2284) nebo píše Word dokumentu (#2287): běží ve vlastním procesu s
 * mezí času, paměti a délky výstupu a s prázdným prostředím (`env -i`), takže nevidí klíče aplikace. Argumenty jsou
 * pole, žádný shell; chybový výstup se zahazuje.
 */
final class ReaderProcess
{
    /** Nejdelší čtení jednoho souboru (s): čeká na něj tah řemeslníka. Stejně času procesoru, ať nástroj neběží dál, když worker zemře. */
    private const int TIMEOUT = 30;

    /** Nejvíc paměti jednoho čtení: u pandocu halda, u ostatních nástrojů adresní prostor. */
    public const int MEMORY_BYTES = 1024 * 1024 * 1024;

    /** Adresní prostor pandocu: běhové prostředí Haskellu si ho rezervuje víc, než kolik paměti smí použít. */
    public const int PANDOC_ADDRESS_SPACE = 4 * self::MEMORY_BYTES;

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

        if ($text === null) {
            return null;
        }
        $squeezed = mb_scrub((string) preg_replace(['/(?<=\S) {2,}/', '/-{4,}/'], [' ', '---'], $text), 'UTF-8');

        // Useknutý výstup, ze kterého po zrušení výplně a čar zbylo málo textu, by vypadal jako celý soubor.
        return strlen($text) > self::OUTPUT_BYTES && Shortened::to($squeezed, FileText::MAX_CHARS) === $squeezed ? null : $squeezed;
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
        $process = proc_open([
            'env', '-i', 'PATH=/usr/local/bin:/usr/bin:/bin', 'LANG=C.UTF-8', 'HOME=/nonexistent',
            'prlimit', '--as='.$addressSpace, '--cpu='.self::TIMEOUT, '--', ...$command,
        ], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('Nástroj '.$command[0].' nejde spustit.');
        }
        try {
            $output = self::bounded($pipes[1], $deadline = microtime(true) + $timeout);
            if ($output === null || strlen($output) > self::OUTPUT_BYTES) {
                return $output;
            }
            // Výstup skončil, proces může ještě chvíli dobíhat.
            while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
                usleep(5_000);
            }
        } finally {
            // Doběhlému procesu signál nic neudělá, zastavený na sebe nenechá čekat.
            proc_terminate($process, 9);
            fclose($pipes[1]);
            proc_close($process);
        }
        if ($status['exitcode'] === self::NOT_FOUND) {
            throw new RuntimeException('Nástroj '.$command[0].' nebo prlimit v prostředí chybí.');
        }

        return ! $status['running'] && $status['exitcode'] === 0 ? $output : null;
    }

    /**
     * Výstup do konce, nebo kousek za {@see self::OUTPUT_BYTES}; `null` po čase `$deadline`. Čte po kusech sám: Symfony
     * Process vybírá rouru, dokud v ní něco je, takže by rychlý nástroj zaplnil paměť workeru dřív, než se mez zkontroluje.
     *
     * @param  resource  $pipe
     */
    private static function bounded(mixed $pipe, float $deadline): ?string
    {
        stream_set_blocking($pipe, false);
        $output = '';
        while (strlen($output) <= self::OUTPUT_BYTES && ! feof($pipe)) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }
            $ready = [$pipe];
            $none = null;
            // Signál workeru čekání přeruší s varováním; smyčka pak čeká dál.
            if (@stream_select($ready, $none, $none, (int) $left, (int) (fmod($left, 1) * 1_000_000)) > 0) {
                $output .= (string) fread($pipe, 65_536);
            }
        }

        return $output;
    }
}
