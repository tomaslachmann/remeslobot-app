<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Společné čtení uloženého PDF z renderu (doklad #1453, předávací protokol #1952, nabídka #2009): které záznamy
 * mají hotový render a otevření souboru renderu přes {@see Files::read()}, takže platí jeho hranice (soubor hotový
 * a zkontrolovaný, předmět sedí). Co je „záznam renderu“ a jak se jmenuje soubor, ví modul daného druhu.
 */
final class StoredPdf
{
    /**
     * Které ze záznamů `$ids` mají řádek v tabulce renderů `$table` (sloupec `$column`). Čte ve firmě z kontextu
     * volajícího.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function ready(string $table, string $column, array $ids): array
    {
        return $ids === [] ? [] : array_values(array_filter(DB::table($table)->whereIn($column, $ids)->pluck($column)->all(), is_string(...)));
    }

    /** Soubor renderu jako PDF ke čtení; `null`, když není (zatím) k přečtení. */
    public static function open(Files $files, Actor $reader, string $fileId, string $subjectType, string $subjectId, string $name): ?RenderedPdfFile
    {
        try {
            return new RenderedPdfFile($files->read($reader, $fileId, $subjectType, $subjectId), $name);
        } catch (ModelNotFoundException) {
            return null;
        }
    }
}
