<?php

namespace App\Http\Controllers\Documents;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Rendering\RenderedPdf;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DocumentPdfController extends Controller
{
    public function __construct(private readonly RenderedPdf $pdf) {}

    /**
     * PDF vystaveného dokladu (#1453): uložený neměnný soubor (PDF/A-3 s ISDOC), který vznikl po vystavení.
     *
     * Čte ho uživatel firmy dokladu. PDF se renderuje na pozadí po vystavení a do té doby, než je uložené
     * a zkontrolované, vrací 404 stejně jako koncept nebo doklad, který ve firmě není: u vystaveného dokladu
     * to znamená, že se PDF ještě připravuje.
     *
     * @throws ModelNotFoundException
     */
    public function __invoke(string $company, string $document): StreamedResponse
    {
        $stream = $this->pdf->read(Actor::tradesman(strtolower($company), UserContext::active()), strtolower($document));

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
