<?php

use Dedoc\Scramble\Generator;
use Illuminate\Support\Facades\Route;
use Tests\Support\Contract\ActionRejectedEndpoint;
use Tests\Support\Contract\RejectedEndpoint;
use Tests\Support\Kontrakt;
use Tests\Support\Users\SignIns;

it('dokumentuje odmítnutí a validaci přihlášení i vyžádání kódu podle skutečné odpovědi', function () {
    $phone = SignIns::requestCode($this, 'zavolej mi')->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
    Kontrakt::odpovida($phone, 'POST', '/auth/phone/code');
    $invalid = $this->postJson('/api/auth/phone/code', [])->assertUnprocessable()->assertJsonValidationErrors('phone');
    Kontrakt::odpovida($invalid, 'POST', '/auth/phone/code');

    $phoneNumber = SignIns::freshPhone();
    SignIns::requestCode($this, $phoneNumber)->assertStatus(202);
    $wrongCode = SignIns::lastCode($phoneNumber) === '000000' ? '111111' : '000000';
    $wrong = SignIns::withCode($this, $phoneNumber, $wrongCode)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    Kontrakt::odpovida($wrong, 'POST', '/auth/{method}');
    $validation = $this->postJson('/api/auth/phone', [])->assertUnprocessable();
    Kontrakt::odpovida($validation, 'POST', '/auth/{method}');
});

it('nový endpoint s výjimkou Rejection dostane sdílené schéma automaticky i bez validace', function () {
    Route::post('/api/test-rejection', RejectedEndpoint::class);
    $document = app(Generator::class)();
    $schema = $document['paths']['/test-rejection']['post']['responses']['422']['content']['application/json']['schema'];
    expect($schema)->toBe(['$ref' => '#/components/schemas/Rejection']);
    $response = $this->postJson('/api/test-rejection')->assertStatus(422)->assertJsonPath('code', 'example_rejected');
    $file = tempnam(sys_get_temp_dir(), 'rejection-contract-');
    try {
        file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR));
        Kontrakt::odpovida($response, 'POST', '/test-rejection', $file);
    } finally {
        unlink($file);
    }
});

it('dokumentuje i odmítnutí vrácené z výsledku akce bez propagované výjimky', function () {
    Route::post('/api/test-action-rejection', ActionRejectedEndpoint::class);
    $document = app(Generator::class)();
    $schema = $document['paths']['/test-action-rejection']['post']['responses']['422']['content']['application/json']['schema'];
    expect($schema)->toBe(['$ref' => '#/components/schemas/Rejection']);
    $response = $this->postJson('/api/test-action-rejection')->assertStatus(422)->assertJsonPath('code', 'action_rejected');
    $file = tempnam(sys_get_temp_dir(), 'action-rejection-contract-');
    try {
        file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR));
        Kontrakt::odpovida($response, 'POST', '/test-action-rejection', $file);
    } finally {
        unlink($file);
    }
});
