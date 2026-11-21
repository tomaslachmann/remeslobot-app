<?php

namespace App\Http\Controllers\Contacts;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ContactController extends Controller
{
    /**
     * Odvozený klíč pouze přihlášeného člena této firmy.
     * Telefon dekóduje hex na 32 bajtů a počítá HMAC-SHA256 nad UTF-8 E.164.
     * Normalizace odpovídá serverovému registru IdentifierTypes (region firmy, výchozí CZ).
     */
    public function key(Contacts $contacts): JsonResponse
    {
        return response()->json(['key_hex' => $contacts->ownKey(), 'algorithm' => 'HMAC-SHA256'])
            ->header('Cache-Control', 'no-store, private');
    }

    public function state(Contacts $contacts): JsonResponse
    {
        $state = $contacts->ownState();

        return response()->json([
            /** @var 'all'|'limited'|'none' */
            'access' => $state['access'],
            'version' => (int) $state['version'],
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Rozdíly kontaktů: jen 64 malých hex znaků HMAC, nikdy čísla ani jména.
     * `none` smaže všechny hashe a historické vstupy synchronizace tohoto člena.
     * Přechod all -> limited vyprázdní starý seznam; added musí obsahovat celý sdílený výběr.
     * Při 409 načti stav a pošli celý aktuální seznam s reset=true a novým klíčem idempotence.
     *
     * @throws Rejection
     */
    public function sync(Request $request, Actions $actions, string $company): JsonResponse
    {
        /** @var array{access: string, added: list<string>, removed: list<string>, version: int, reset?: bool} $input */
        $input = $request->validate([
            'access' => ['required', 'string', Rule::in(SyncContacts::ACCESS)],
            'added' => ['present', 'array', 'list', 'max:10000'],
            'added.*' => ['required', 'string', ContactKeys::HASH_RULE],
            'removed' => ['present', 'array', 'list', 'max:10000'],
            'removed.*' => ['required', 'string', ContactKeys::HASH_RULE],
            'version' => ['required', 'integer', 'min:0'],
            'reset' => ['sometimes', 'boolean'],
        ]);
        $action = new SyncContacts($input['access'], $input['added'], $input['removed'], $input['version'], $input['reset'] ?? false);
        $result = $actions->run(Actor::tradesman($company, UserContext::active()), $action, RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            return ActionFailure::from($action, $result);
        }

        /** @var array{access: 'all'|'limited'|'none', version: int} $data */
        $data = $result->data;

        return response()->json([
            /** @var 'all'|'limited'|'none' */
            'access' => $data['access'],
            'version' => (int) $data['version'],
        ]);
    }
}
