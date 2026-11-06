<?php

use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\RecordOpenedDocument;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Users\ReadableDocuments;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/*
 * Zobrazení dokumentu k přečtení po registraci (#342): přihlášený uživatel si informaci
 * o zpracování údajů otevře z aplikace (zakladatel: „V účtu/nastavení (Doporučeno)“) a u něj
 * se zapíše otevřené znění s časem, mimo souhlasy. Zapisuje se jen otevření; opakované otevření
 * téhož znění posune čas, druhý řádek ani chyba na unikátu nevznikne.
 */

/**
 * Přihlášený uživatel otevřel dokument, jak to pošle mobil.
 *
 * @param  array<string, mixed>  $document
 * @return TestResponse<Response>
 */
function openDocument(TestCase $test, string $token, array $document): TestResponse
{
    return $test->withToken($token)->postJson('/api/me/document-views', $document, IdempotencyKey::header());
}

/** @return array{0: string, 1: string} token a ID nového uživatele bez zapsaných zobrazení */
function signedInUser(TestCase $test): array
{
    $token = SignIns::newUser($test);

    return [$token, (string) app(AccessTokens::class)->userId($token)];
}

it('přihlášený uživatel si otevře informaci o údajích a zapíše se otevřené znění s časem, ne mezi souhlasy', function () {
    $this->freezeSecond();
    [$token, $userId] = signedInUser($this);
    $notice = ReadableDocuments::privacyNotice();

    $response = openDocument($this, $token, $notice)->assertNoContent();

    ApiContract::matches($response, 'POST', '/me/document-views');
    expect(ReadableDocuments::viewsOf($userId))->toBe([[
        'kind' => 'privacy_notice', 'version' => $notice['version'], 'content_hash' => $notice['hash'], 'language' => 'cs',
        'offered_at' => null, 'opened_at' => ReadableDocuments::databaseNow(),
    ]])
        ->and(UserContext::run($userId, fn () => DB::table('user_consents')->pluck('kind')->sort()->values()->all()))->toBe(['ai_assistant', 'terms'])
        ->and(UserContext::run($userId, fn () => DB::table('user_action_invocations')->where('command_type', RecordOpenedDocument::class)->pluck('outcome')->all()))->toBe(['ok']);
});

it('otevře přesně dokument, jak ho vrátil endpoint dokumentů', function () {
    [$token, $userId] = signedInUser($this);
    $document = $this->getJson('/api/legal-documents')->assertOk()->json('documents.0');

    openDocument($this, $token, array_intersect_key($document, array_flip(['name', 'version', 'hash'])))->assertNoContent();

    expect(array_column(ReadableDocuments::viewsOf($userId), 'kind'))->toBe([$document['name']]);
});

it('opakované otevření téhož znění posune čas otevření, druhý řádek nevznikne a nabídnutí z registrace zůstane', function () {
    $this->freezeSecond();
    $notice = ReadableDocuments::privacyNotice();
    $registered = ReadableDocuments::register($this, [$notice], [$notice])->assertCreated();
    $registeredAt = ReadableDocuments::databaseNow();
    $this->travel(5)->minutes();

    openDocument($this, $registered->json('token'), $notice)->assertNoContent();
    $this->travel(1)->day();
    openDocument($this, $registered->json('token'), $notice)->assertNoContent();

    expect(ReadableDocuments::viewsOf($registered->json('user_id')))->toBe([[
        'kind' => 'privacy_notice', 'version' => $notice['version'], 'content_hash' => $notice['hash'], 'language' => 'cs',
        'offered_at' => $registeredAt, 'opened_at' => ReadableDocuments::databaseNow(),
    ]]);
});

it('starší vydané znění se zapíše ve verzi, kterou uživatel viděl, vedle aktuálního', function () {
    $this->freezeSecond();
    [$token, $userId] = signedInUser($this);

    ReadableDocuments::withTwoVersions(function (LegalText $older, LegalText $current) use ($token, $userId) {
        openDocument($this, $token, ['name' => 'test_document', ...SignIns::reference($older)])->assertNoContent();
        openDocument($this, $token, ['name' => 'test_document', ...SignIns::reference($current)])->assertNoContent();

        expect(ReadableDocuments::viewsOf($userId))->toBe([
            ['kind' => 'test_document', 'version' => '2026-11-03.1', 'content_hash' => $older->hash(), 'language' => 'cs', 'offered_at' => null, 'opened_at' => ReadableDocuments::databaseNow()],
            ['kind' => 'test_document', 'version' => '2026-11-04.1', 'content_hash' => $current->hash(), 'language' => 'cs', 'offered_at' => null, 'opened_at' => ReadableDocuments::databaseNow()],
        ]);
    });
});

it('znění, které nesedí s žádným vydaným, je odmítnutí unknown_document_text a nic se nezapíše', function (Closure $change) {
    [$token, $userId] = signedInUser($this);
    $wrong = $change(ReadableDocuments::privacyNotice());

    $response = openDocument($this, $token, $wrong)->assertStatus(422)->assertJsonPath('code', 'unknown_document_text');

    ApiContract::matches($response, 'POST', '/me/document-views');
    expect(ReadableDocuments::viewsOf($userId))->toBe([]);
})->with([
    'neznámá verze' => [fn (array $notice) => ['version' => '2026-11-02.1'] + $notice],
    'otisk jiného znění' => [fn (array $notice) => ['hash' => hash('sha256', 'jiné znění')] + $notice],
]);

it('tvar hlídá validace: jen dokument k přečtení, verze a otisk podle tvaru', function (Closure $document, string $field) {
    [$token] = signedInUser($this);

    $response = openDocument($this, $token, $document(ReadableDocuments::privacyNotice()))
        ->assertStatus(422)->assertJsonValidationErrors([$field]);

    ApiContract::matches($response, 'POST', '/me/document-views');
})->with([
    'souhlas není dokument k přečtení' => [fn (array $notice) => ['name' => 'terms'] + $notice, 'name'],
    'texty obrazovky nejsou dokument k přečtení' => [fn (array $notice) => ['name' => 'registration_texts'] + $notice, 'name'],
    'neznámý dokument' => [fn (array $notice) => ['name' => 'unknown'] + $notice, 'name'],
    'otisk velkými písmeny' => [fn (array $notice) => ['hash' => strtoupper($notice['hash'])] + $notice, 'hash'],
    'bez verze' => [fn (array $notice) => array_diff_key($notice, ['version' => true]), 'version'],
]);

it('bez přihlášení nejde nic zapsat', function () {
    $this->postJson('/api/me/document-views', ReadableDocuments::privacyNotice(), IdempotencyKey::header())->assertUnauthorized();
});

it('otevření se zapíše jen u toho, kdo dokument otevřel', function () {
    [$first, $firstId] = signedInUser($this);
    [, $secondId] = signedInUser($this);

    openDocument($this, $first, ReadableDocuments::privacyNotice())->assertNoContent();

    expect(array_column(ReadableDocuments::viewsOf($firstId), 'kind'))->toBe(['privacy_notice'])
        ->and(ReadableDocuments::viewsOf($secondId))->toBe([]);
});
