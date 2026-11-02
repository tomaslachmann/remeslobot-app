<?php

use App\Domain\Users\Methods\SignInMethods;
use App\Http\Controllers\Auth\PhoneCodeController;
use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\SignOutController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\MyIdentityController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('health');

$methods = app(SignInMethods::class)->names();
Route::post('/auth/phone/code', PhoneCodeController::class)->name('auth.phone.code');
Route::post('/auth/{method}', SignInController::class)->whereIn('method', $methods)->name('auth.sign-in');

Route::middleware('user')->group(function () use ($methods) {
    Route::delete('/auth/token', SignOutController::class)->name('auth.sign-out');
    Route::get('/me', MeController::class)->name('me');
    Route::post('/me/identities/{method}', MyIdentityController::class)->whereIn('method', $methods)->name('me.identities');
    Route::put('/devices/{device}', DeviceController::class)->whereUuid('device')->name('devices.update');

    Route::middleware('company')->group(function () {
        Route::get('/companies/{company}', [CompanyController::class, 'show'])->whereUuid('company')->name('companies.show');
    });
});
