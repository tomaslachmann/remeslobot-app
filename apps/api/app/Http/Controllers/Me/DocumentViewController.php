<?php

namespace App\Http\Controllers\Me;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Users\Actions\RecordOpenedDocument;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Me\DocumentViewRequest;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Response;

final class DocumentViewController extends Controller
{
    /**
     * Zapíše, že si přihlášený uživatel otevřel dokument k přečtení (#342).
     *
     * Například informaci o zpracování údajů z účtu: jméno, verze a otisk znění, které aplikace
     * ukázala (`GET /legal-documents`, skupina `documents`). Server u uživatele zapíše svoje
     * hodnoty znění s časem otevření, mimo souhlasy; přijme i starší vydanou verzi. Opakované
     * otevření téhož znění jen posune čas otevření. Znění, které nesedí s žádným vydaným, je
     * odmítnutí `unknown_document_text`: aplikace má dokumenty načíst znovu.
     *
     * @throws Rejection
     */
    public function __invoke(DocumentViewRequest $request, Actions $actions): Response
    {
        $result = $actions->run(Actor::user(UserContext::active()), new RecordOpenedDocument(
            $request->string('name')->value(), $request->reference(),
        ), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            // Zápis otevření verzi nehlídá, takže neúspěch je vždy odmítnutí (422), nikdy 409.
            throw ActionFailure::rejection($result);
        }

        return response()->noContent();
    }
}
