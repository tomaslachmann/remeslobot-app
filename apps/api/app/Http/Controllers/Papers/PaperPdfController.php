<?php

namespace App\Http\Controllers\Papers;

use App\Domain\Actions\Actor;
use App\Domain\Papers\Pdf\RenderedPaperPdf;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Documents\DocumentPdfController;
use App\Support\Tenancy\UserContext;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PaperPdfController extends Controller
{
    /**
     * PDF dokumentu (#2286): uložený soubor poslední verze
     *
     * Čte ho uživatel firmy dokumentu; `Content-Disposition` je `inline; filename=dokument-<id>.pdf`.
     * PDF se připravuje na pozadí po založení a po každé úpravě. Než je hotové, vrací 404 stejně jako zahozený dokument
     * nebo dokument, který ve firmě není.
     *
     * @throws NotFoundHttpException
     */
    public function __invoke(string $company, string $paper, RenderedPaperPdf $files): StreamedResponse
    {
        $pdf = $files->read(Actor::tradesman(strtolower($company), UserContext::active()), strtolower($paper)) ?? throw new NotFoundHttpException;

        return DocumentPdfController::stream($pdf);
    }
}
