<?php

use App\Domain\Files\FileRejected;
use Illuminate\Support\Facades\Route;

it('vrací odmítnutí souboru jako 422 se stabilním kódem', function () {
    Route::get('/file-rejection-test', fn () => throw new FileRejected(FileRejected::TOO_LARGE, 'Soubor je příliš velký.'));
    $this->getJson('/file-rejection-test')->assertStatus(422)->assertJsonPath('code', FileRejected::TOO_LARGE);
});
