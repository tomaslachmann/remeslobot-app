<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskClasses;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage\CorrectsMessageClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount\RelayedDiscountClaim;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Risk\ApprovedRiskTable;
use Tests\Support\Risk\ChangeOwnRules;
use Tests\Support\Risk\ChangePriceList;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\GiveDiscount;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RiskActions;

/*
 * Třídy rizika (#212) přes šev akcí a hranic: rozhodnutí za běhu (`RiskPolicy`) a odmítnutí
 * v `Actions::run`. Schválená tabulka brány je {@see ApprovedRiskTable}; zařazení typů akcí do
 * tříd hlídá `RiskClassListTest`.
 */

it('rozhodnutí každé třídy odpovídá schválené tabulce pro každého aktéra, bez povolení i s ním', function (bool $granted) {
    GrantedAreas::install($granted);
    $classes = app(RiskClasses::class);

    expect($classes->names())->toEqualCanonicalizing(array_keys(ApprovedRiskTable::rows()));

    foreach (ApprovedRiskTable::rows() as $class => $row) {
        foreach (ApprovedRiskTable::actors() as $label => $actor) {
            $verdict = $classes->get($class)->decide($actor, fn () => GrantedAreas::$granted)->verdict;

            expect($verdict)->toBe($row[$label][(int) $granted], "{$class} / {$label}");
        }
    }
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('přísnost verdiktů je pevné pořadí: proveď < proveď a oznam < navrhni < odmítni', function () {
    expect(array_map(fn (Verdict $verdict) => $verdict->severity(), [Verdict::Execute, Verdict::ExecuteAndNotify, Verdict::Propose, Verdict::Reject]))
        ->toBe([0, 1, 2, 3]);
});

it('povolení s rozsahem: jen pro jednoho zákazníka platí u něj, ne u jiného ani bez zákazníka', function () {
    GrantedAreas::install(true, onlyFor: 'person-a');
    $policy = app(RiskPolicy::class);
    $assistant = Actor::assistantFor(ApprovedRiskTable::COMPANY, ApprovedRiskTable::USER);

    expect($policy->decideFor($assistant, CommitToCustomer::class, [new Target(Person::ref('person-a'), Relation::Subject)])->verdict)->toBe(Verdict::ExecuteAndNotify)
        ->and($policy->decideFor($assistant, CommitToCustomer::class, [new Target(Person::ref('person-b'), Relation::Subject)])->verdict)->toBe(Verdict::Propose)
        ->and($policy->decideFor($assistant, CommitToCustomer::class, [])->verdict)->toBe(Verdict::Propose)
        ->and(GrantedAreas::$scopes)->toBe(['person-a', 'person-b', null]);
});

it('třída, která rozhodnutí převezme od jiné, ho hlásí svým jménem', function () {
    GrantedAreas::install();

    expect(app(RiskClasses::class)->get('free_for_user')->decide(Actor::assistant(ApprovedRiskTable::COMPANY), fn () => false)->riskClass)->toBe('free_for_user');
});

it('odmítnutí v Actions::run se povolení oblasti neptá', function () {
    GrantedAreas::install(true);

    expect(app(RiskPolicy::class)->refusal(Actor::assistantFor(ApprovedRiskTable::COMPANY, ApprovedRiskTable::USER), CommitToCustomer::class))->toBeNull()
        ->and(GrantedAreas::$asked)->toBe([]);
});

it('typ bez třídy rizika je chyba nasazení, ne tichá výchozí třída', function () {
    $untyped = new class implements Action
    {
        public function handle(ActionContext $context): array
        {
            return [];
        }
    };

    expect(fn () => app(RiskPolicy::class)->decideFor(Actor::assistant(ApprovedRiskTable::COMPANY), $untyped::class, []))->toThrow(LogicException::class, 'nedeklaruje třídu rizika');
});

it('každý verdikt třídy rizika má modul rozhodnutí brány a každý nástroj parťáka i druh tvrzení odvozenou třídu', function () {
    foreach (Verdict::cases() as $verdict) {
        expect(app(GateDecisions::class)->find($verdict->value))->not->toBeNull($verdict->value);
    }
    foreach (app(TurnTools::class)->all() as $tool) {
        expect(app(RiskClasses::class)->of($tool->riskType()))->not->toBe([], $tool->name());
    }
    // Druh bez třídy by brána (#625) odmítla výjimkou u každé odpovědi s tímto tvrzením.
    expect(app(ClaimKinds::class)->names())->toContain('price', 'info', 'public_profile');
    foreach (app(ClaimKinds::class)->all() as $kind) {
        expect(app(RiskClasses::class)->of($kind->riskType()))->not->toBe([], $kind->name());
    }
});

it('povolení oblasti se brána ptá, jen když na něm záleží', function () {
    GrantedAreas::install();
    $policy = app(RiskPolicy::class);

    $policy->decideFor(Actor::tradesman(ApprovedRiskTable::COMPANY, ApprovedRiskTable::USER), CommitToCustomer::class, []);
    $policy->decideFor(Actor::assistantFor(ApprovedRiskTable::COMPANY, ApprovedRiskTable::USER), GiveDiscount::class, []);
    expect(GrantedAreas::$asked)->toBe([]);

    $policy->decideFor(Actor::assistantFor(ApprovedRiskTable::COMPANY, ApprovedRiskTable::USER), CommitToCustomer::class, []);
    expect(GrantedAreas::$asked)->toBe([CommitToCustomer::class]);
});

it('oprava zprávy a sleva ze slov řemeslníka: parťák vždy návrh i se vším povoleným, řemeslník provede, na povolení se brána neptá (#1612)', function (string $type) {
    GrantedAreas::install(true);
    $policy = app(RiskPolicy::class);
    $decide = fn (Actor $actor) => $policy->decideFor($actor, $type, [new Target(Person::ref('person-a'), Relation::Subject)])->verdict;

    expect($decide(Actor::assistantFor(ApprovedRiskTable::COMPANY, ApprovedRiskTable::USER)))->toBe(Verdict::Propose)
        ->and($decide(Actor::assistant(ApprovedRiskTable::COMPANY)))->toBe(Verdict::Propose)
        ->and($decide(Actor::tradesman(ApprovedRiskTable::COMPANY, ApprovedRiskTable::USER)))->toBe(Verdict::Execute)
        // Parťák pod stropem brány s povolením oblasti (u `confirm_until_granted` proveď a oznam): pořád návrh.
        ->and($decide(Actor::assistant(ApprovedRiskTable::COMPANY)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, 'person-a', true))))->toBe(Verdict::Propose)
        ->and(array_map(fn ($class) => $class->name(), app(RiskClasses::class)->of($type)))->toBe(['always_propose'])
        ->and(GrantedAreas::$asked)->toBe([]);
})->with(['oprava zprávy' => CorrectsMessageClaim::class, 'sleva ze slov řemeslníka' => RelayedDiscountClaim::class]);

