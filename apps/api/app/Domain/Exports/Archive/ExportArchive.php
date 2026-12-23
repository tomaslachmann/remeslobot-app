<?php

namespace App\Domain\Exports\Archive;

use App\Domain\Exports\Parts\ExportPart;
use Closure;
use LogicException;
use Normalizer;
use PDOException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Rozdělaný ZIP exportu, do kterého zapisují části ({@see ExportPart}). Obsah jde nejdřív do pracovního adresáře na
 * disku a ZIP ho odtud čte až při zavření, takže velikost exportu neomezuje paměť. Zakládá ho jen {@see ArchiveStore}.
 *
 * Jméno v archivu je relativní cesta s lomítky (`documents/2026000015.pdf`). Cesta, která by při rozbalení vedla ven
 * z cílové složky, a jméno použité podruhé (i s jinou velikostí písmen nebo jinak složenou diakritikou, na Macu a Windows
 * je to týž soubor) jsou chyba části, ne tiché přepsání.
 */
final class ExportArchive
{
    /** Výčet toho, co se do exportu nedostalo, pokud mu druh exportu nedá vlastní jméno; v archivu je, jen když něco chybí. */
    public const string MISSING_FILE = 'missing.txt';

    /** Jediný soubor archivu firmy, která zatím nemá co exportovat. */
    public const string EMPTY_FILE = 'empty.txt';

    private const string MISSING_INTRO = "Do exportu se nedostalo:\n";

    private const string EMPTY_TEXT = "Zatím tu nejsou žádná data k exportu.\n";

    private readonly ZipArchive $zip;

    /** @var array<string, true> použitá jména malými písmeny a v NFC */
    private array $names = [];

    /** @var list<string> */
    private array $missing = [];

    /** @var array<string, array<string, list<string>>> */
    private array $items = [];

    /**
     * @param  string  $directory  prázdný pracovní adresář jen pro tento archiv
     * @param  string  $missingFile  jméno výčtu chybějícího malými písmeny; částem je vyhrazené
     */
    public function __construct(private readonly string $directory, private readonly string $missingFile = self::MISSING_FILE)
    {
        $this->zip = new ZipArchive;
        if ($this->zip->open($this->path(), ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Archiv exportu nejde založit.');
        }
    }

    /**
     * Textový obsah (ISDOC, JSON); v archivu je komprimovaný. Velký soubor předá část po kusech, každý jde hned na disk.
     * Když výroba kusů selže, soubor v archivu není.
     *
     * @param  string|iterable<string>  $contents
     */
    public function addText(string $name, string|iterable $contents): void
    {
        $this->stage($name, ZipArchive::CM_DEFLATE, function (mixed $target) use ($contents): bool {
            foreach (is_string($contents) ? [$contents] : $contents as $chunk) {
                if (fwrite($target, $chunk) !== strlen($chunk)) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * Soubor, který už komprimovaný je (PDF, fotka): v archivu je, jak je. Stream zavře volající.
     *
     * @param  resource  $contents
     */
    public function addStream(string $name, mixed $contents): void
    {
        $this->stage($name, ZipArchive::CM_STORE, fn (mixed $target): bool => stream_copy_to_stream($contents, $target) !== false);
    }

    /** Věc, která v exportu měla být a není: jméno v archivu (nebo název části) a důvod pro řemeslníka. */
    public function missing(string $name, string $reason): void
    {
        $this->missing[] = "{$name}: {$reason}";
    }

    public function missingCount(): int
    {
        return count($this->missing);
    }

    /**
     * Záznam `$id` druhu `$type` archiv opravdu nese, a co z něj v archivu chybí. Hlásí to jen část, která podle obsahu
     * dřívějších exportů pozná, co už předala (balík pro účetní, #301).
     *
     * @param  list<string>  $missing  co ze záznamu chybí, slovy pro řemeslníka („PDF“)
     */
    public function carries(string $type, string $id, array $missing): void
    {
        $this->items[$type][$id] = $missing;
    }

    /** @return array<string, array<string, list<string>>> druh záznamu => ID, které archiv nese => co z něj chybí ({@see self::carries()}) */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * Přečte pro část jednu věc do archivu; co nejde (poškozený snímek, obsah chybí v úložišti), nahlásí a vrátí
     * `null`. Chyba databáze není vada té věci: projde ven a úloha to zkusí znovu. Zápis do archivu sem nepatří.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    public static function attempt(Closure $read): mixed
    {
        try {
            return $read();
        } catch (PDOException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Dopíše výčet chybějícího, zavře ZIP a vrátí jeho cestu v pracovním adresáři. */
    public function finish(): string
    {
        if ($this->missing !== []) {
            $this->write($this->missingFile, self::MISSING_INTRO."\n".implode("\n", $this->missing)."\n");
        } elseif ($this->names === []) {
            $this->write(self::EMPTY_FILE, self::EMPTY_TEXT);
        }
        if (! $this->zip->close()) {
            throw new RuntimeException('Archiv exportu nejde dokončit.');
        }

        return $this->path();
    }

    /** Vlastní soubor archivu mimo jména částí. */
    private function write(string $name, string $contents): void
    {
        if (! $this->zip->addFromString($name, $contents)) {
            throw new RuntimeException('Soubor exportu nejde přidat do archivu.');
        }
    }

    /** Ověří a zabere jméno; vrátí cestu, kam obsah patří do zavření archivu. */
    private function reserve(string $name): string
    {
        $segments = explode('/', $name);
        $normalized = Normalizer::normalize($name, Normalizer::FORM_C);
        $key = mb_strtolower(is_string($normalized) ? $normalized : $name);
        if (! mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1F\x7F\\\\:]/', $name) === 1
            || in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)
            || in_array($key, [$this->missingFile, self::EMPTY_FILE], true)) {
            throw new LogicException('Jméno souboru v exportu není bezpečná relativní cesta.');
        }
        if (isset($this->names[$key])) {
            throw new LogicException('Jméno souboru je v exportu podruhé.');
        }
        $this->names[$key] = true;

        return $this->directory.'/'.count($this->names).'.part';
    }

    /**
     * Zapíše obsah do pracovního souboru na disku a přidá ho do archivu.
     *
     * @param  Closure(resource): bool  $write  zapíše obsah; `false` = nejde to
     */
    private function stage(string $name, int $method, Closure $write): void
    {
        $staged = $this->reserve($name);
        $target = fopen($staged, 'xb') ?: throw new RuntimeException('Soubor exportu nejde založit.');
        try {
            if (! $write($target) || ! fflush($target)) {
                throw new RuntimeException('Soubor exportu nejde zapsat na disk.');
            }
        } finally {
            fclose($target);
        }
        if (! $this->zip->addFile($staged, $name) || ! $this->zip->setCompressionName($name, $method)) {
            throw new RuntimeException('Soubor exportu nejde přidat do archivu.');
        }
    }

    private function path(): string
    {
        return $this->directory.'/archive.zip';
    }
}
