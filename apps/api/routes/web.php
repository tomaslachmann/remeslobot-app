<?php

use App\Http\Controllers\Storefront\StorefrontController;
use Illuminate\Support\Facades\Route;

Route::get('/{slug}', [StorefrontController::class, 'show'])->name('storefront.show');
Route::post('/{slug}', [StorefrontController::class, 'send'])->name('storefront.send');
