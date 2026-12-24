<?php

namespace App\Domain\Papers\Formats\Pdf;

use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Rendering\StoreRenderedPdf;
use App\Domain\Papers\Formats\PaperFormat;
use App\Domain\Papers\Pdf\PaperRenders;
use App\Domain\Papers\Pdf\RenderPaperPdf;

/** PDF dokumentu (#2286) stejným renderem jako doklady, šablona `resources/typst/paper`. */
final readonly class PdfFormat implements PaperFormat
{
    public function __construct(private StoreRenderedPdf $pdf) {}

    public function name(): string
    {
        return PaperRenders::PDF;
    }

    public function render(PdfSource $source): array
    {
        return $this->pdf->render($source);
    }

    public function rendersItself(): bool
    {
        return true;
    }

    public function failureText(): string
    {
        return RenderPaperPdf::NOTICE;
    }
}
