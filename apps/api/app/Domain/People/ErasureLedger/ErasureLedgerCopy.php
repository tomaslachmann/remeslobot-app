<?php

namespace App\Domain\People\ErasureLedger;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Kopie {@see ErasureLedger} mimo databázi, na soukromém disku souborů: `erasure-ledger/<firma>/<člověk>.json`.
 * Obnova databáze na ni nesáhne, takže po ní zná i výmazy novější než záloha. Soubory se jen přidávají. ID nese cesta,
 * obsah je jen čas výmazu; žádný osobní údaj. Kopii mimo server a obnovu popisuje README (Obnova ze zálohy a výmazy).
 */
final readonly class ErasureLedgerCopy
{
    /** Doplní záznamy, které v kopii chybí; adresář založí i bez záznamů, aby šlo poznat, že kopie chybí celá. Vrátí počet přidaných. */
    public function sync(): int
    {
        self::ensureDirectory(self::root());
        $added = 0;
        foreach (ErasureLedger::all() as $row) {
            $path = self::root()."/{$row->company_id}/{$row->person_id}.json";
            if (! is_file($path)) {
                self::write($path, json_encode(['erased_at' => $row->erased_at], JSON_THROW_ON_ERROR));
                $added++;
            }
        }

        return $added;
    }

    /**
     * Záznamy z kopie. Chybějící kopie nebo cizí soubor v ní je výjimka, aby se výmazy nevynechaly potichu.
     *
     * @return list<array{companyId: string, personId: string}>
     */
    public function entries(): array
    {
        if (! is_dir(self::root())) {
            throw new RuntimeException('Kopie záznamů o výmazu ('.self::root().') chybí, výmazy nejde zopakovat. Vrať ji z nejnovější kopie mimo server.');
        }
        $entries = [];
        foreach (File::allFiles(self::root()) as $file) {
            $companyId = $file->getRelativePath();
            $personId = $file->getBasename('.json');
            if (! Str::isUuid($companyId) || ! Str::isUuid($personId)) {
                throw new RuntimeException('V kopii záznamů o výmazu je cizí soubor: '.$file->getRelativePathname().'.');
            }
            $entries[] = ['companyId' => $companyId, 'personId' => $personId];
        }

        return $entries;
    }

    /** Soubor se objeví až celý; rozepsaný začíná tečkou, takže ho {@see self::entries()} nečte. */
    private static function write(string $path, string $contents): void
    {
        self::ensureDirectory(dirname($path));
        $temporary = dirname($path).'/.'.basename($path).'.'.Str::random(16);
        try {
            if (file_put_contents($temporary, $contents) === false || ! chmod($temporary, 0600) || ! rename($temporary, $path)) {
                throw new RuntimeException("Záznam o výmazu nejde zkopírovat do {$path}.");
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException("Adresář {$directory} pro kopii záznamů o výmazu nejde založit.");
        }
    }

    private static function root(): string
    {
        return rtrim(Config::string('files.root'), '/').'/erasure-ledger';
    }
}
