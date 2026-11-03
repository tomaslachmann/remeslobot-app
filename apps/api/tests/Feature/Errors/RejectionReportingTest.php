<?php

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Users\ReadableDocuments;
use Tests\TestCase;

/*
 * Hlášení chyb (#356): odmítnutí s kódem (422) klient opraví, takže se nehlásí jako chyba a do
 * logu nepřidá `ERROR` se stackem. Neošetřená výjimka (500) se hlásí dál jako `error`.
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
        fn (TestCase $test, string $token) => $test->withToken($token)->postJson('/api/me/document-views', ['hash' => hash('sha256', 'jiné znění')] + ReadableDocuments::privacyNotice()),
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

it('neošetřená výjimka vrátí 500 a hlásí se jako error', function () {
    Route::get('/api/test-unhandled', fn () => throw new RuntimeException('Neošetřená chyba v testu.'));
    Log::spy();

    $this->getJson('/api/test-unhandled')->assertStatus(500);

    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'Neošetřená chyba v testu.'
        && ($context['exception'] ?? null) instanceof RuntimeException)->once();
});
