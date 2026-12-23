<?php

use App\Http\Controllers\CustomerPortal\CustomerPortalController;
use App\Http\Controllers\CustomerPortal\PortalStepController;
use App\Http\Controllers\Exports\SharedPackController;
use App\Http\Controllers\Storefront\StorefrontController;
use App\Http\Controllers\Storefront\StorefrontLiveController;
use App\Http\Middleware\Input\RequireValidUtf8;
use App\Http\Middleware\Privacy\KeepUrlPrivate;
use App\Http\RateLimits;
use Illuminate\Support\Facades\Route;

// Stav výlohy pro gateway je v kontraktu API, a tak má i jeho hranici vstupu (#920).
Route::get('/api/storefront/{slug}/live', StorefrontLiveController::class)
    ->middleware([RequireValidUtf8::class, 'throttle:'.RateLimits::STOREFRONT_LIVE, 'cache.headers:private;no_store'])->name('storefront.live');

// Portál zákazníka (#34): token z URL je jediné oprávnění. Bez skupiny `web`, portál nemá relaci ani cookie.
// Kroky (#35, dotaz #274) jdou POST na tutéž adresu bez CSRF; krok je ve skrytém poli, token jen v adrese.
// Hlavičky proti úniku URL jsou před `throttle`, takže je má i odpověď 429 a stránka chyby.
Route::get('/p/{token}', [CustomerPortalController::class, 'show'])->withoutMiddleware('web')
    ->middleware([KeepUrlPrivate::class, 'throttle:'.RateLimits::PORTAL])->name('portal.show');
Route::post('/p/{token}', [PortalStepController::class, 'step'])->withoutMiddleware('web')
    ->middleware([KeepUrlPrivate::class, 'throttle:'.RateLimits::PORTAL, 'throttle:'.RateLimits::PORTAL_STEP])->name('portal.step');

// Balík pro účetní z e-mailu (#1626): stejné hlavičky a limit jako portál, token v adrese je jediné oprávnění.
Route::get('/b/{token}', SharedPackController::class)->withoutMiddleware('web')
    ->middleware([KeepUrlPrivate::class, 'throttle:'.RateLimits::PORTAL])->name('exports.shared');

// Výloha je záložní trasa: `/{slug}` se zkouší až po všech ostatních, takže jednosegmentové
// trasy registrované později (`then:`, testy) nepřebírá.
Route::get('/{slug}', [StorefrontController::class, 'show'])->name('storefront.show')->fallback();
Route::post('/{slug}', [StorefrontController::class, 'send'])
    ->middleware('throttle:'.RateLimits::STOREFRONT_SEND)->name('storefront.send')->fallback();
