<?php

namespace App\Domain\Exports\Parts\HandoverProtocols;

use App\Domain\Actions\Actor;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\HandoverProtocols\Pdf\RenderedHandoverPdf;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

/**
 * Předávací protokoly (#1622): `handover_protocols.json`, i rozepsané, a PDF podepsaných
 * `handover_protocols/<ID protokolu>.pdf` tak, jak je dostal zákazník. Nic se nerenderuje; podepsaný protokol bez
 * uloženého PDF je ve výčtu chybějícího.
 *
 * Podepsaný protokol vymazaného zákazníka tu zůstává jako vystavený doklad (ADR 0040); rozepsaný výmaz smazal.
 */
final readonly class HandoverProtocolsPart implements ExportPart
{
    public const string PDF_MISSING = 'PDF se ještě připravuje, nebo ho nejde přečíst.';

    public function __construct(private RenderedHandoverPdf $pdf) {}

    public function name(): string
    {
        return 'handover_protocols';
    }

    public function title(): string
    {
        return 'Předávací protokoly';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        $archive->addText('handover_protocols.json', (new RecordsFile($system))->add(
            fn () => HandoverProtocol::query(),
            fn (Collection $protocols, Timezone $timezone): array => array_values($protocols->map(fn (HandoverProtocol $protocol) => [
                'address' => RecordsFile::address('handover_protocols', $protocol->id),
                'job' => RecordsFile::address('jobs', $protocol->job_id),
                'work' => $protocol->work,
                'reservations' => $protocol->reservations,
                // Fotka, která v `files.json` není, je jen v PDF protokolu.
                'photo_file_ids' => $protocol->photoFileIds(),
                'signed_at' => RecordsFile::instant($protocol->signed_at, $timezone),
                'created_at' => RecordsFile::instant($protocol->created_at, $timezone),
            ])->all()),
        )->chunks());

        $signed = CompanyContext::run($company, fn () => HandoverProtocol::query()->whereNotNull('signed_at')->orderBy('id')->get(['id']));
        foreach ($signed as $protocol) {
            $name = "handover_protocols/{$protocol->id}.pdf";
            $file = ExportArchive::attempt(fn () => $this->pdf->read($system, $protocol->id));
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
}
