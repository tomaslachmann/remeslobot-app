<?php

namespace App\Domain\Papers\Files\Retention;

use App\Domain\Files\Retention\RetentionClass;
use App\Domain\Papers\Pdf\PaperRenders;
use Illuminate\Support\Facades\DB;

/**
 * Uchování PDF dokumentu (#2286): soubor žije s verzí, ze které vznikl. Dokud na něj ukazuje vykreslení, nesmaže se;
 * vykreslení zmizí jen s verzí, a tu smaže jen výmaz člověka u nezamčeného dokumentu. Podepsaný dokument si tak PDF drží.
 *
 * TODO(#2297): výmaz člověka (`PapersErasureStep`) smaže dokument i s vykresleními, soubor PDF a jeho obsah v úložišti po něm
 * musí smazat krok souborů (`FilesErasureStep`, #1569): předmět `paper` bez řádku v `paper_renders`.
 */
final class PaperPdfRetention implements RetentionClass
{
    public const string NAME = 'paper';

    public function name(): string
    {
        return self::NAME;
    }

    public function mayDelete(string $fileId): bool
    {
        return ! DB::table(PaperRenders::TABLE)->where('file_id', $fileId)->exists();
    }
}
