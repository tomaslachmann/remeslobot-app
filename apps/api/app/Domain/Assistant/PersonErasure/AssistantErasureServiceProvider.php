<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Conversation\Kinds\Erased\ConversationErasureStep;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Výmaz člověka nad daty parťáka (#298): shrnutí a hledání maže krok výmazu {@see DerivedTextErasureStep} v jeho
 * transakci, deník po potvrzeném výmazu konzument {@see ErasedPersonLog}. Krok nad daty jednoho režimu (podněty
 * a rozhodnutí Hlídače) registruje jeho vlastní provider.
 *
 * Tady se registruje i krok rozhovoru řemeslníka s Bárou ({@see ConversationErasureStep}, #1569) a krok textů v deníku
 * ({@see StepTextsErasureStep}): karty vymazaného poznají podle značky, kterou jim dá krok návrhů, a musí proto běžet po něm (`ErasureStepOrderTest`); provider rozhovoru se
 * registruje dřív.
 */
final class AssistantErasureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([DerivedTextErasureStep::class, ConversationErasureStep::class, StepTextsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        $this->app->tag([ErasedPersonLog::class], EventsServiceProvider::CONSUMERS);
    }
}
