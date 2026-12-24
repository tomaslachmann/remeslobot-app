<?php

namespace App\Domain\Files\PersonErasure;

use App\Domain\Files\FilesServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Krok výmazu člověka pro soubory. Vlastní provider kvůli pořadí: {@see FilesServiceProvider} se registruje první, ale
 * krok musí běžet po krocích, které smažou zprávy a dokumenty a zahodí protokoly, a před krokem návrhů (`ErasureStepOrderTest`).
 */
final class FilesErasureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([FilesErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }
}
