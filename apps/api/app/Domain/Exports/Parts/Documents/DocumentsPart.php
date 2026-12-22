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
use PDOException;
use RuntimeException;

/**
 * Vystavené doklady všech typů (#71): ke každému uložené PDF ({@see RenderedPdf}, nic se nerenderuje) a ISDOC
 * z {@see IsdocWriter}, oba pojmenované tištěným číslem dokladu. Koncepty v exportu nejsou.
 *
 * Doklad pod omezením zpracování v exportu být musí (ADR 0040: „jen export“), proto se tu podle něj nic nevyřazuje.
 * TODO(#297): až omezení vznikne a čtení dokladů začne vyřazovat, export ho musí obejít.
 */
final readonly class DocumentsPart implements ExportPart
{
    public const string PDF_MISSING = 'PDF se ještě připravuje, nebo ho nejde přečíst.';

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
            [$number, $isdoc] = CompanyContext::run($company, function () use ($id): array {
                $document = Document::query()->findOrFail($id);

                return [IssuedPayment::of($document)->documentNumber, IsdocWriter::write($document)];
            });
            $archive->addText("documents/{$number}.isdoc", $isdoc);
            $this->addPdf($system, $archive, $id, "documents/{$number}.pdf");
        }
    }

    private function addPdf(Actor $system, ExportArchive $archive, string $id, string $name): void
    {
        try {
            $file = $this->pdf->read($system, $id);
        } catch (PDOException $e) {
            // Chyba databáze není chybějící soubor: úloha to zkusí znovu.
            throw $e;
        } catch (RuntimeException $e) {
            // Obsah v úložišti chybí nebo nesedí jeho velikost (`Files::read()`).
            report($e);
            $file = null;
        }
        if ($file === null) {
            $archive->missing($name, self::PDF_MISSING);

            return;
        }
        try {
            $archive->addStream($name, $file->stream);
        } finally {
            fclose($file->stream);
        }
    }
}