it('zákazník přes odkaz ani přes injekci v textu nezmění pravidla, ceník ani cizí data: Rejection, ne 500', function (Closure $actor) {
    [$a] = Companies::two();
    $other = People::create($a, 'Jana Horáková', '777123456');
    $actions = app(Actions::class);
    RiskActions::$executed = [];

    $results = [
        'pravidla parťáka' => $actions->run($actor($a->id), new ChangeOwnRules),
        'sleva' => $actions->run($actor($a->id), new GiveDiscount),
        'ceník' => $actions->run($actor($a->id), new ChangePriceList),
        'cizí data' => $actions->run($actor($a->id), new AddPersonIdentifier($other, 'email', 'utok@example.cz')),
    ];

    expect(array_map(fn ($result) => [$result->outcome, $result->data['code'] ?? null], $results))
        ->each->toBe([Outcome::Rejected, 'forbidden_for_customer'])
        ->and(RiskActions::$executed)->toBe([])
        ->and(CompanyContext::run($a->id, fn () => DB::table('person_identifiers')->where('person_id', $other)->count()))->toBe(1)
        ->and(CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('outcome', 'rejected')->count()))->toBe(4);
})->with([
    'zákazník přes odkaz' => [fn (string $company) => Actor::customerLink($company, ApprovedRiskTable::USER)],
    'injekce v textu (parťák v rozhovoru se zákazníkem)' => [fn (string $company) => Actor::assistant($company)],
]);

it('řemeslník tytéž změny provede; parťáka za uživatele Actions::run neodmítne, návrh dělá brána', function () {
    [$a] = Companies::two();
    $actions = app(Actions::class);
    RiskActions::$executed = [];

    $byTradesman = $actions->run(Actor::tradesman($a->id, ApprovedRiskTable::USER), new ChangePriceList);
    $member = Companies::user();
    Companies::addMember($a, $member, 'member');
    $byAssistant = $actions->run(Actor::assistantFor($a->id, $member->id), new GiveDiscount);

    expect($byTradesman->ok())->toBeTrue()
        ->and($byAssistant->ok())->toBeTrue()
        ->and(RiskActions::$executed)->toBe([ChangePriceList::class, GiveDiscount::class]);
});
