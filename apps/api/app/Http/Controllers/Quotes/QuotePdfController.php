<?php

namespace App\Http\Controllers\Quotes;

use App\Domain\Actions\Actor;
use App\Domain\Quotes\Pdf\RenderedQuotePdf;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Documents\DocumentPdfController;
use App\Support\Tenancy\UserContext;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class QuotePdfController extends Controller
{
    /** PDF konkrétní odeslané verze nabídky pro uživatele firmy. Koncept, chybějící render i cizí verze vrací 404.
     *
     * @throws NotFoundHttpException
     */
    public function __invoke(string $company, string $revision, RenderedQuotePdf $files): StreamedResponse
    {
        $reader = Actor::tradesman(strtolower($company), UserContext::active());
        $pdf = $files->read($reader, strtolower($revision)) ?? throw new NotFoundHttpException;

        return DocumentPdfController::stream($pdf);
    }
}
