<?php

namespace App\Domain\Exports\Parts\QuotePdfs;

use App\Domain\Actions\Actor;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Pdf\RenderedQuotePdf;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * PDF odeslaných verzí nabídek (#1622) tak, jak je dostal zákazník: `quotes/<ID nabídky>-<číslo verze>.pdf`, obojí
 * podle `quotes.json`. Nic se nerenderuje; verze bez uloženého PDF je ve výčtu chybějícího.
 *
 * PDF nabídky vymazaného zákazníka nese jeho jméno a adresu a výmaz ho z úložiště zatím nemaže, proto v exportu není.
 * TODO(#1569): až PDF smaže krok výmazu, podmínka na zákazníka odsud zmizí.
 */
final readonly class QuotePdfsPart implements ExportPart
{
    public const string PDF_MISSING = 'PDF se ještě připravuje, nebo ho nejde přečíst.';

    public function __construct(private RenderedQuotePdf $pdf) {}

    public function name(): string
    {
        return 'quote_pdfs';
    }

    public function title(): string
    {
        return 'PDF nabídek';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        foreach (CompanyContext::run($company, fn () => self::sent()->get(['id', 'quote_id', 'revision_no'])) as $revision) {
            $name = "quotes/{$revision->quote_id}-{$revision->revision_no}.pdf";
            $file = ExportArchive::attempt(fn () => $this->pdf->read($system, $revision->id));
            if ($file === null) {
                $archive->missing($name, self::PDF_MISSING);

                continue;
            }
            try {
                $archive->addStream($name, $file->stream);
            } finally {
                fclose($file->stream);
            }
        }
    }

    /** @return Builder<QuoteRevision> odeslané verze nabídek, jejichž zákazník není vymazaný */
    private static function sent(): Builder
    {
        $jobs = Job::query()->whereHas('customer', fn (Builder $customer) => $customer->whereNull('erased_at'))->select('id');

        return QuoteRevision::query()->whereNotNull('sent_at')->whereIn('quote_id', Quote::query()->whereIn('job_id', $jobs)->select('id'))->orderBy('id');
    }
}
