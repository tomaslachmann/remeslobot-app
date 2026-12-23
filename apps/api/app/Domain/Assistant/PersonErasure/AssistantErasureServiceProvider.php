<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Kroky výmazu člověka nad daty parťáka ({@see ErasureStep}, #298). Nový krok je nový modul tady a řádek v seznamu; krok
 * nad daty jednoho režimu (podněty a rozhodnutí Hlídače) registruje jeho vlastní provider.
 */
final class AssistantErasureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([TurnLogErasureStep::class, DerivedTextErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }
}
