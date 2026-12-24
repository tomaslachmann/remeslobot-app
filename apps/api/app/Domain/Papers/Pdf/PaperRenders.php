<?php

namespace App\Domain\Papers\Pdf;

use App\Domain\Actions\LockedAggregate;
use App\Domain\Events\EventLog;
use App\Domain\Papers\Events\PaperPdfRenderFailed;
use App\Domain\Papers\Paper;
use App\Domain\Papers\PaperVersion;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Záznamy vykreslení verzí dokumentu (`paper_renders`, #2286): společné pro job, akce zápisu, čtení a uchování. Volá
 * se v kontextu firmy.
 */
final class PaperRenders
{
    public const string TABLE = 'paper_renders';

    public const string PDF = 'pdf';

    /** Soubor s PDF verze; `null`, když verze PDF (zatím) nemá. */
    public static function pdfOf(string $versionId): ?string
    {
        return self::fileOf($versionId, self::PDF);
    }

    /** Soubor verze ve formátu z registru `PaperFormats`; `null`, když ho verze (zatím) nemá. */
    public static function fileOf(string $versionId, string $format): ?string
    {
        $fileId = DB::table(self::TABLE)->where('version_id', $versionId)->where('format', $format)->value('file_id');

        return is_string($fileId) ? $fileId : null;
    }

    /** Došly pokusy o soubor téhle verze ve formátu `$format` (událost `paper.pdf_render_failed`). Volající se nejdřív ptá {@see self::fileOf()}. */
    public static function failed(string $paperId, int $number, string $format): bool
    {
        return app(EventLog::class)->matching(PaperPdfRenderFailed::class, ['number' => (string) $number, 'format' => $format], $paperId, 1) !== [];
    }

    /**
     * Dokument pod zámkem a jeho verze `$number`; `null`, když je mezitím smazal výmaz člověka (jinak verze nezmizí).
     *
     * @return array{Paper, PaperVersion}|null
     */
    public static function lock(string $paperId, int $number): ?array
    {
        try {
            $paper = LockedAggregate::find(Paper::class, $paperId);

            return [$paper, $paper->versions()->where('number', $number)->firstOrFail()];
        } catch (ModelNotFoundException) {
            return null;
        }
    }
}
