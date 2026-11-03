<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskClasses;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\UserAction;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Risk\ChangeOwnRules;
use Tests\Support\Risk\ChangePriceList;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\GiveDiscount;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RiskActions;

/*
 * Třídy rizika (#212) přes šev akcí a hranic: rozhodnutí za běhu (`RiskPolicy`) a odmítnutí
 * v `Actions::run`. Tabulka níž je schválená tabulka brány (zakladatel 3. 11. 2026): „náš produkt je
 * autonomie, nesmíme asistentovi uříznout ruce, spíš jen se zeptat vždy dokud nemá důvěru a nastavený
 * dobrý a pevný ruleset“. Je zapsaná nezávisle na modulech tříd, aby test souladu měl s čím porovnat.
 */

const RISK_COMPANY = '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d';

const RISK_USER = '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e';

/**
 * Aktéři tabulky: kdo akci chce provést.
 *
 * @return array<string, Actor>
 */
function riskActors(): array
{
    return [
        'řemeslník' => Actor::tradesman(RISK_COMPANY, RISK_USER),
        'systém' => Actor::system(RISK_COMPANY),
        'parťák za uživatele' => Actor::assistantFor(RISK_COMPANY, RISK_USER),
        'parťák v rozhovoru se zákazníkem' => Actor::assistant(RISK_COMPANY),
        'zákazník přes odkaz' => Actor::customerLink(RISK_COMPANY, RISK_USER),
    ];
}

/**
 * Schválená tabulka: třída → aktér → [bez povolení oblasti, s povolením oblasti].
 *
 * @return array<string, array<string, array{Verdict, Verdict}>>
 */
function approvedRiskTable(): array
{
    $everyone = fn (Verdict $verdict) => array_fill_keys(array_keys(riskActors()), [$verdict, $verdict]);

    return [
        // Volná: čtení, poznámka.
        'free' => $everyone(Verdict::Execute),
        // Peníze nebo závazek: bez povolení návrh, s povolením provede a řemeslník dostane zprávu.
        'confirm_until_granted' => [
            ...$everyone(Verdict::Execute),
            'parťák za uživatele' => [Verdict::Propose, Verdict::ExecuteAndNotify],
            'parťák v rozhovoru se zákazníkem' => [Verdict::Propose, Verdict::ExecuteAndNotify],
        ],
        // Sleva, vlastní pravidla, samostatnost, přístupy: vždy návrh; zákazník nikdy.
        'always_confirm' => [
            ...$everyone(Verdict::Execute),
            'parťák za uživatele' => [Verdict::Propose, Verdict::Propose],
            'parťák v rozhovoru se zákazníkem' => [Verdict::Reject, Verdict::Reject],
            'zákazník přes odkaz' => [Verdict::Reject, Verdict::Reject],
        ],
        // Pravidla, ceník, cizí data: zákazník přes odkaz ani přes injekci v textu nikdy.
        'customer_never' => [
            ...$everyone(Verdict::Execute),
            'parťák v rozhovoru se zákazníkem' => [Verdict::Reject, Verdict::Reject],
            'zákazník přes odkaz' => [Verdict::Reject, Verdict::Reject],
        ],
    ];
}

/**
 * Typy akcí nad daty firmy v aplikaci (akce uživatele mění jen jeho data a třídu nemají).
 *
 * @return list<class-string<Action>>
 */
function companyActionTypes(): array
{
    return array_values(array_filter(PhpFiles::classesUnder('app'), fn (string $class) => class_exists($class)
        && is_subclass_of($class, Action::class) && ! is_subclass_of($class, UserAction::class)
        && (new ReflectionClass($class))->isInstantiable()));
}

/** Nejpřísnější z verdiktů (pořadí případů výčtu). */
function strictest(Verdict ...$verdicts): Verdict
{
    usort($verdicts, fn (Verdict $a, Verdict $b) => $b->severity() <=> $a->severity());

    return $verdicts[0];
}

