<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\ReadableDocument;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Akce\UserInsert;
use Tests\Support\Kontrakt;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/*
 * Zobrazení dokumentu k přečtení (#178): obrazovka registrace nabídne informaci o zpracování
 * údajů odkazem pod textem a uživatel si ji může otevřít. Registrace pošle nabídnuté znění
 * (`documents`) a zvlášť otevřené (`opened_documents`) a server u uživatele zapíše jméno,
 * verzi, otisk a jazyk znění s časem nabídnutí a otevření (zakladatel u #178: „Nabídnutou
 * verzi i otevření (Doporučeno)“), ne mezi souhlasy, a nic tím neblokuje. Otisky test počítá
 * ze souborů ({@see SignIns::reference()}).
 */

/**
 * Registrace telefonem se souhlasy, nabídnutými a otevřenými dokumenty (jak je pošle mobil).
 *
 * @param  list<array<string, mixed>>  $offered
 * @param  list<array<string, mixed>>  $opened
 * @return TestResponse<Response>
 */
function registerOffering(TestCase $test, array $offered, array $opened = [], ?string $phone = null): TestResponse
{
    $phone ??= SignIns::freshPhone();
    SignIns::requestCode($test, $phone)->assertStatus(202);

    return $test->postJson('/api/auth/phone', [
        'phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device(),
        ...SignIns::acceptance(), 'documents' => $offered, 'opened_documents' => $opened,
    ]);
}

/** @return array<string, mixed> informace o údajích v aktuálním znění, jak ji pošle mobil */
function privacyNotice(): array
{
    return ['name' => 'privacy_notice', ...SignIns::reference(app(LegalDocuments::class)->get('privacy_notice')->current())];
}

/** @return list<array<string, mixed>> zapsaná zobrazení uživatele (pod jeho RLS) */
function documentViewsOf(string $userId): array
{
    return UserContext::run($userId, fn () => DB::table('user_document_views')->orderBy('kind')->orderBy('version')
        ->get(['kind', 'version', 'content_hash', 'language', 'offered_at', 'opened_at'])->map(fn (object $row) => (array) $row)->all());
}

/** Čas, jak ho vrátí databáze. */
function databaseNow(): string
{
    return (string) DB::scalar('select ?::timestamptz::text', [now()->toIso8601String()]);
}

/** Dočasně registrovaný dokument k přečtení se zněními `2026-11-03.1` a `2026-11-04.1` (aktuální). */
function withTwoVersions(Closure $run): void
{
    $directory = sys_get_temp_dir().'/legal-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents("{$directory}/2026-11-03.1.cs.md", "# Zkušební dokument\n");
    file_put_contents("{$directory}/2026-11-04.1.cs.md", "# Zkušební dokument, nové znění\n");
    $extra = new class($directory) implements ReadableDocument
    {
        public function __construct(private string $directory) {}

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
            return LegalText::of($this->directory, '2026-11-04.1');
        }
    };
    app()->instance(LegalDocuments::class, new LegalDocuments([...app(LegalDocuments::class)->all(), $extra]));

    try {
        $run(LegalText::of($directory, '2026-11-03.1'), LegalText::of($directory, '2026-11-04.1'));
    } finally {
        array_map(unlink(...), glob("{$directory}/*") ?: []);
        rmdir($directory);
    }
}

it('nabídnutá i otevřená informace o údajích se zapíše u uživatele se zněním a časy, ne mezi souhlasy', function () {
    $this->freezeSecond();
    $notice = privacyNotice();

    $response = registerOffering($this, [$notice], [$notice])->assertCreated();

    Kontrakt::odpovida($response, 'POST', '/auth/{method}');
    $userId = $response->json('user_id');
    expect(documentViewsOf($userId))->toBe([[
        'kind' => 'privacy_notice', 'version' => $notice['version'], 'content_hash' => $notice['hash'], 'language' => 'cs',
        'offered_at' => databaseNow(), 'opened_at' => databaseNow(),
    ]])
        ->and(UserContext::run($userId, fn () => DB::table('user_consents')->pluck('kind')->sort()->values()->all()))->toBe(['ai_assistant', 'terms']);
});

