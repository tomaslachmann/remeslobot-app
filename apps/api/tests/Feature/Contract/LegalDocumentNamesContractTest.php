<?php

use App\Domain\Users\Consents\Consent;
use App\Domain\Users\Consents\Consents;
use App\Domain\Users\Consents\RegistrationDocuments;
use App\Domain\Users\LegalDocuments\LegalDocument;
use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\ReadableDocument;
use Dedoc\Scramble\Generator;

/*
 * Jména souhlasů a dokumentů k přečtení v `GET /legal-documents` jsou v kontraktu výčtem
 * z registru, stejným jako v požadavku přihlášení (#336). Mobil je tak pošle zpět bez přetypování.
 */

/**
 * Výčty jmen ve vygenerovaném kontraktu: odpověď `GET /legal-documents` a požadavek přihlášení.
 *
 * @return array<string, mixed>
 */
function legalDocumentNameEnums(): array
{
    $document = app(Generator::class)();
    $schemas = $document['components']['schemas'];
    $response = $document['paths']['/legal-documents']['get']['responses'][200]['content']['application/json']['schema']['properties'];
    $signIn = $schemas['SignInRequest']['properties'];

    expect($response['consents']['items'])->toBe(['$ref' => '#/components/schemas/ConsentResource'])
        ->and($response['documents']['items'])->toBe(['$ref' => '#/components/schemas/ReadableDocumentResource']);

    return [
        'consents' => $schemas['ConsentResource']['properties']['name']['enum'],
        'consent fields' => $schemas['RegistrationScreenTextsResource']['properties']['consents']['items']['properties']['name']['enum'],
        'documents' => $schemas['ReadableDocumentResource']['properties']['name']['enum'],
        'sign-in consents' => $signIn['consents']['items']['properties']['name']['enum'],
        'sign-in documents' => $signIn['documents']['items']['properties']['name']['enum'],
        'sign-in opened documents' => $signIn['opened_documents']['items']['properties']['name']['enum'],
    ];
}

it('jména souhlasů a dokumentů k přečtení v odpovědi mají stejný výčet z registru jako požadavek přihlášení', function () {
    $consents = app(Consents::class)->names();
    $documents = app(RegistrationDocuments::class)->otherNames();

    expect(legalDocumentNameEnums())->toBe([
        'consents' => $consents,
        'consent fields' => $consents,
        'documents' => $documents,
        'sign-in consents' => $consents,
        'sign-in documents' => $documents,
        'sign-in opened documents' => $documents,
    ])->and($consents)->toBe(['terms', 'ai_assistant'])
        ->and($documents)->toBe(['privacy_notice']);
});

it('nový souhlas a dokument k přečtení v registru jsou ve výčtu odpovědi i požadavku bez změny kontraktu v kódu', function () {
    $consents = app(Consents::class);
    $consent = new class($consents->all()[0]) implements Consent
    {
        public function __construct(private Consent $like) {}

        public function name(): string
        {
            return 'test_consent';
        }

        public function current(): LegalText
        {
            return $this->like->current();
        }
    };
    $privacy = app(LegalDocuments::class)->get('privacy_notice');
    $document = new class($privacy) implements ReadableDocument
    {
        public function __construct(private LegalDocument $like) {}

        public function name(): string
        {
            return 'test_document';
        }

        public function title(): string
        {
            return 'Zkušební dokument';
        }

        public function current(): LegalText
        {
            return $this->like->current();
        }
    };
    $this->app->instance(Consents::class, new Consents([...$consents->all(), $consent]));
    $this->app->instance(LegalDocuments::class, new LegalDocuments([...app(LegalDocuments::class)->all(), $consent, $document]));

    $consentNames = ['terms', 'ai_assistant', 'test_consent'];
    $documentNames = ['privacy_notice', 'test_document'];

    expect(legalDocumentNameEnums())->toBe([
        'consents' => $consentNames,
        'consent fields' => $consentNames,
        'documents' => $documentNames,
        'sign-in consents' => $consentNames,
        'sign-in documents' => $documentNames,
        'sign-in opened documents' => $documentNames,
    ]);
});
