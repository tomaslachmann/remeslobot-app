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
use Closure;
use LogicException;
use PDOException;
use Throwable;

/**
 * Vystavené doklady všech typů (#71): ke každému uložené PDF ({@see RenderedPdf}, nic se nerenderuje) a ISDOC
 * z {@see IsdocWriter}, oba pojmenované tištěným číslem dokladu. Koncepty v exportu nejsou.
 *
 * Vadný doklad (poškozený snímek) ani chybějící soubor další doklady nezdrží: co z něj nejde připravit, je ve výčtu
 * chybějícího. Vystavený doklad se nemění, takže by jinak zkazil i každý příští export.
 *
 * Doklad pod omezením zpracování v exportu být musí (ADR 0040: „jen export“), proto se tu podle něj nic nevyřazuje.
 * TODO(#297): až omezení vznikne a čtení dokladů začne vyřazovat, export ho musí obejít.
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
        return self::attempt(fn () => CompanyContext::run($company, fn () => IssuedPayment::numberOf(Document::query()->findOrFail($id)))) ?? $id;
    }

    /** Zapíše ISDOC a PDF dokladu `$id` jako `$path` s příponou; sdílí to balík pro účetní (#301). */
    public function add(Actor $system, ExportArchive $archive, string $id, string $path): void
    {
        $this->addIsdoc($system->companyId ?? throw new LogicException('Export patří firmě.'), $archive, $id, "{$path}.isdoc");
        $this->addPdf($system, $archive, $id, "{$path}.pdf");
    }

    private function addIsdoc(string $company, ExportArchive $archive, string $id, string $name): void
    {
        $isdoc = self::attempt(fn () => CompanyContext::run($company, fn () => IsdocWriter::write(Document::query()->findOrFail($id))));
        if ($isdoc === null) {
            $archive->missing($name, self::ISDOC_MISSING);

            return;
        }
        $archive->addText($name, $isdoc);
    }

    private function addPdf(Actor $system, ExportArchive $archive, string $id, string $name): void
    {
        $file = self::attempt(fn () => $this->pdf->read($system, $id));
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

    /**
     * Přečte jednu věc do archivu (i části balíku pro účetní); co nejde (poškozený snímek, obsah chybí
     * v úložišti), nahlásí a vrátí `null`. Chyba databáze není vada té věci: projde ven a úloha to zkusí znovu. Zápis do archivu sem nepatří.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    public static function attempt(Closure $read): mixed
    {
        try {
            return $read();
        } catch (PDOException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
