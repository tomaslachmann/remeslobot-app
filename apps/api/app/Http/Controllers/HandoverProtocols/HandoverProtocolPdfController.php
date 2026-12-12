<?php

namespace App\Http\Controllers\HandoverProtocols;

use App\Domain\Actions\Actor;
use App\Domain\HandoverProtocols\Pdf\RenderedHandoverPdf;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Documents\DocumentPdfController;
use App\Support\Tenancy\UserContext;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class HandoverProtocolPdfController extends Controller
{
    public function __construct(private readonly RenderedHandoverPdf $pdf) {}

    /**
     * PDF podepsaného předávacího protokolu (#1952): uložený neměnný soubor, který vznikl po podpisu.
     *
     * Čte ho uživatel firmy protokolu; `Content-Disposition` je `inline; filename=predavaci-protokol-<id>.pdf`.
     * PDF se renderuje na pozadí po podpisu a do té doby, než je uložené a zkontrolované, vrací 404 stejně jako
     * nepodepsaný protokol nebo protokol, který ve firmě není.
     *
     * @throws NotFoundHttpException
     */
    public function __invoke(string $company, string $protocol): StreamedResponse
    {
        // Stejná 404 jako cizí firma (`company`), ať odpověď neprozradí, jestli protokol existuje.
        $pdf = $this->pdf->read(Actor::tradesman(strtolower($company), UserContext::active()), strtolower($protocol)) ?? throw new NotFoundHttpException;

        return DocumentPdfController::stream($pdf);
    }
}
