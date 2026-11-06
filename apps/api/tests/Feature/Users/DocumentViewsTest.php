<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Actions\UserInsert;
use Tests\Support\ApiContract;
use Tests\Support\Users\ReadableDocuments;
use Tests\Support\Users\SignIns;

/*
 * Zobrazení dokumentu k přečtení (#178): obrazovka registrace nabídne informaci o zpracování
 * údajů odkazem pod textem a uživatel si ji může otevřít. Registrace pošle nabídnuté znění
 * (`documents`) a zvlášť otevřené (`opened_documents`) a server u uživatele zapíše jméno,
 * verzi, otisk a jazyk znění s časem nabídnutí a otevření (zakladatel u #178: „Nabídnutou
 * verzi i otevření (Doporučeno)“), ne mezi souhlasy, a nic tím neblokuje. Otisky test počítá
 * ze souborů ({@see SignIns::reference()}).
 */

it('nabídnutá i otevřená informace o údajích se zapíše u uživatele se zněním a časy, ne mezi souhlasy', function () {
    $this->freezeSecond();
    $notice = ReadableDocuments::privacyNotice();

    $response = ReadableDocuments::register($this, [$notice], [$notice])->assertCreated();

    ApiContract::matches($response, 'POST', '/auth/{method}');
    $userId = $response->json('user_id');
    expect(ReadableDocuments::viewsOf($userId))->toBe([[
        'kind' => 'privacy_notice', 'version' => $notice['version'], 'content_hash' => $notice['hash'], 'language' => 'cs',
        'offered_at' => ReadableDocuments::databaseNow(), 'opened_at' => ReadableDocuments::databaseNow(),
    ]])
        ->and(UserContext::run($userId, fn () => DB::table('user_consents')->pluck('kind')->sort()->values()->all()))->toBe(['ai_assistant', 'terms']);
});

it('nabídnutou verzi zapíše každá registrace, i když ji uživatel neotevřel', function () {
    $this->freezeSecond();
    $notice = ReadableDocuments::privacyNotice();

    $response = ReadableDocuments::register($this, [$notice])->assertCreated();

    expect(ReadableDocuments::viewsOf($response->json('user_id')))->toBe([[
        'kind' => 'privacy_notice', 'version' => $notice['version'], 'content_hash' => $notice['hash'], 'language' => 'cs',
        'offered_at' => ReadableDocuments::databaseNow(), 'opened_at' => null,
    ]]);
});

it('registrace přijme nabídnuté dokumenty přesně tak, jak je endpoint vrátil', function () {
    $documents = $this->getJson('/api/legal-documents')->assertOk()->json('documents');
    $offered = array_map(fn (array $document) => array_intersect_key($document, array_flip(['name', 'version', 'hash'])), $documents);

    $response = ReadableDocuments::register($this, $offered)->assertCreated();

    expect(array_column(ReadableDocuments::viewsOf($response->json('user_id')), 'kind'))->toBe(array_column($documents, 'name'));
});

it('bez dokumentů registrace projde a nic se nezapíše', function () {
    $response = SignIns::phone($this, SignIns::freshPhone())->assertCreated();

    expect(ReadableDocuments::viewsOf($response->json('user_id')))->toBe([]);
});

it('registrace bez nabídnutého dokumentu projde a zůstane po ní varování se jménem dokumentu', function (Closure $opened) {
    Log::spy();

    $response = ReadableDocuments::register($this, [], $opened())->assertCreated();

    expect(array_column(ReadableDocuments::viewsOf($response->json('user_id')), 'offered_at'))->each->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['document' => 'privacy_notice']);
})->with([
    'bez dokumentů' => [fn () => []],
    'jen otevřený' => [fn () => [ReadableDocuments::privacyNotice()]],
]);

it('nabídnutý dokument varování o chybějícím nabídnutí nezanechá', function () {
    Log::spy();

    ReadableDocuments::register($this, [ReadableDocuments::privacyNotice()])->assertCreated();

    Log::shouldNotHaveReceived('warning', [Mockery::any(), ['document' => 'privacy_notice']]);
});

it('znění, které nesedí s žádným vydaným, registraci neblokuje, nezapíše se a zůstane po něm varování', function (Closure $change) {
    Log::spy();
    $wrong = $change(ReadableDocuments::privacyNotice());

    $response = ReadableDocuments::register($this, [$wrong], [$wrong])->assertCreated();

    expect(ReadableDocuments::viewsOf($response->json('user_id')))->toBe([]);
    Log::shouldHaveReceived('warning')->twice()->withArgs(fn (string $message, array $context) => $context === ['document' => 'privacy_notice', 'version' => $wrong['version']]);
})->with([
    'neznámá verze' => [fn (array $notice) => ['version' => '2026-11-02.1'] + $notice],
    'otisk jiného znění' => [fn (array $notice) => ['hash' => hash('sha256', 'jiné znění')] + $notice],
]);

