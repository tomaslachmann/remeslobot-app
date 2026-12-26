<?php

use App\Http\Controllers\Voice\SpeechSpendController;
use App\Http\Middleware\Internal\VerifyVoiceService;
use Illuminate\Support\Facades\Route;

// Volání mezi službami uvnitř sítě. Mimo `routes/api.php`: ta je veřejná a generuje se z ní klient mobilu,
// `/internal/*` veřejná proxy nepouští. Bez limitu požadavků: počítal by se v databázové cache a při jejím
// výpadku by výkaz skončil 500 dřív, než ho převezme fronta nebo alarm.
Route::post('/internal/speech-spend', SpeechSpendController::class)
    ->middleware(VerifyVoiceService::class)->name('internal.speech-spend');
