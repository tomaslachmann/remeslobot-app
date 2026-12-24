<?php

namespace App\Domain\Exports\Parts\Documents;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Document;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Rendering\RenderedPdf;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Vystavené doklady všech typů (#71): ke každému uložené PDF ({@see RenderedPdf}, nic se nerenderuje) a ISDOC
 * z {@see IsdocWriter}, oba pojmenované tištěným číslem dokladu. Koncepty v exportu nejsou.
 *
 * Vadný doklad (poškozený snímek) ani chybějící soubor další doklady nezdrží: co z něj nejde připravit, je ve výčtu
 * chybějícího. Vystavený doklad se nemění, takže by jinak zkazil i každý příští export.
 *
 * Doklad pod omezením zpracování v exportu být musí (ADR 0040: „jen export“), proto se tu podle něj nic nevyřazuje.
 * Omezení drží jen čtení Báry v registru šuplíku (`KeptFromAssistant`); export čte doklady přímo.
 */
final readonly class DocumentsPart implements ExportPart
{
    public const string PDF_MISSING = 'PDF se ještě připravuje, nebo ho nejde přečíst.';

    public const string ISDOC_MISSING = 'ISDOC tohoto dokladu nejde připravit.';

    public function __construct(private RenderedPdf $pdf) {}

    public function name(): string
    {
        return 'documents';
    }

    public function title(): string
    {
        return 'Doklady';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        /** @var list<string> $ids */
        $ids = CompanyContext::run($company, fn (): array => array_values(Document::query()->where('state', Document::ISSUED)->orderBy('seal_no')->pluck('id')->all()));

        foreach ($ids as $id) {
            $this->add($system, $archive, $id, 'documents/'.self::numberOf($company, $id));
        }
    }

    /** Tištěné číslo dokladu do jména souboru. Nezávisí na snímku; doklad bez čísla nebo roku řady se pojmenuje svým ID. */
    public static function numberOf(string $company, string $id): string
    {
        return ExportArchive::attempt(fn () => CompanyContext::run($company, fn () => IssuedPayment::numberOf(Document::query()->findOrFail($id)))) ?? $id;
    }

    /**
     * Zapíše ISDOC a PDF dokladu `$id` jako `$path` s příponou; sdílí to balík pro účetní (#301). Vrátí, co
     * z nich v archivu chybí.
     *
     * @return list<string>
     */
    public function add(Actor $system, ExportArchive $archive, string $id, string $path): array
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        $added = [
            'ISDOC' => $this->addIsdoc($company, $archive, $id, "{$path}.isdoc"),
            'PDF' => $this->addPdf($system, $archive, $id, "{$path}.pdf"),
        ];

        return array_keys($added, false, true);
    }

    private function addIsdoc(string $company, ExportArchive $archive, string $id, string $name): bool
    {
        $isdoc = ExportArchive::attempt(fn () => CompanyContext::run($company, fn () => IsdocWriter::write(Document::query()->findOrFail($id))));
        if ($isdoc === null) {
            $archive->missing($name, self::ISDOC_MISSING);

            return false;
        }
        $archive->addText($name, $isdoc);

        return true;
    }

    private function addPdf(Actor $system, ExportArchive $archive, string $id, string $name): bool
    {
        $file = ExportArchive::attempt(fn () => $this->pdf->read($system, $id));
        if ($file === null) {
            $archive->missing($name, self::PDF_MISSING);

            return false;
        }
        try {
            $archive->addStream($name, $file->stream);
        } finally {
            fclose($file->stream);
        }

        return true;
    }
}