it('dokument otevřený před vydáním nové verze se zapíše ve verzi, kterou uživatel viděl, nabídnutý zvlášť', function () {
    $this->freezeSecond();

    ReadableDocuments::withTwoVersions(function (LegalText $older, LegalText $current) {
        $response = ReadableDocuments::register($this,
            [['name' => 'test_document', ...SignIns::reference($current)]],
            [['name' => 'test_document', ...SignIns::reference($older)]],
        )->assertCreated();

        $views = array_filter(ReadableDocuments::viewsOf($response->json('user_id')), fn (array $view) => $view['kind'] === 'test_document');

        expect(array_values($views))->toBe([
            ['kind' => 'test_document', 'version' => '2026-11-03.1', 'content_hash' => $older->hash(), 'language' => 'cs', 'offered_at' => null, 'opened_at' => ReadableDocuments::databaseNow()],
            ['kind' => 'test_document', 'version' => '2026-11-04.1', 'content_hash' => $current->hash(), 'language' => 'cs', 'offered_at' => ReadableDocuments::databaseNow(), 'opened_at' => null],
        ]);
    });
});

it('tvar dokumentů hlídá validace: jen dokumenty k přečtení, každý jednou, otisk podle tvaru', function (string $list, Closure $documents, string $field) {
    $given = $documents(ReadableDocuments::privacyNotice());

    ReadableDocuments::register($this, $list === 'documents' ? $given : [], $list === 'opened_documents' ? $given : [])
        ->assertStatus(422)->assertJsonValidationErrors(["{$list}.{$field}"]);
})->with(['documents', 'opened_documents'])->with([
    'souhlas není dokument k přečtení' => [fn (array $notice) => [['name' => 'terms'] + $notice], '0.name'],
    'texty obrazovky nejsou dokument k přečtení' => [fn (array $notice) => [['name' => 'registration_texts'] + $notice], '0.name'],
    'dokument dvakrát' => [fn (array $notice) => [$notice, $notice], '0.name'],
    'otisk velkými písmeny' => [fn (array $notice) => [['hash' => strtoupper($notice['hash'])] + $notice], '0.hash'],
    'bez verze' => [fn (array $notice) => [array_diff_key($notice, ['version' => true])], '0.version'],
]);

it('existující uživatel se přihlásí s dokumenty, zobrazení se zapisuje jen při registraci', function () {
    $phone = SignIns::freshPhone();
    $userId = SignIns::phone($this, $phone)->assertCreated()->json('user_id');
    $this->travel(2)->minutes();

    ReadableDocuments::register($this, [ReadableDocuments::privacyNotice()], [ReadableDocuments::privacyNotice()], $phone)->assertOk();

    expect(ReadableDocuments::viewsOf($userId))->toBe([]);
});

it('uživatel vidí jen svá zobrazení', function () {
    $first = ReadableDocuments::register($this, [ReadableDocuments::privacyNotice()])->assertCreated()->json('user_id');
    $second = ReadableDocuments::register($this, [ReadableDocuments::privacyNotice()])->assertCreated()->json('user_id');

    expect(DB::table('user_document_views')->count())->toBe(0)
        ->and(UserContext::run($first, fn () => DB::table('user_document_views')->pluck('user_id')->all()))->toBe([$first])
        ->and(UserContext::run($second, fn () => DB::table('user_document_views')->pluck('user_id')->all()))->toBe([$second]);
});

it('databáze zobrazení bez platného znění nebo bez nabídnutí i otevření nepřijme', function (array $row) {
    $userId = (string) app(AccessTokens::class)->userId(SignIns::newUser($this));

    $insert = fn () => app(Actions::class)->run(Actor::user($userId), new UserInsert('user_document_views', [
        'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => 'privacy_notice', 'version' => '2026-11-03.1',
        'content_hash' => hash('sha256', 'znění'), 'language' => 'cs', 'offered_at' => now(), ...$row,
    ]));

    expect($insert)->toThrow(QueryException::class, 'user_document_views_text_check');
})->with([
    'verze jiného tvaru' => [['version' => '2026-11']],
    'otisk jiného tvaru' => [['content_hash' => str_repeat('X', 64)]],
    'jazyk jiného tvaru' => [['language' => 'CS']],
    'ani nabídnutí, ani otevření' => [['offered_at' => null, 'opened_at' => null]],
]);
