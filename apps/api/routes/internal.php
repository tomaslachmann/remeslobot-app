<?php

use App\Http\Controllers\Voice\OpenCallController;
use App\Http\Controllers\Voice\SpeechSpendController;
use App\Http\Middleware\Internal\VerifyVoiceService;
use App\Http\Middleware\Internal\VerifyVoiceSignature;
use Illuminate\Support\Facades\Route;

// Volání mezi službami uvnitř sítě. Mimo `routes/api.php`: ta je veřejná a generuje se z ní klient mobilu,
// Požadavek na provoz (#119): veřejná proxy nesmí `/internal/*` pouštět ven; v repu to nic nehlídá,
// cestu chrání jen tajemství služby. Bez limitu požadavků: počítal by se v databázové cache a při jejím
// výpadku by výkaz skončil 500 dřív, než ho převezme fronta nebo alarm.
Route::post('/internal/speech-spend', SpeechSpendController::class)
    ->middleware(VerifyVoiceService::class)->name('internal.speech-spend');

// Telefon (#255): kontrakt v `packages/contracts/phone`, každý požadavek nese podpis služby voice.
Route::prefix('/internal/phone')->middleware(VerifyVoiceSignature::class)->name('internal.phone.')->group(function (): void {
    Route::post('/calls', OpenCallController::class)->name('calls.open');
});
