<?php

namespace App\Http\Requests;

use App\Domain\Users\Consents\Consents;
use App\Domain\Users\Consents\GivenConsents;
use App\Domain\Users\DeviceInfo;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\TextReference;
use App\Domain\Users\Platform;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Přihlášení libovolným způsobem: údaje podle modulu způsobu ({@see CredentialsRules}),
 * zařízení, souhlasy a texty obrazovky registrace (povinné jen pro registraci nového uživatele).
 */
final class SignInRequest extends FormRequest
{
    private const string HASH_RULE = 'regex:/^'.LegalText::HASH_PATTERN.'$/';

    /**
     * Moje rozhodnutí (implementace): u souhlasů a textů registrace validace hlídá jen tvar
     * (jméno z registru, verze jako text, otisk podle {@see LegalText::HASH_PATTERN}); zda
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
            'device' => ['required', 'array'],
            'device.id' => ['required', 'uuid'],
            'device.platform' => ['required', Rule::enum(Platform::class)],
            // Jen nový uživatel: každý povinný souhlas jednou (jméno se nesmí opakovat), s verzí
            // a otiskem znění, které viděl (`GET /legal-documents`, #179). Jiné než aktuální znění
            // registrace odmítne (`consents_outdated`).
            'consents' => ['sometimes', 'array'],
            'consents.*' => ['required', 'array'],
            'consents.*.name' => ['required', 'string', 'distinct', Rule::in(app(Consents::class)->names())],
            'consents.*.version' => ['required', 'string', 'max:32'],
            'consents.*.hash' => ['required', 'string', self::HASH_RULE],
            /**
             * Jen nový uživatel: verze a otisk textů obrazovky registrace, u kterých souhlasy
             * odškrtl. Posílají se oba údaje.
             *
             * @var array{version: string, hash: string}
             */
            'registration_texts' => ['sometimes', 'array'],
            'registration_texts.version' => ['required_with:registration_texts', 'string', 'max:32'],
            'registration_texts.hash' => ['required_with:registration_texts', 'string', self::HASH_RULE],
        ];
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
        $consents = [];

        foreach ($given as $consent) {
            $consents[$consent['name']] = new TextReference($consent['version'], $consent['hash']);
        }

        return new GivenConsents(
            $consents,
            isset($screen['version'], $screen['hash']) ? new TextReference($screen['version'], $screen['hash']) : null,
        );
    }

    /** @return array<string, mixed> */
    public function credentials(): array
    {
        return CredentialsRules::credentials($this);
    }
}
