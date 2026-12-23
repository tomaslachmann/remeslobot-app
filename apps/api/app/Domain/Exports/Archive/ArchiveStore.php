<?php

namespace App\Domain\Exports\Archive;

use App\Domain\Files\CompanyFolder;
use App\Domain\Files\FilesServiceProvider;
use Carbon\CarbonInterface;
use FilesystemIterator;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Archivy exportů na soukromém disku souborů (`files.root`, sdílený workerem i API; soukromý kořen ověřuje
 * {@see FilesServiceProvider}): `exports/<firma>/<export>.zip`. Nejsou to soubory modulu Files: jsou dočasné, nemají
 * retenční třídu a kopie jejich obsahu žije nejvýš po dobu platnosti exportu (ADR 0040).
 *
 * Čas změny hotového archivu je konec jeho platnosti: úklid tak nepotřebuje databázi a smaže i archiv, jehož export
 * se nepodařilo zapsat. Cesta vzniká jen z UUID, nikdy ze vstupu.
 */
final readonly class ArchiveStore
{
    private const string WORK_SUFFIX = '.build';

    /** Prázdný archiv k naplnění, výčet chybějícího v něm bude `$missingFile`; rozdělaný zbytek po spadlém pokusu smaže. */
    public function begin(string $companyId, string $exportId, string $missingFile = ExportArchive::MISSING_FILE): ExportArchive
    {
        $this->discard($companyId, $exportId);
        $directory = $this->work($companyId, $exportId);
        if (! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Pracovní adresář exportu nejde založit.');
        }

        return new ExportArchive($directory, $missingFile);
    }

    /** Zavře archiv a dá ho ke stažení do `$expiresAt`; do té chvíle ho pod jeho cestou nikdo nevidí. */
    public function publish(string $companyId, string $exportId, ExportArchive $archive, CarbonInterface $expiresAt): void
    {
        $built = $archive->finish();
        if (! chmod($built, 0600) || ! touch($built, $expiresAt->getTimestamp()) || ! rename($built, $this->path($companyId, $exportId))) {
            throw new RuntimeException('Archiv exportu nejde uložit.');
        }
        File::deleteDirectory($this->work($companyId, $exportId));
    }

    /**
     * Prodlouží platnost hotového archivu do `$expiresAt`; `false`, když na disku (už) není. `touch` by archiv, který
     * úklid smaže mezi kontrolou a zápisem, založil prázdný: takový se zahodí.
     */
    public function extend(string $companyId, string $exportId, CarbonInterface $expiresAt): bool
    {
        $path = $this->find($companyId, $exportId);
        if ($path === null) {
            return false;
        }
        if (! touch($path, $expiresAt->getTimestamp())) {
            throw new RuntimeException('Platnost archivu exportu nejde prodloužit.');
        }
        clearstatcache(true, $path);
        if (filesize($path) === 0) {
            File::delete($path);

            return false;
        }

        return true;
    }

    /** Cesta hotového archivu, nebo `null`, když na disku (už) není. */
    public function find(string $companyId, string $exportId): ?string
    {
        clearstatcache();
        $path = $this->path($companyId, $exportId);

        return is_file($path) ? $path : null;
    }

    /** Smaže archiv exportu i jeho rozdělaný zbytek. */
    public function discard(string $companyId, string $exportId): void
    {
        File::delete($this->path($companyId, $exportId));
        File::deleteDirectory($this->work($companyId, $exportId));
    }

    /** Smaže všechny archivy vymazané firmy, hotové i rozdělané (#1627); co smazat nejde, je výjimka. */
    public function eraseCompany(string $companyId): void
    {
        CompanyFolder::delete($this->root(), $companyId);
    }

    /** Smaže archivy, kterým v čase `$now` skončila platnost, a den staré zbytky po spadlých úlohách. Vrátí počet souborů. */
    public function clean(CarbonInterface $now): int
    {
        if (! is_dir($this->root())) {
            return 0;
        }
        $removed = 0;
        $abandoned = $now->copy()->subDay()->getTimestamp();
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root(), FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($entries as $entry) {
            // Úloha vedle může rozdělaný adresář právě mazat: co mezitím zmizelo, se přeskočí.
            $modified = $entry instanceof SplFileInfo && ! $entry->isLink() ? @filemtime($entry->getPathname()) : false;
            if ($modified === false) {
                continue;
            }
            // Hotové archivy leží přímo ve složce firmy, zbytky úloh o patro níž.
            $limit = $entries->getDepth() === 1 && $entry->isFile() ? $now->getTimestamp() : $abandoned;
            if ($entry->isFile() && $modified <= $limit) {
                $removed += $this->remove($entry->getPathname()) ? 1 : 0;
            } elseif ($entry->isDir() && str_ends_with($entry->getFilename(), self::WORK_SUFFIX) && $modified <= $abandoned) {
                @rmdir($entry->getPathname());
            }
        }

        return $removed;
    }

    /** Kopie dat firmy nesmí na disku zůstat potichu: soubor, který po pokusu pořád leží, jde do logu (cesta jsou jen ID). */
    private function remove(string $path): bool
    {
        if (File::delete($path)) {
            return true;
        }
        clearstatcache(true, $path);
        if (is_file($path)) {
            Log::error('Soubor exportu po konci platnosti nejde smazat.', ['path' => $path]);
        }

        return false;
    }

    private function path(string $companyId, string $exportId): string
    {
        return $this->base($companyId, $exportId).'.zip';
    }

    private function work(string $companyId, string $exportId): string
    {
        return $this->base($companyId, $exportId).self::WORK_SUFFIX;
    }

    private function base(string $companyId, string $exportId): string
    {
        if (! Str::isUuid($companyId) || ! Str::isUuid($exportId)) {
            throw new LogicException('Archiv exportu má cestu jen z platných ID.');
        }

        return $this->root().'/'.strtolower($companyId).'/'.strtolower($exportId);
    }

    private function root(): string
    {
        return rtrim(Config::string('files.root'), '/').'/exports';
    }
}
