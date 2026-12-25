<?php

namespace App\Domain\Assistant\PersonErasure\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Assistant\PersonErasure\DerivedTextErasureStep;
use App\Domain\Assistant\PersonErasure\EraseTurnLog;
use App\Domain\Assistant\PersonErasure\StepTextsErasureStep;
use App\Domain\Conversation\Kinds\Erased\ConversationErasureStep;
use App\Domain\Events\EventLog;
use App\Domain\Files\FileRejected;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Events\PersonErased;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;

/**
 * Dokončí výmaz člověka u tahů, které při něm běžely (#1569, ADR 0040): co zapsaly do rozhovoru a do deníku až po výmazu,
 * smažou tytéž kroky podle týchž faktů ({@see ConversationErasureStep}, {@see StepTextsErasureStep}). Tah, který začal po
 * výmazu, se nemění: patří mezi ně i odpověď, kterou Bára výmaz potvrzuje. Když něco zmizí, zmizí i shrnutí rozhovoru,
 * které to mohlo převzít.
 *
 * Volá ji jen systém po potvrzeném výmazu ({@see EraseTurnLog}); u nevymazaného člověka neudělá nic. Nový výmaz nezakládá,
 * proto má třídu rizika jako {@see ErasePerson}. Jde pustit opakovaně.
 */
final readonly class EraseLateEntries implements Action, AlwaysConfirm, CustomerNever
{
    public function __construct(public string $personId) {}

    /**
     * @throws FileRejected
     * @throws Rejection
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('not_system', 'Výmaz u běžících tahů dokončuje jen systém.');
        }
        $person = Person::query()->findOrFail($this->personId);
        $erased = app(EventLog::class)->latestOf(PersonErased::class, [$person->id])[$person->id] ?? null;
        if ($person->erased_at === null || $erased === null) {
            return ['entries' => 0];
        }
        $personIds = [$person->id, ...PersonMerge::mergedInto($person->id)];
        $started = new InvocationPeriod(until: $erased->id);
        $entries = app(ConversationErasureStep::class)->eraseLate($context, $personIds, $started);
        app(StepTextsErasureStep::class)->eraseLate($personIds, $started);
        if ($entries > 0) {
            app(DerivedTextErasureStep::class)->erase($context, $person, $personIds);
        }

        return ['entries' => $entries];
    }
}