it('nabídnutou verzi zapíše každá registrace, i když ji uživatel neotevřel', function () {
    $this->freezeSecond();
    $notice = privacyNotice();

    $response = registerOffering($this, [$notice])->assertCreated();

    expect(documentViewsOf($response->json('user_id')))->toBe([[
        'kind' => 'privacy_notice', 'version' => $notice['version'], 'content_hash' => $notice['hash'], 'language' => 'cs',
        'offered_at' => databaseNow(), 'opened_at' => null,
    ]]);
});

it('registrace přijme nabídnuté dokumenty přesně tak, jak je endpoint vrátil', function () {
    $documents = $this->getJson('/api/legal-documents')->assertOk()->json('documents');
    $offered = array_map(fn (array $document) => array_intersect_key($document, array_flip(['name', 'version', 'hash'])), $documents);

    $response = registerOffering($this, $offered)->assertCreated();

    expect(array_column(documentViewsOf($response->json('user_id')), 'kind'))->toBe(array_column($documents, 'name'));
});

it('bez dokumentů registrace projde a nic se nezapíše', function () {
    $response = SignIns::phone($this, SignIns::freshPhone())->assertCreated();

    expect(documentViewsOf($response->json('user_id')))->toBe([]);
});

it('registrace bez nabídnutého dokumentu projde a zůstane po ní varování se jménem dokumentu', function (Closure $opened) {
    Log::spy();

    $response = registerOffering($this, [], $opened())->assertCreated();

    expect(array_column(documentViewsOf($response->json('user_id')), 'offered_at'))->each->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['document' => 'privacy_notice']);
})->with([
    'bez dokumentů' => [fn () => []],
    'jen otevřený' => [fn () => [privacyNotice()]],
]);

it('nabídnutý dokument varování o chybějícím nabídnutí nezanechá', function () {
    Log::spy();

    registerOffering($this, [privacyNotice()])->assertCreated();

    Log::shouldNotHaveReceived('warning', [Mockery::any(), ['document' => 'privacy_notice']]);
});

it('znění, které nesedí s žádným vydaným, registraci neblokuje, nezapíše se a zůstane po něm varování', function (Closure $change) {
    Log::spy();
    $wrong = $change(privacyNotice());

    $response = registerOffering($this, [$wrong], [$wrong])->assertCreated();

    expect(documentViewsOf($response->json('user_id')))->toBe([]);
    Log::shouldHaveReceived('warning')->twice()->withArgs(fn (string $message, array $context) => $context === ['document' => 'privacy_notice', 'version' => $wrong['version']]);
})->with([
    'neznámá verze' => [fn (array $notice) => ['version' => '2026-11-02.1'] + $notice],
    'otisk jiného znění' => [fn (array $notice) => ['hash' => hash('sha256', 'jiné znění')] + $notice],
]);

it('dokument otevřený před vydáním nové verze se zapíše ve verzi, kterou uživatel viděl, nabídnutý zvlášť', function () {
    $this->freezeSecond();

    withTwoVersions(function (LegalText $older, LegalText $current) {
        $response = registerOffering($this,
            [['name' => 'test_document', ...SignIns::reference($current)]],
            [['name' => 'test_document', ...SignIns::reference($older)]],
        )->assertCreated();

        $views = array_filter(documentViewsOf($response->json('user_id')), fn (array $view) => $view['kind'] === 'test_document');

        expect(array_values($views))->toBe([
            ['kind' => 'test_document', 'version' => '2026-11-03.1', 'content_hash' => $older->hash(), 'language' => 'cs', 'offered_at' => null, 'opened_at' => databaseNow()],
            ['kind' => 'test_document', 'version' => '2026-11-04.1', 'content_hash' => $current->hash(), 'language' => 'cs', 'offered_at' => databaseNow(), 'opened_at' => null],
        ]);
    });
});

it('tvar dokumentů hlídá validace: jen dokumenty k přečtení, každý jednou, otisk podle tvaru', function (string $list, Closure $documents, string $field) {
    $given = $documents(privacyNotice());

    registerOffering($this, $list === 'documents' ? $given : [], $list === 'opened_documents' ? $given : [])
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

    registerOffering($this, [privacyNotice()], [privacyNotice()], $phone)->assertOk();

    expect(documentViewsOf($userId))->toBe([]);
});

it('uživatel vidí jen svá zobrazení', function () {
    $first = registerOffering($this, [privacyNotice()])->assertCreated()->json('user_id');
    $second = registerOffering($this, [privacyNotice()])->assertCreated()->json('user_id');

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
