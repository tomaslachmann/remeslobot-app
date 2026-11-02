<?php

namespace App\Http\Requests;

/** Přihlašovací údaje všech způsobů přihlášení; každý způsob si vezme svoje. */
final class CredentialsRules
{
    public const array RULES = [
        // Telefon a kód z SMS.
        'phone' => ['sometimes', 'string', 'max:32'],
        'code' => ['sometimes', 'string', 'max:16'],
        // ID token z Apple nebo Google.
        'id_token' => ['sometimes', 'string', 'max:8192'],
    ];
}
