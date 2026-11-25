<?php

namespace App\Domain\Documents;

use App\Domain\Documents\Events\DocumentDraftCreated;
use App\Domain\Documents\Events\DocumentDraftDeleted;
use App\Domain\Documents\Events\DocumentDraftRevised;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Documents\Events\PaymentReversed;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfRenderers;
use App\Domain\Documents\Pdf\Typst\TypstRenderer;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\DocumentType;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use LogicException;

/**
 * Modul dokladů (CONTEXT: Doklad): typy dokladu, typy událostí a render PDF. Režimy DPH a základy ceny se
 * registrují samy ve svých registrech, protože výpočet součtů běží bez kontejneru.
 */
final class DocumentsServiceProvider extends ServiceProvider
{
    /** Typy dokladu ({@see DocumentType}) se registrují pod tímto tagem. */
    public const string TYPES = 'documents.types';

    /** Adaptéry renderu PDF ({@see PdfRenderer}) se registrují pod tímto tagem. */
    public const string PDF_RENDERERS = 'documents.pdf_renderers';

    public function register(): void
    {
        $this->app->tag([InvoiceType::class, CreditNoteType::class], self::TYPES);
        DocumentTypes::bind($this->app, self::TYPES);

        $this->app->tag([DocumentDraftCreated::class, DocumentDraftDeleted::class, DocumentDraftRevised::class, DocumentIssued::class, PaymentRecorded::class, PaymentReversed::class], EventsServiceProvider::TYPES);

        // Jedna instance fake renderu: test v ní nasimuluje selhání a přečte zdroje.
        $this->app->singleton(FakeRenderer::class);
        $this->app->tag([TypstRenderer::class, FakeRenderer::class], self::PDF_RENDERERS);
        PdfRenderers::bind($this->app, self::PDF_RENDERERS);
        $this->app->bind(PdfRenderer::class, function (Application $app): PdfRenderer {
            $renderer = $app->make(PdfRenderers::class)->get(Config::string('documents.pdf.renderer'));
            // Fake místo PDF vrací otisk zdroje: jen pro testy a vývoj.
            if ($renderer instanceof FakeRenderer && ! $app->environment(['testing', 'local'])) {
                throw new LogicException('Fake render PDF (DOCUMENTS_PDF_RENDERER=fake) jde použít jen v testech a lokálním vývoji.');
            }

            return $renderer;
        });
    }
}