it('rozhodnutí každé třídy odpovídá schválené tabulce pro každého aktéra, bez povolení i s ním', function (bool $granted) {
    GrantedAreas::install($granted);
    $classes = app(RiskClasses::class);

    expect($classes->names())->toEqualCanonicalizing(array_keys(approvedRiskTable()));

    foreach (approvedRiskTable() as $class => $row) {
        foreach (riskActors() as $label => $actor) {
            $verdict = $classes->get($class)->decide($actor, fn () => GrantedAreas::$granted)->verdict;

            expect($verdict)->toBe($row[$label][(int) $granted], "{$class} / {$label}");
        }
    }
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('test souladu: statická třída každého typu akce odpovídá rozhodnutí za běhu', function (bool $granted) {
    GrantedAreas::install($granted);
    $types = companyActionTypes();
    $mismatches = [];

    foreach ($types as $type) {
        $declared = array_map(fn (RiskClass $class) => $class->name(), app(RiskClasses::class)->of($type));

        foreach (riskActors() as $label => $actor) {
            $expected = strictest(...array_map(fn (string $class) => approvedRiskTable()[$class][$label][(int) $granted], $declared));
            $actual = app(RiskPolicy::class)->decide($actor, $type)->verdict;

            if ($declared === [] || $actual !== $expected) {
                $mismatches[] = "{$type} / {$label}: ".($declared === [] ? 'bez třídy' : "{$actual->value} místo {$expected->value}");
            }
        }
    }

    expect($types)->toContain(AddPersonIdentifier::class)
        ->and($mismatches)->toBe([]);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('typ bez třídy rizika je chyba nasazení, ne tichá výchozí třída', function () {
    $untyped = new class implements Action
    {
        public function handle(ActionContext $context): array
        {
            return [];
        }
    };

    expect(fn () => app(RiskPolicy::class)->decide(Actor::assistant(RISK_COMPANY), $untyped::class))->toThrow(LogicException::class, 'nedeklaruje třídu rizika');
});

it('každý verdikt třídy rizika má modul rozhodnutí brány a každý nástroj parťáka odvozenou třídu', function () {
    foreach (Verdict::cases() as $verdict) {
        expect(app(GateDecisions::class)->find($verdict->value))->not->toBeNull($verdict->value);
    }
    foreach (app(TurnTools::class)->all() as $tool) {
        expect(app(RiskClasses::class)->of($tool->riskType()))->not->toBe([], $tool->name());
    }
});

it('povolení oblasti se brána ptá, jen když na něm záleží', function () {
    GrantedAreas::install();
    $policy = app(RiskPolicy::class);

    $policy->decide(Actor::tradesman(RISK_COMPANY, RISK_USER), CommitToCustomer::class);
    $policy->decide(Actor::assistantFor(RISK_COMPANY, RISK_USER), GiveDiscount::class);
    expect(GrantedAreas::$asked)->toBe([]);

    $policy->decide(Actor::assistantFor(RISK_COMPANY, RISK_USER), CommitToCustomer::class);
    expect(GrantedAreas::$asked)->toBe([CommitToCustomer::class]);
});

it('zákazník přes odkaz ani přes injekci v textu nezmění pravidla, ceník ani cizí data: Rejection, ne 500', function (Closure $actor) {
    [$a] = Firmy::dve();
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
    'zákazník přes odkaz' => [fn (string $company) => Actor::customerLink($company, RISK_USER)],
    'injekce v textu (parťák v rozhovoru se zákazníkem)' => [fn (string $company) => Actor::assistant($company)],
]);

it('řemeslník tytéž změny provede; parťáka za uživatele Actions::run neodmítne, návrh dělá brána', function () {
    [$a] = Firmy::dve();
    $actions = app(Actions::class);
    RiskActions::$executed = [];

    $byTradesman = $actions->run(Actor::tradesman($a->id, RISK_USER), new ChangePriceList);
    $byAssistant = $actions->run(Actor::assistantFor($a->id, RISK_USER), new GiveDiscount);

    expect($byTradesman->ok())->toBeTrue()
        ->and($byAssistant->ok())->toBeTrue()
        ->and(RiskActions::$executed)->toBe([ChangePriceList::class, GiveDiscount::class]);
});
