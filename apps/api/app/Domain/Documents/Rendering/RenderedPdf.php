<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Files\Files;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Uložené PDF vystaveného dokladu pro uživatele firmy (#1453). Čte se jen hotový render z `document_renders`
 * přes {@see Files::read()}, takže platí jeho hranice: člen firmy dokladu, soubor hotový a zkontrolovaný.
 * Při čtení se nic nerenderuje. Doklad bez hotového renderu (PDF se připravuje), koncept i cizí doklad
 * jsou stejně „nenalezeno“. Jméno souboru je tištěné číslo dokladu, stejné jako v PDF ({@see IssuedPayment}).
 */
final readonly class RenderedPdf
{
    public function __construct(private Files $files) {}

    /** `null`, když PDF není (zatím) k přečtení. */
    public function read(Actor $reader, string $documentId): ?RenderedPdfFile
    {
        $company = $reader->companyId;
        $render = $company === null || ! Str::isUuid($documentId) ? null : CompanyContext::run($company, function () use ($documentId): ?array {
            $fileId = DB::table('document_renders')->where('document_id', $documentId)->value('file_id');

            return is_string($fileId) ? [$fileId, IssuedPayment::of(Document::query()->findOrFail($documentId))->documentNumber] : null;
        });
        if ($render === null) {
            return null;
        }
        try {
            $stream = $this->files->read($reader, $render[0]);
        } catch (ModelNotFoundException) {
            return null;
        }

        return new RenderedPdfFile($stream, $render[1].'.pdf');
    }
}
