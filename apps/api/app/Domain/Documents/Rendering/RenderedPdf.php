<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Uložené PDF vystaveného dokladu pro uživatele firmy (#1453). Čte se jen hotový render z `document_renders`
 * přes {@see Files::read()}, takže platí jeho hranice: člen firmy dokladu, soubor hotový a zkontrolovaný.
 * Při čtení se nic nerenderuje. Doklad bez hotového renderu (PDF se připravuje), koncept i cizí doklad
 * jsou stejně „nenalezeno“.
 */
final readonly class RenderedPdf
{
    public function __construct(private Files $files) {}

    /** @return resource|null stream PDF, který volající zavře; `null`, když PDF není (zatím) k přečtení */
    public function read(Actor $reader, string $documentId): mixed
    {
        $company = $reader->companyId;
        $fileId = $company === null || ! Str::isUuid($documentId) ? null
            : CompanyContext::run($company, fn () => DB::table('document_renders')->where('document_id', $documentId)->value('file_id'));
        try {
            return is_string($fileId) ? $this->files->read($reader, $fileId) : null;
        } catch (ModelNotFoundException) {
            return null;
        }
    }
}
