<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Assistant\PersonErasure\EraseTurnLog;
use App\Domain\Events\EventLog;
use App\Domain\People\Erasure\ErasesLateWrites;
use App\Domain\People\Erasure\ErasureSteps;
use App\Domain\People\ErasureLedger\ErasureLedger;
use App\Domain\People\Events\PersonErased;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use Carbon\CarbonImmutable;

/**
 * Dokončí výmaz člověka u tahů Báry, které při něm běžely (#1569, ADR 0040): co zapsaly až po výmazu, smažou kroky výmazu
 * podle týchž faktů ({@see ErasesLateWrites}). Tah, který začal po výmazu, se nemění: patří mezi ně i odpověď, kterou Bára
 * výmaz potvrzuje.
 *
 * Volá ji jen systém po potvrzeném výmazu ({@see EraseTurnLog}); u nevymazaného člověka neudělá nic. Nový výmaz nezakládá,
 * proto má třídu rizika jako {@see ErasePerson}. Jde pustit opakovaně, každé puštění má v {@see ErasureLedger} svůj řádek.
 */
final readonly class EraseLateWrites implements Action, AlwaysConfirm, ConcernsCustomer, CustomerNever
{
    public function __construct(public string $personId) {}

    public function customerId(): string
    {
        return PersonCustomer::of($this->personId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('not_system', 'Výmaz u běžících tahů dokončuje jen systém.');
        }
        $person = Person::query()->findOrFail($this->personId);
        $erased = app(EventLog::class)->latestOf(PersonErased::class, [$person->id])[$person->id] ?? null;
        if ($person->erased_at === null || $erased === null) {
            return ['person_id' => $person->id];
        }
        $personIds = [$person->id, ...PersonMerge::mergedInto($person->id)];
        foreach (app(ErasureSteps::class)->all() as $step) {
            if ($step instanceof ErasesLateWrites) {
                $step->eraseLate($context, $personIds, new InvocationPeriod(until: $erased->id));
            }
        }
        // Shrnutí a věta, které se skládají z pozdní odpovědi, se tím odmítnou stejně jako při výmazu.
        ErasureLedger::record($person->company_id, [$person->id], CarbonImmutable::now());

        return ['person_id' => $person->id];
    }
}
