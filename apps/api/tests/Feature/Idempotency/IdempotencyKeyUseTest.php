<?php

use App\Domain\Actions\Rejection;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\Support\Http\IdempotencyKey;

/*
 * Middleware `idempotent` hlídá i předání klíče (#414): routa za ním, jejíž kontroler klíč pro
 * `Actions::run` nevezme a odpoví úspěchem, je chyba kódu (500), ne tichý zápis bez ochrany proti
 * opakování. Odmítnutí dřív, než se zapisuje, klíč nepotřebuje.
 */

it('úspěšná odpověď kontroleru, který klíč nevzal, je chyba serveru a hlásí se', function () {
    Route::put('/api/test-ignores-key', fn () => response()->noContent())->middleware('idempotent');
    Log::spy();

    $this->putJson('/api/test-ignores-key', [], IdempotencyKey::header())->assertStatus(500);

    Log::shouldHaveReceived('error')->withArgs(fn (mixed ...$args) => ($args[1]['exception'] ?? null) instanceof LogicException
        && str_contains($args[1]['exception']->getMessage(), 'klíč požadavku nepředala'))->once();
});

it('kontroler, který klíč vezme, projde a odmítnutí před zápisem klíč nepotřebuje', function () {
    Route::put('/api/test-takes-key', fn (Request $request) => response()->json(['key' => RequireIdempotencyKey::key($request)]))->middleware('idempotent');
    Route::put('/api/test-rejects-early', fn () => throw new Rejection('owner_required', 'Jen vlastník.'))->middleware('idempotent');

    $this->putJson('/api/test-takes-key', [], IdempotencyKey::header('019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e70'))
        ->assertOk()->assertExactJson(['key' => '019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e70']);
    $this->putJson('/api/test-rejects-early', [], IdempotencyKey::header())->assertUnprocessable()->assertJsonPath('code', 'owner_required');
});

it('stream převezme klíč před vrácením odpovědi, ne až při odesílání', function () {
    Route::put('/api/test-stream-key-before', function (Request $request) {
        $key = RequireIdempotencyKey::key($request);

        return response()->stream(fn () => print ($key));
    })->middleware('idempotent');
    Route::put('/api/test-stream-key-late', fn (Request $request) => response()->stream(fn () => print (RequireIdempotencyKey::key($request))))
        ->middleware('idempotent');

    $this->putJson('/api/test-stream-key-before', [], IdempotencyKey::header('019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e70'))
        ->assertOk()->assertStreamedContent('019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e70');
    $this->putJson('/api/test-stream-key-late', [], IdempotencyKey::header())->assertStatus(500);
});
