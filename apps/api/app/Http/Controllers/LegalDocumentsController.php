<?php

namespace App\Http\Controllers;

use App\Domain\Users\LegalDocuments\RegistrationDocuments;
use App\Http\Resources\LegalDocumentResource;
use Illuminate\Http\JsonResponse;

final class LegalDocumentsController extends Controller
{
    /**
     * Aktuální právní dokumenty k registraci.
     *
     * Povinné souhlasy (`consents`), texty obrazovky registrace (`registration_texts`) a ostatní
     * dokumenty k přečtení (`documents`, například informace o zpracování údajů), každý
     * s verzí, jazykem, otiskem a zněním. Registrace (`POST /auth/{method}`) pošle ke každému
     * souhlasu jeho `name`, `version` a `hash` a k textům obrazovky jejich `version` a `hash`;
     * když se mezitím znění změní, dostane `consents_outdated` a má dokumenty načíst znovu.
     * Veřejné, bez přihlášení.
     */
    public function __invoke(RegistrationDocuments $documents): JsonResponse
    {
        return response()->json([
            'consents' => LegalDocumentResource::collection($documents->consents()),
            'registration_texts' => new LegalDocumentResource($documents->registrationScreen()),
            'documents' => LegalDocumentResource::collection($documents->others()),
        ]);
    }
}
