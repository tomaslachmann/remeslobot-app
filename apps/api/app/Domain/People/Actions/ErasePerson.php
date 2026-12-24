<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\ErasureLedger\ErasureLedger;
use App\Domain\People\ErasureLedger\RepeatErasures;
use App\Domain\People\Events\PersonErased;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use Carbon\CarbonImmutable;

/**
 * Vymaže osobní údaje člověka (#296, ADR 0040, čl. 17 GDPR). Je to nevratné. Co o člověku drží jiné domény, smažou
 * kroky výmazu ({@see ErasureStep}), každá doména svůj; jádro je projde všechny a podle domény se nevětví. Nakonec
 * samo smaže identifikátory a vyprázdní člověka i všechny, kteří se do něj sloučili ({@see Person::erase()}).
 *
 * Zůstane kostra bez osobních údajů (`erased_at`, druh, role, „mluvím jen já“ a zákaz kontaktu): odkazují na ni
 * zakázky, doklady a log událostí. Vystavené doklady nesou vlastní otisk odběratele a výmaz je nemění. Všechno běží
 * v jedné transakci, odmítnutí kroku vrátí celý výmaz.
 *
 * Zámky: identifikátory, člověk `FOR UPDATE` (čeká i na souběžné vložení, které na něj odkazuje cizím klíčem), pak
 * sloučení do něj v pořadí podle ID; pak zámky kroků, které musí jít před ostatními
 * ({@see LocksBeforeErasure}); zbylé zámky berou kroky samy. Zápis, který na člověka čekal, se odmítne
 * kódem `person_erased` ({@see UnmergedPerson}); projde jen oprava jeho vystaveného dokladu, která jeho údaje nezapisuje
 * (dobropis, #297). Opakovaný výmaz nic nezmění (`erased: false`).
 *
 * Provede ho řemeslník (kartou #1568) nebo systém; parťák ho jen navrhne a zákazník nikdy. Odmítnutí:
 * `tradesman_only`, `person_merged` a odmítnutí kroků.
 *
 * Musí běžet mimo `UserContext` jednoho člena, jako v exekutoru schválených karet: krok kontaktů prochází všechny členy
 * firmy a na data kolegy by nedosáhl, takže by skončil výjimkou a nevymazalo by se nic.
 *
 * ID vymazaného i sloučených zapíše do {@see ErasureLedger}, aby šel výmaz zopakovat po obnově ze zálohy
 * ({@see RepeatErasures}).
 *
 * Návrhy člověka stáhne a vyprázdní krok návrhů (`ProposalsErasureStep`, díl C). Akci volá schválená karta
 * výmazu přes {@see EraseSignedPerson} (#1568) a opakování po obnově ze zálohy.
 */
final readonly class ErasePerson implements Action, AlwaysConfirm, ConcernsCustomer, CustomerNever
{
    public function __construct(public string $personId) {}

    public function customerId(): string
    {
        return PersonCustomer::of($this->personId);
    }

    /**
     * @throws InvalidIdentifier
     * @throws Rejection
     */
    public function handle(ActionContext $context): array
    {
        if (! in_array($context->actor->kind, [ActorKind::Tradesman, ActorKind::System], true)) {
            throw new Rejection('tradesman_only', 'Údaje člověka maže jen řemeslník.');
        }
        self::lockIdentifiers($context, AggregateLookup::find(Person::class, $this->personId));
        $person = UnmergedPerson::lockForErasure($this->personId);
        if ($person->erased_at !== null) {
            return ['person_id' => $person->id, 'erased' => false, 'version' => $person->version];
        }
        // Pod zámkem člověka se do něj už nikdo nesloučí, seznam je konečný.
        $merged = Person::query()->whereKey(PersonMerge::mergedInto($person->id))->orderBy('id')->lockForUpdate()->get()->all();
        $personIds = [$person->id, ...array_values(array_map(fn (Person $from) => $from->id, $merged))];

        $steps = app(ErasureSteps::class)->all();
        foreach ($steps as $step) {
            if ($step instanceof LocksBeforeErasure) {
                $step->lock($context, $personIds);
            }
        }
        foreach ($steps as $step) {
            $step->erase($context, $person, $personIds);
        }

        $now = CarbonImmutable::now();
        foreach ([$person, ...$merged] as $erased) {
            foreach ($erased->identifiers()->orderBy('id')->get() as $identifier) {
                PersonRecords::removeIdentifier($context, $erased, $identifier);
            }
            $erased->erase($now);
            AggregateVersion::advance($erased, $erased->version);
        }
        ErasureLedger::record($person->company_id, $personIds, $now);
        $context->record(PersonErased::class, $person->id);

        return ['person_id' => $person->id, 'erased' => true, 'version' => $person->version];
    }

    /**
     * Zámky identifikátorů jdou před zámkem člověka, jako u ostatních akcí modulu ({@see PersonRecords}).
     *
     * @throws InvalidIdentifier
     */
    private static function lockIdentifiers(ActionContext $context, Person $person): void
    {
        $types = app(IdentifierTypes::class);
        $identifiers = [];
        foreach ($person->identifiers()->get() as $identifier) {
            $identifiers[] = $types->identify($identifier->type, $identifier->value_normalized);
        }
        PersonRecords::lockIdentifiers($context, $identifiers);
    }
}
