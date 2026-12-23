<?php

namespace App\Domain\Papers\Files\Retention;

use App\Domain\Files\Retention\RetentionClass;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Pdf\PaperRenders;
use Illuminate\Support\Facades\DB;

/**
 * Uchování PDF dokumentu (#2286): soubor žije s verzí, ze které vznikl. Dokud na něj ukazuje vykreslení, nesmaže se;
 * vykreslení zmizí jen s verzí, a tu smaže jen výmaz člověka u nezamčeného dokumentu. Podepsaný dokument si tak PDF drží,
 * PDF smazané verze smaže krok souborů téhož výmazu ({@see PaperSubject::whereErased()}).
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
