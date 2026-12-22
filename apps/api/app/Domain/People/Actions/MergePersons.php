<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\People\Events\PersonsMerged;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Merge\MergeSteps;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Merge\SummarizesMerge;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;

/**
 * Sloučí dva záznamy téhož člověka (#1110, #240): `$fromPersonId` se sloučí do `$intoPersonId`.
 * Shodu kód nehádá a sloučení vždy potvrzuje řemeslník: parťák ho jen navrhne a zákazník ho
 * neprovede nikdy ({@see AlwaysConfirm}, {@see CustomerNever}). Starý záznam zůstane a vede z něj
 * přesměrování ({@see PersonMerge}). Co na člověka odkazuje, převedou kroky sloučení
 * ({@see MergeStep}), každá doména svůj; jádro je projde všechny a podle domény se nevětví.
 *
 * Zámky: sdílený zámek nastavení odchozích zpráv, pak oba lidé v pořadí podle ID (stejné pořadí
 * jako přiřazení místnosti, #477). Ze dvou souběžných sloučení téhož člověka projde první, druhé
 * po zámku uvidí sloučení a skončí odmítnutím `person_already_merged`.
 * Odmítnutí: `tradesman_only`, `same_person`, `person_already_merged`, `person_erased`, a odmítnutí kroků. Výsledek nese i shrnutí
 * kroků ({@see SummarizesMerge}): nezodpovězené zprávy sloučeného `unanswered_ids`, jako přiřazení místnosti.
 */
final readonly class MergePersons implements Action, AlwaysConfirm, ConcernsCustomer, CustomerNever
{
    public function __construct(
        public string $fromPersonId,
        public string $intoPersonId,
    ) {}

    /** Zákazník sloučení je výsledný člověk, stejně jako u přiřazení místnosti. */
    public function customerId(): string
    {
        return PersonCustomer::of($this->intoPersonId);
    }

    /**
     * @throws Rejection
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new Rejection('tradesman_only', 'Lidi slučuje jen řemeslník.');
        }
        // Cizí nebo neexistující člověk je 404 dřív, než akce cokoli zamkne.
        $fromId = AggregateLookup::find(Person::class, $this->fromPersonId)->id;
        $intoId = AggregateLookup::find(Person::class, $this->intoPersonId)->id;
        if ($fromId === $intoId) {
            throw new Rejection('same_person', 'Člověka nejde sloučit se sebou samým.');
        }

        OutboundSettingsLock::shared($context);
        $locked = self::lockInOrder($fromId, $intoId);
        [$from, $into] = [$locked[$fromId], $locked[$intoId]];
        if (PersonMerge::anyMerged($fromId, $intoId)) {
            throw new Rejection('person_already_merged', 'Jeden z lidí už je sloučený.');
        }
        UnmergedPerson::refuseErased($from);
        UnmergedPerson::refuseErased($into);

        $steps = app(MergeSteps::class)->all();
        // Co řemeslník o sloučeném potřebuje vědět (nezodpovězené zprávy), se čte před přesunem (#1113).
        $summary = [];
        foreach ($steps as $step) {
            $summary = $step instanceof SummarizesMerge ? [...$summary, ...$step->summary($from, $into)] : $summary;
        }
        // Řádek sloučení vzniká před kroky: krok na něj smí odkázat jako na původ (dohody, #1111).
        PersonMerge::query()->create(['from_person_id' => $fromId, 'into_person_id' => $intoId, 'merged_by' => $context->actor->id]);
        foreach ($steps as $step) {
            $step->merge($context, $from, $into);
        }
        AggregateVersion::advance($from, $from->version);
        AggregateVersion::advance($into, $into->version);
        $context->record(PersonsMerged::class, $intoId, ['from_person_id' => $fromId]);

        return [...$summary, 'person_id' => $intoId, 'merged_person_id' => $fromId, 'version' => $into->version];
    }

    /**
     * @return array<string, Person> zamčení lidé podle ID
     */
    private static function lockInOrder(string ...$ids): array
    {
        sort($ids, SORT_STRING);
        $locked = [];
        foreach ($ids as $id) {
            $locked[$id] = LockedAggregate::find(Person::class, $id);
        }

        return $locked;
    }
}
