<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/** Kroky výmazu člověka nad daty parťáka ({@see ErasureStep}, #298). Nový krok je nový modul tady a řádek v seznamu. */
final class AssistantErasureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([TurnLogErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }
}
