<?php

use App\Http\Controllers\Storefront\StorefrontController;
use App\Http\Controllers\Storefront\StorefrontLiveController;
use App\Http\Middleware\Input\RequireValidUtf8;
use App\Http\RateLimits;
use Illuminate\Support\Facades\Route;

// Stav výlohy pro gateway je v kontraktu API, a tak má i jeho hranici vstupu (#920).
Route::get('/api/storefront/{slug}/live', StorefrontLiveController::class)
    ->middleware([RequireValidUtf8::class, 'throttle:'.RateLimits::STOREFRONT_LIVE, 'cache.headers:private;no_store'])->name('storefront.live');

// Výloha je záložní trasa: `/{slug}` se zkouší až po všech ostatních, takže jednosegmentové
// trasy registrované později (`then:`, testy) nepřebírá.
Route::get('/{slug}', [StorefrontController::class, 'show'])->name('storefront.show')->fallback();
Route::post('/{slug}', [StorefrontController::class, 'send'])
    ->middleware('throttle:'.RateLimits::STOREFRONT_SEND)->name('storefront.send')->fallback();
