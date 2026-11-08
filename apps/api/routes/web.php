<?php

use App\Http\Controllers\Storefront\StorefrontController;
use Illuminate\Support\Facades\Route;

// Výloha je záložní trasa: `/{slug}` se zkouší až po všech ostatních, takže jednosegmentové
// trasy registrované později (`then:`, testy) nepřebírá.
Route::get('/{slug}', [StorefrontController::class, 'show'])->name('storefront.show')->fallback();
Route::post('/{slug}', [StorefrontController::class, 'send'])->name('storefront.send')->fallback();
