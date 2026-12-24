<?php

namespace App\Http\Controllers\Papers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Files\Content\ContentFormats;
use App\Domain\Papers\Formats\PaperFormat;
use App\Domain\Papers\Formats\PaperFormats;
use App\Domain\Papers\Pdf\RenderedPaperPdf;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Documents\DocumentPdfController;
use App\Support\Tenancy\UserContext;
use Dedoc\Scramble\Attributes\Response as ResponseContent;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Soubor dokumentu ve formátu, který vzniká jen na žádost (#2287); `format` je jméno z {@see PaperFormats::onRequest()}, třeba `docx`. */
final class PaperFileController extends Controller
{
    public function __construct(private readonly RenderedPaperPdf $files, private readonly PaperFormats $formats, private readonly ContentFormats $contents) {}

    /**
     * Soubor dokumentu ve formátu `format` (#2287): uložený soubor poslední verze
     *
     * Čte ho uživatel firmy dokumentu; `Content-Disposition` je `inline; filename=dokument-<id>.<format>`. Word (`docx`)
     * vzniká, až když o něj někdo požádá (`PUT` na stejnou adresu). Než je hotový, vrací 404 stejně jako dokument, který
     * ve firmě nikdy nebyl, a neznámý formát; PDF má vlastní adresu a tady je neznámé. Když se ho nepodařilo vytvořit ani po všech pokusech, je to odmítnutí
     * `paper_docx_failed` s větou pro řemeslníka; u zahozeného nebo smazaného dokumentu `paper_gone`.
     *
     * @throws NotFoundHttpException
     * @throws Rejection
     */
    #[ResponseContent(200, mediaType: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', type: 'string', format: 'binary')]
    public function show(string $company, string $paper, string $format): StreamedResponse
    {
        $known = $this->format($format);
        $file = $this->files->read(Actor::tradesman(strtolower($company), UserContext::active()), strtolower($paper), $known->name()) ?? throw new NotFoundHttpException;
        $response = DocumentPdfController::stream($file);
        $response->headers->set('Content-Type', $this->contents->get($known->name())->mime());

        return $response;
    }

    /**
     * Vyžádá soubor dokumentu ve formátu `format` (#2287)
     *
     * Soubor poslední verze se připraví na pozadí, stáhne ho `GET` na stejné adrese. Opakovaná žádost nic nezdvojí:
     * hotový soubor ani běžící přípravu nepustí znovu, neúspěšnou ano. Neznámý dokument i formát je 404 (i PDF,
     * to vzniká samo), zahozený nebo smazaný dokument odmítnutí `paper_gone`.
     *
     * @throws NotFoundHttpException
     * @throws Rejection
     */
    public function order(string $company, string $paper, string $format): Response
    {
        $ordered = $this->files->order(Actor::tradesman(strtolower($company), UserContext::active()), strtolower($paper), $this->format($format)->name());

        return $ordered ? response()->noContent() : throw new NotFoundHttpException;
    }

    private function format(string $name): PaperFormat
    {
        return $this->formats->onRequest()[$name] ?? throw new NotFoundHttpException;
    }
}
