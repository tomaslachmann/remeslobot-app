<?php

namespace App\Http\Controllers\Contacts;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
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
     * Normalizace odpovídá serverovému registru IdentifierTypes; region čísel bez předvolby je `phone_region` ze stavu synchronizace.
     */
    public function key(Contacts $contacts): JsonResponse
    {
        return response()->json(['key_hex' => $contacts->ownKey(), 'algorithm' => 'HMAC-SHA256'])
            ->header('Cache-Control', 'no-store, private');
    }

    /** Stav synchronizace člena a telefonní region firmy, podle kterého telefon převádí čísla bez předvolby na E.164. */
    public function state(Contacts $contacts): JsonResponse
    {
        $state = $contacts->ownState();

        return response()->json([
            /** @var 'all'|'limited'|'none' */
            'access' => $state['access'],
            'version' => (int) $state['version'],
            'phone_region' => Company::current()->phone_region,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Rozdíly kontaktů: jen 64 malých hex znaků HMAC, nikdy čísla ani jména.
     * `none` smaže všechny hashe a historické vstupy synchronizace tohoto člena.
     * Přechod all -> limited vyprázdní starý seznam; added musí obsahovat celý sdílený výběr.
     * Při 409 načti stav a pošli celý aktuální seznam s reset=true a novým klíčem idempotence.
     *
     * Bez povoleného přístupu ke kontaktům (`access-grants/contacts` není `granted`) vrátí `all` i `limited` 422
     * `contacts_access_required` a z dávky nezůstane nic: znovu ji neposílej, dokud člen přístup nepovolí. `none` projde vždy.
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

    /**
     * Výslovně označí vlastní kontakt jako soukromý, nebo označení zruší.
     * HMAC má stejný klíč jako synchronizace; číslo z kontaktů, u kterého firma nikoho nevede, je soukromé i bez označení.
     * Zrušení označení takové číslo pracovním neudělá: u další zprávy z něj se parťák zeptá, jestli je to zákazník.
     *
     * Opakování se stejným `Idempotency-Key` po pozdější synchronizaci kontaktů vrátí 422
     * `idempotency_key_reused`: změna už proběhla (vstup se vyprázdnil), telefon jen načte stav.
     *
     * @throws Rejection
     */
    public function privacy(Request $request, Actions $actions, string $company): JsonResponse
    {
        /** @var array{hmac: string, private: bool} $input */
        $input = $request->validate([
            'hmac' => ['required', 'string', ContactKeys::HASH_RULE],
            'private' => ['required', 'boolean'],
        ]);
        $result = $actions->run(Actor::tradesman($company, UserContext::active()), new SetContactPrivacy($input['hmac'], $input['private']), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }
        /** @var array{private: bool, version: int} $data */
        $data = $result->data;

        return response()->json(['private' => (bool) $data['private'], 'version' => (int) $data['version']]);
    }

    /**
     * Jednorázové otázky přihlášeného člena; čísla ani hashe kolegů se nevracejí.
     *
     * @response array{questions: list<array{person_id: string}>}
     */
    public function questions(Contacts $contacts): JsonResponse
    {
        $questions = array_map(fn (array $question): array => ['person_id' => $question['person_id']], $contacts->pendingQuestions());

        return response()->json(['questions' => $questions])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Je soukromý člověk současně zákazník? true = pro práci, false = soukromý i jako zákazník.
     * Odpověď platí pro člověka (všechna jeho čísla), otázka se už neopakuje.
     *
     * Opakování se stejným `Idempotency-Key` po pozdější synchronizaci kontaktů vrátí 422
     * `idempotency_key_reused`: změna už proběhla (vstup se vyprázdnil), telefon jen načte stav.
     *
     * @throws Rejection
     */
    public function answer(Request $request, Actions $actions, string $company, string $person): JsonResponse
    {
        /** @var array{use_for_work: bool} $input */
        $input = $request->validate(['use_for_work' => ['required', 'boolean']]);
        $result = $actions->run(Actor::tradesman($company, UserContext::active()), new ResolveContactConflict(UserContext::active(), $person, $input['use_for_work']), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return response()->json(['use_for_work' => (bool) $input['use_for_work']]);
    }
}
