<?php

namespace App\Http\Requests;

use App\Domain\Users\Consents\Consents;
use App\Domain\Users\Consents\GivenConsents;
use App\Domain\Users\Consents\RegistrationDocuments;
use App\Domain\Users\DeviceInfo;
use App\Domain\Users\DocumentViews\GivenDocuments;
use App\Domain\Users\Gender\AccountGender;
use App\Domain\Users\LegalDocuments\TextReference;
use App\Domain\Users\Platform;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Přihlášení libovolným způsobem: údaje podle modulu způsobu ({@see CredentialsRules}),
 * zařízení, souhlasy a texty obrazovky registrace (povinné jen pro registraci nového uživatele)
 * a nabídnuté a otevřené dokumenty k přečtení (nepovinné, jen pro registraci).
 */
final class SignInRequest extends FormRequest
{
    /**
     * Moje rozhodnutí (implementace): u souhlasů a textů registrace validace hlídá jen tvar
     * (jméno z registru, verze jako text, otisk, {@see TextReferenceRules}); zda
     * jde o aktuální znění, rozhoduje registrace.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...CredentialsRules::for($this),
            // Jméno posílá Apple jen při prvním přihlášení.
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            // Jen nový uživatel, u něj povinný (`gender_required`, #1062): rod, ve kterém se o něm mluví („řekla“, „řekl“).
            'gender' => ['sometimes', 'nullable', Rule::enum(AccountGender::class)],
            // Jen nový uživatel; u registrace telefonem povinný (`email_required`, #210). Tvar posoudí
            // registrace (`invalid_email`), přihlášení existujícího uživatele e-mail nečte.
            'email' => ['sometimes', 'nullable', 'string', 'max:254'],
            // Jen nový uživatel: doklad z `/auth/email/confirm` k témuž e-mailu. Jestli ho server žádá, určuje jeho
            // nastavení; bez platného dokladu pak vrátí `email_unverified`.
            'email_proof' => ['sometimes', 'nullable', 'string', 'max:255'],
            'device' => ['required', 'array'],
            'device.id' => ['required', 'uuid'],
            'device.platform' => ['required', Rule::enum(Platform::class)],
            // Jen nový uživatel: každý povinný souhlas jednou (jméno se nesmí opakovat), s verzí
            // a otiskem znění, které viděl (`GET /legal-documents`, #179). Jiné než aktuální znění
            // registrace odmítne (`consents_outdated`).
            'consents' => ['sometimes', 'array'],
            'consents.*' => ['required', 'array'],
            ...TextReferenceRules::of('consents.*.', app(Consents::class)->names(), distinct: true),
            /**
             * Jen nový uživatel: verze a otisk textů obrazovky registrace, u kterých souhlasy
             * odškrtl. Posílají se oba údaje.
             *
             * @var array{version: string, hash: string}
             */
            'registration_texts' => ['sometimes', 'array'],
            'registration_texts.version' => ['required_with:registration_texts', 'string', 'max:32'],
            'registration_texts.hash' => ['required_with:registration_texts', 'string', TextReferenceRules::HASH],
            // Jen nový uživatel, nepovinné (nic neblokují, #178): dokumenty ze skupiny `documents`
            // (`GET /legal-documents`), které obrazovka registrace nabídla odkazem, každý s verzí
            // a otiskem znění. Mobil pošle každý nabídnutý dokument; chybějící ani znění, které
            // nesedí s žádným vydaným, registraci neodmítne, jen se nezapíše.
            'documents' => ['sometimes', 'array'],
            ...$this->documentItemRules('documents'),
            // Jen nový uživatel, nepovinné (nic neblokují, #178): dokumenty ze skupiny `documents`
            // (`GET /legal-documents`), které si uživatel na obrazovce registrace otevřel, každý
            // s verzí a otiskem znění, které viděl. Znění, které nesedí s žádným vydaným, se jen nezapíše.
            'opened_documents' => ['sometimes', 'array'],
            ...$this->documentItemRules('opened_documents'),
        ];
    }

    /**
     * `name` je tu jméno člověka (od Apple), ne název firmy nebo dokumentu jako jinde v API.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => 'jméno', 'gender' => 'rod'];
    }

    public function origin(): SignInOrigin
    {
        return new SignInOrigin($this->ip(), $this->string('device.id')->value());
    }

    /** @throws SignInRejected */
    public function device(): DeviceInfo
    {
        return new DeviceInfo($this->string('device.id')->value(), $this->string('device.platform')->value());
    }

    public function consents(): GivenConsents
    {
        // Tvar ověřila pravidla výše; platnost znění posoudí registrace.
        /** @var list<array{name: string, version: string, hash: string}> $given */
        $given = $this->validated('consents', []);
        /** @var array{version?: string, hash?: string} $screen */
        $screen = $this->validated('registration_texts', []);
        /** @var list<array{name: string, version: string, hash: string}> $offered */
        $offered = $this->validated('documents', []);
        /** @var list<array{name: string, version: string, hash: string}> $opened */
        $opened = $this->validated('opened_documents', []);

        return new GivenConsents(
            self::byName($given),
            isset($screen['version'], $screen['hash']) ? new TextReference($screen['version'], $screen['hash']) : null,
            new GivenDocuments(self::byName($offered), self::byName($opened)),
        );
    }

    /**
     * Pravidla položek seznamu dokumentů k přečtení: každý jednou, jméno ze skupiny `documents`.
     * Klíč seznamu s popisem pro kontrakt zůstává v {@see rules()}, Scramble čte popis jen u něj.
     *
     * @return array<string, list<mixed>>
     */
    private function documentItemRules(string $field): array
    {
        return [
            "{$field}.*" => ['required', 'array'],
            ...TextReferenceRules::of("{$field}.*.", app(RegistrationDocuments::class)->otherNames(), distinct: true),
        ];
    }

    /**
     * @param  list<array{name: string, version: string, hash: string}>  $references
     * @return array<string, TextReference>
     */
    private static function byName(array $references): array
    {
        $byName = [];

        foreach ($references as $reference) {
            $byName[$reference['name']] = new TextReference($reference['version'], $reference['hash']);
        }

        return $byName;
    }

    /** @return array<string, mixed> */
    public function credentials(): array
    {
        return CredentialsRules::credentials($this);
    }
}
