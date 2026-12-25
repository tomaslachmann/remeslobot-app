<?php

namespace App\Domain\Exports\Parts\Papers;

use App\Domain\Actions\Actor;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Papers\Formats\PaperFormats;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Domain\Papers\PaperVersion;
use App\Domain\Papers\Pdf\PaperRenders;
use App\Domain\Papers\Pdf\RenderedPaperPdf;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

/**
 * Dokumenty firmy (#1622, #2288): `papers.json` se všemi verzemi a jejich uložené soubory
 * `papers/<ID dokumentu>-<číslo verze>.<formát>` v každém formátu z registru ({@see PaperFormats}). Zahozený dokument
 * tu není, stejně jako v aplikaci.
 *
 * Nic se nerenderuje. PDF má mít poslední verze, bez něj je ve výčtu chybějícího; nahrazená verze ho mít nemusí a Word
 * vzniká jen na žádost, takže jejich nepřítomnost nic neznamená. Soubor, který firma má a nejde přečíst, ve výčtu je.
 *
 * Zamčený (podepsaný) dokument vymazaného zákazníka tu zůstává jako vystavený doklad (ADR 0040); ostatní smazal výmaz.
 */
final readonly class PapersPart implements ExportPart
{
    public const string FILE_MISSING = 'Soubor se ještě připravuje, nebo ho nejde přečíst.';

    public function __construct(private RenderedPaperPdf $files, private PaperFormats $formats) {}

    public function name(): string
    {
        return 'papers';
    }

    public function title(): string
    {
        return 'Dokumenty';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        $archive->addText('papers.json', (new RecordsFile($system))->add(
            fn () => Papers::kept()->with('versions'),
            fn (Collection $papers, Timezone $timezone): array => array_values($papers->map(fn (Paper $paper) => [
                'address' => RecordsFile::address('papers', $paper->id),
                'job' => RecordsFile::address('jobs', $paper->job_id),
                'person' => RecordsFile::address('people', $paper->person_id),
                'state' => $paper->state(),
                'signed_at' => RecordsFile::instant($paper->signed_at, $timezone),
                'versions' => array_values($paper->versions->map(fn (PaperVersion $version) => [
                    'number' => $version->number,
                    'title' => $version->title,
                    'blocks' => $version->content,
                    'signers' => $version->signers,
                    'created_at' => RecordsFile::instant($version->created_at, $timezone),
                ])->all()),
                'created_at' => RecordsFile::instant($paper->created_at, $timezone),
            ])->all()),
        )->chunks());

        $papers = CompanyContext::run($company, fn () => Papers::kept()->orderBy('id')->pluck('id'));
        foreach ($papers as $paperId) {
            $versions = CompanyContext::run($company, fn () => PaperVersion::query()->where('paper_id', $paperId)->orderBy('number')->get(['id', 'paper_id', 'number']));
            foreach ($versions as $version) {
                foreach ($this->formats->names() as $format) {
                    $this->add($system, $company, $archive, $version, $format, $version->is($versions->last()));
                }
            }
        }
    }

    private function add(Actor $system, string $company, ExportArchive $archive, PaperVersion $version, string $format, bool $latest): void
    {
        $name = "papers/{$version->paper_id}-{$version->number}.{$format}";
        $stored = CompanyContext::run($company, fn (): bool => PaperRenders::fileOf($version->id, $format) !== null);
        $file = $stored ? ExportArchive::attempt(fn () => CompanyContext::run($company, fn () => $this->files->ofVersion($system, $version, $name, $format))) : null;
        if ($file !== null) {
            try {
                $archive->addStream($name, $file->stream);
            } finally {
                fclose($file->stream);
            }
        } elseif ($stored || ($latest && $this->formats->get($format)->rendersItself())) {
            $archive->missing($name, self::FILE_MISSING);
        }
    }
}
