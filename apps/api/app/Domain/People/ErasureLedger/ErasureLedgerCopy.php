<?php

namespace App\Domain\People\ErasureLedger;

use App\Domain\Users\Erasure\AccountErasure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Kopie {@see ErasureLedger} mimo databázi, na soukromém disku souborů: `erasure-ledger/<firma>/<člověk>.json`.
 * Vymazané účty (#1627) mají stejně `erasure-ledger/accounts/<uživatel>.json`, navíc s ID firem, které zmizely s nimi.
 * Obnova databáze na ni nesáhne, takže po ní zná i výmazy novější než záloha. Soubory se jen přidávají. ID nese cesta,
 * obsah je čas výmazu; žádný osobní údaj. Kopii mimo server a obnovu popisuje README (Obnova ze zálohy a výmazy).
 */
final readonly class ErasureLedgerCopy
{
    private const string ACCOUNTS = 'accounts';

    /** Doplní záznamy, které v kopii chybí; adresář založí i bez záznamů, aby šlo poznat, že kopie chybí celá. Vrátí počet přidaných. */
    public function sync(): int
    {
        self::ensureDirectory(self::root());
        $added = 0;
        foreach (ErasureLedger::all() as $row) {
            $added += self::add("{$row->company_id}/{$row->person_id}", $row->erased_at);
        }
        foreach (AccountErasure::all() as $row) {
            $added += self::add(self::ACCOUNTS."/{$row->account_id}", $row->erased_at, ['company_ids' => json_decode($row->company_ids, flags: JSON_THROW_ON_ERROR)]);
        }

        return $added;
    }

    /**
     * Záznamy o výmazu lidí z kopie. Chybějící kopie nebo cizí soubor v ní je výjimka, aby se výmazy nevynechaly potichu.
     *
     * @return list<array{companyId: string, personId: string}>
     */
    public function entries(): array
    {
        $entries = [];
        foreach (self::files() as [$companyId, $personId]) {
            if ($companyId !== self::ACCOUNTS) {
                $entries[] = ['companyId' => $companyId, 'personId' => $personId];
            }
        }

        return $entries;
    }

    /**
     * ID vymazaných účtů z kopie; chybějící kopie nebo cizí soubor v ní je výjimka jako u {@see self::entries()}.
     *
     * @return list<string>
     */
    public function accounts(): array
    {
        return array_column(array_filter(self::files(), fn (array $file): bool => $file[0] === self::ACCOUNTS), 1);
    }

    /**
     * ID firem, které výmazy účtů smazaly; opakovaný výmaz jinou firmu nesmaže.
     *
     * @return list<string>
     */
    public function erasedCompanies(): array
    {
        $erased = [];
        foreach ($this->accounts() as $accountId) {
            $record = File::json(self::root().'/'.self::ACCOUNTS."/{$accountId}.json", JSON_THROW_ON_ERROR);
            foreach (is_array($record['company_ids'] ?? null) ? $record['company_ids'] : [] as $companyId) {
                $erased[] = is_string($companyId) && Str::isUuid($companyId) ? $companyId : throw new RuntimeException("Kopie záznamu o výmazu účtu {$accountId} má neplatné ID firmy.");
            }
        }

        return array_values(array_unique($erased));
    }

    /** @return list<array{string, string}> složka (firma, nebo účty) a ID vymazaného */
    private static function files(): array
    {
        if (! is_dir(self::root())) {
            throw new RuntimeException('Kopie záznamů o výmazu ('.self::root().') chybí, výmazy nejde zopakovat. Vrať ji z nejnovější kopie mimo server.');
        }
        $files = [];
        foreach (File::allFiles(self::root()) as $file) {
            $folder = $file->getRelativePath();
            $id = $file->getBasename('.json');
            if (($folder !== self::ACCOUNTS && ! Str::isUuid($folder)) || ! Str::isUuid($id)) {
                throw new RuntimeException('V kopii záznamů o výmazu je cizí soubor: '.$file->getRelativePathname().'.');
            }
            $files[] = [$folder, $id];
        }

        return $files;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return int 1, když záznam v kopii chyběl, jinak 0
     */
    private static function add(string $record, string $erasedAt, array $extra = []): int
    {
        $path = self::root()."/{$record}.json";
        if (is_file($path)) {
            return 0;
        }
        self::write($path, json_encode(['erased_at' => $erasedAt, ...$extra], JSON_THROW_ON_ERROR));

        return 1;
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
