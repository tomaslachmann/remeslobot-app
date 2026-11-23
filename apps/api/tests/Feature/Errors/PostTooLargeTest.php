<?php

use App\Domain\Files\Content\ContentPolicy;
use App\Domain\Files\FileRejected;
use Illuminate\Support\Facades\Route;

/*
 * Požadavek větší než `post_max_size` (Dockerfile: 26M, #504) odmítne framework dřív, než dojde
 * ke kontroleru. Klient dostane 413 s tvarem odmítnutí a kódem `file_too_large` jako u souboru
 * nad limitem obsahu, ne anglickou výjimku frameworku.
 */

it('požadavek nad limit těla vrátí 413 s odmítnutím file_too_large', function () {
    $reached = false;
    Route::put('/api/test-errors/upload', function () use (&$reached) {
        $reached = true;

        return response()->noContent();
    });

    $response = $this->call('PUT', '/api/test-errors/upload', server: [
        'CONTENT_LENGTH' => (string) (27 * 1024 * 1024), 'HTTP_ACCEPT' => 'application/json',
    ]);

    $response->assertStatus(413)->assertExactJson(['code' => FileRejected::TOO_LARGE, 'message' => 'Soubor překračuje povolenou velikost.']);
    expect($reached)->toBeFalse();
});

it('požadavek pod limitem těla projde až k routě', function () {
    Route::put('/api/test-errors/upload', fn () => response()->noContent());

    $this->call('PUT', '/api/test-errors/upload', server: ['CONTENT_LENGTH' => '1024', 'HTTP_ACCEPT' => 'application/json'])
        ->assertNoContent();
});

it('limity PHP pustí největší obrázek a tělo požadavku je větší než soubor (Dockerfile i CI)', function () {
    $upload = ini_parse_quantity((string) ini_get('upload_max_filesize'));
    $post = ini_parse_quantity((string) ini_get('post_max_size'));

    expect($upload)->toBeGreaterThanOrEqual(ContentPolicy::IMAGE_LIMIT)
        ->and($post)->toBeGreaterThan($upload);
});
