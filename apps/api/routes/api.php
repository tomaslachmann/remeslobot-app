<?php

use App\Domain\Users\Methods\SignInMethods;
use App\Http\Controllers\Auth\NonceController;
use App\Http\Controllers\Auth\PhoneCodeController;
use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\SignOutController;
use App\Http\Controllers\Company\BusinessRegisterController;
use App\Http\Controllers\Company\CompanyDetailsController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\MyIdentityController;
use App\Http\RateLimits;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('health');

// Limity přihlášení běží před middlewarem `user`, tedy mimo transakci požadavku (#13).
$methods = app(SignInMethods::class)->names();
Route::post('/auth/phone/code', PhoneCodeController::class)->middleware('throttle:'.RateLimits::SIGN_IN_CODE)->name('auth.phone.code');
Route::post('/auth/nonce', NonceController::class)->middleware('throttle:'.RateLimits::SIGN_IN)->name('auth.nonce');
Route::post('/auth/{method}', SignInController::class)->whereIn('method', $methods)->middleware('throttle:'.RateLimits::SIGN_IN)->name('auth.sign-in');
Route::post('/me/identities/{method}', MyIdentityController::class)->whereIn('method', $methods)
    ->middleware(['throttle:'.RateLimits::SIGN_IN, 'user'])->name('me.identities');

Route::middleware('user')->group(function () {
    Route::delete('/auth/token', SignOutController::class)->name('auth.sign-out');
    Route::get('/me', MeController::class)->name('me');
    Route::put('/devices/{device}', DeviceController::class)->whereUuid('device')->name('devices.update');

    Route::middleware('company')->group(function () {
        Route::get('/companies/{company}', [CompanyController::class, 'show'])->whereUuid('company')->name('companies.show');
        // Registr firem a údaje firmy (#74), pro obrazovky i seznámení (#75).
        Route::get('/companies/{company}/business-register', BusinessRegisterController::class)->whereUuid('company')
            ->middleware('throttle:'.RateLimits::BUSINESS_REGISTER)->name('companies.business-register');
        Route::get('/companies/{company}/details', [CompanyDetailsController::class, 'show'])->whereUuid('company')->name('companies.details.show');
        Route::put('/companies/{company}/details', [CompanyDetailsController::class, 'update'])->whereUuid('company')->name('companies.details.update');
        Route::put('/companies/{company}/details/from-register', [CompanyDetailsController::class, 'fromRegister'])->whereUuid('company')
            ->middleware('throttle:'.RateLimits::BUSINESS_REGISTER)->name('companies.details.from-register');
    });
});
