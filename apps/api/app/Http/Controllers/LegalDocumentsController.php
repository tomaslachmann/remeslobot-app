<?php

namespace App\Http\Controllers;

use App\Domain\Users\Consents\RegistrationDocuments;
use App\Http\Resources\LegalDocumentResource;
use App\Http\Resources\ReadableDocumentResource;
use App\Http\Resources\RegistrationTextsResource;
use Illuminate\Http\JsonResponse;

final class LegalDocumentsController extends Controller
{
    /**
     * Aktuální právní dokumenty k registraci.
     *
     * Povinné souhlasy (`consents`), texty obrazovky registrace (`registration_texts`) a ostatní
     * dokumenty k přečtení (`documents`, například informace o zpracování údajů), každý
     * s verzí, jazykem, otiskem a zněním. Texty obrazovky jsou navíc rozložené na sekce
     * (`registration_texts.sections`): nadpis, vysvětlení, políčko ke každému souhlasu podle
     * jména, informace pod políčky a tlačítko. Dokumenty k přečtení mají navíc `title`, text
     * odkazu, který je otevře (pod informací pod políčky). Registrace (`POST /auth/{method}`)
     * pošle ke každému souhlasu jeho `name`, `version` a `hash` a k textům obrazovky jejich
     * `version` a `hash`; když se mezitím znění změní, dostane `consents_outdated` a má dokumenty
     * načíst znovu. Nabídnuté dokumenty k přečtení pošle v `documents` a otevřené v
     * `opened_documents`, oba ve tvaru jako souhlasy.
     * Veřejné, bez přihlášení.
     */
    public function __invoke(RegistrationDocuments $documents): JsonResponse
    {
        return response()->json([
            'consents' => LegalDocumentResource::collection($documents->consents()),
            'registration_texts' => new RegistrationTextsResource($documents->registrationScreen(), $documents->screenTexts()),
            'documents' => ReadableDocumentResource::collection($documents->others()),
        ]);
    }
}
