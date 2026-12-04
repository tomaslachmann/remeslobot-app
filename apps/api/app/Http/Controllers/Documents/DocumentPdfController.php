<?php

namespace App\Http\Controllers\Documents;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Rendering\RenderedPdf;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\UserContext;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DocumentPdfController extends Controller
{
    public function __construct(private readonly RenderedPdf $pdf) {}

    /**
     * PDF vystaveného dokladu (#1453): uložený neměnný soubor (PDF/A-3 s ISDOC), který vznikl po vystavení.
     *
     * Čte ho uživatel firmy dokladu. Jméno souboru je tištěné číslo dokladu: `Content-Disposition` je
     * `inline; filename=2026000015.pdf`. PDF se renderuje na pozadí po vystavení a do té doby, než je uložené
     * a zkontrolované, vrací 404 stejně jako koncept nebo doklad, který ve firmě není: u vystaveného dokladu to
     * znamená, že se PDF ještě připravuje.
     *
     * @throws NotFoundHttpException
     */
    public function __invoke(string $company, string $document): StreamedResponse
    {
        // Stejná 404 jako cizí firma (`company`), ať odpověď neprozradí, jestli doklad existuje.
        $pdf = $this->pdf->read(Actor::tradesman(strtolower($company), UserContext::active()), strtolower($document)) ?? throw new NotFoundHttpException;

        return self::stream($pdf);
    }

    /** Odpověď s uloženým PDF dokladu; stream souboru zavře. Sdílí ji stažení PDF z portálu (#278). */
    public static function stream(RenderedPdfFile $pdf): StreamedResponse
    {
        return response()->stream(function () use ($pdf): void {
            try {
                fpassthru($pdf->stream);
            } finally {
                fclose($pdf->stream);
            }
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $pdf->name),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
