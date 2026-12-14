<?php

namespace App\Domain\Quotes\Pdf;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Documents\Rendering\StoredPdf;
use App\Domain\Files\Files;
use App\Domain\Files\Subjects\Job\JobSubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Uložené PDF odeslané verze nabídky (#2009; vzor `RenderedHandoverPdf` z #1952, společné čtení {@see StoredPdf}).
 * Čte se jen hotový render z `quote_renders` přes {@see Files::read()} jako soubor zakázky nabídky, takže platí jeho
 * hranice: soubor hotový a zkontrolovaný. Při čtení se nic nerenderuje. Verze bez hotového renderu (koncept, PDF se
 * připravuje, render selhal) i cizí verze jsou stejně „nenalezeno“.
 */
final readonly class RenderedQuotePdf
{
    public function __construct(private Files $files) {}

    /**
     * Které z verzí `$revisionIds` mají hotové PDF. Čte ve firmě z kontextu volajícího.
     *
     * @param  list<string>  $revisionIds
     * @return list<string>
     */
    public static function ready(array $revisionIds): array
    {
        return StoredPdf::ready('quote_renders', 'revision_id', $revisionIds);
    }

    /** `null`, když PDF není (zatím) k přečtení. */
    public function read(Actor $reader, string $revisionId): ?RenderedPdfFile
    {
        $company = $reader->companyId;
        $render = $company === null || ! Str::isUuid($revisionId) ? null : CompanyContext::run($company, fn () => DB::table('quote_renders')
            ->join('quote_revisions', function (JoinClause $join) {
                $join->on('quote_revisions.id', '=', 'quote_renders.revision_id')->on('quote_revisions.company_id', '=', 'quote_renders.company_id');
            })
            ->join('quotes', function (JoinClause $join) {
                $join->on('quotes.id', '=', 'quote_revisions.quote_id')->on('quotes.company_id', '=', 'quote_revisions.company_id');
            })
            ->where('quote_renders.revision_id', $revisionId)
            ->first(['quote_renders.file_id', 'quotes.job_id']));
        if ($render === null || ! is_string($render->file_id) || ! is_string($render->job_id)) {
            return null;
        }

        return StoredPdf::open($this->files, $reader, $render->file_id, (new JobSubject)->name(), $render->job_id, 'nabidka-'.strtolower($revisionId).'.pdf');
    }
}
