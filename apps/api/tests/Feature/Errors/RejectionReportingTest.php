<?php

use App\Domain\Actions\Rejection;
use App\Domain\Files\FileRejected;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Users\ReadableDocuments;
use Tests\TestCase;

/*
 * Hlášení chyb (#356): odmítnutí s kódem (422) klient opraví, takže se nehlásí jako chyba a do
 * logu nepřidá `ERROR` se stackem. Neošetřená výjimka (500) se hlásí dál jako `error`. Mimo HTTP
 * se odmítnutí hlásí dál (BackgroundRejectionReportingTest).
 */

it('odmítnutí s kódem vrátí 422 a nehlásí se', function (Closure $reject, string $code) {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);
    Exceptions::fake();

    /** @var TestResponse<Response> $response */
    $response = $reject($this, $token, $company);

    $response->assertStatus(422)->assertJsonPath('code', $code);
    Exceptions::assertNothingReported();
})->with([
    'neplatné IČO (InvalidIco)' => [
        fn (TestCase $test, string $token, string $company) => CompanyDetailsApi::search($test, $token, $company, ['ico' => '12345678']),
        'invalid_ico',
    ],
    'neznámé znění dokumentu (Rejection)' => [
        fn (TestCase $test, string $token) => $test->withToken($token)->postJson('/api/me/document-views', ['hash' => hash('sha256', 'jiné znění')] + ReadableDocuments::privacyNotice(), IdempotencyKey::header()),
        'unknown_document_text',
    ],
    'obsazené ID záznamu (Rejection)' => [
        function (TestCase $test, string $token, string $company) {
            $entry = (string) Str::uuid7();
            $send = fn (string $text) => $test->withToken($token)->putJson("/api/companies/{$company}/conversation/messages/{$entry}", ['text' => $text]);
            $send('Zavolej Novákovi.')->assertOk();

            return $send('Zavolej Horákové.');
        },
        'entry_id_taken',
    ],
]);

it('po skončení požadavku se odmítnutí zase hlásí', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);
    Exceptions::fake();
    CompanyDetailsApi::search($this, $token, $company, ['ico' => '12345678'])->assertStatus(422);

    // Jako úloha po odeslání odpovědi nebo job ve stejném procesu: už mimo HTTP požadavek.
    report(new FileRejected(FileRejected::INVALID_SCAN, 'Kontrolovat lze jen dokončený soubor.'));

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(FileRejected::class);
});

it('odmítnutí v app()->terminating a defer() po odeslání odpovědi se hlásí', function () {
    Route::get('/api/test-after-response', function () {
        app()->terminating(fn () => report(new Rejection('in_terminating', 'Odmítnutí v terminating.')));
        defer(fn () => report(new Rejection('in_defer', 'Odmítnutí v defer.')));

        return response()->json(['ok' => true]);
    });
    Exceptions::fake();

    // Testovací klient po odpovědi ukončí požadavek jako server: pustí `defer()` i `terminating`.
    $this->getJson('/api/test-after-response')->assertOk();

    Exceptions::assertReportedCount(2);
    Exceptions::assertReported(fn (Rejection $error) => $error->reasonCode === 'in_terminating');
    Exceptions::assertReported(fn (Rejection $error) => $error->reasonCode === 'in_defer');
});

it('neošetřená výjimka vrátí 500 a hlásí se jako error', function () {
    Route::get('/api/test-unhandled', fn () => throw new RuntimeException('Neošetřená chyba v testu.'));
    Log::spy();

    $this->getJson('/api/test-unhandled')->assertStatus(500);

    Log::shouldHaveReceived('error')->withArgs(fn (mixed ...$args) => ($args[0] ?? null) === 'Neošetřená chyba v testu.'
        && is_array($args[1] ?? null) && ($args[1]['exception'] ?? null) instanceof RuntimeException)->once();
});
