<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\People\Person;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Arch\ActionTypes;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Rules;

/*
 * Čtení člověka a zakázky nese, co je s Bárou u zákazníka domluvené (#1618, živá zkouška 20. 12. 2026): `autonomy` je
 * přehled samostatnosti spočítaný pro toho zákazníka, táž funkce jako brána a tah řemeslníka
 * (`AutonomyRules::overview()`); `only_for` u oblasti říká, že úroveň je domluvená jen pro něj (u člověka jen jméno).
 * Další dohody jen pro něj (ne celé firmy) jiných druhů než samostatnost jsou v `agreements`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | člověk s dohodou jen pro něj | `autonomy` nese jeho úroveň s `only_for` (jméno bez kontaktu); oblasti bez ní firemní, bez `only_for` |
 * | člověk bez vlastní dohody | `autonomy` firemní, bez `only_for` |
 * | zakázka | podle zákazníka zakázky |
 * | brána | rozhodne o každém úkonu s oblastí stejnou úroveň, jakou čtení ukazuje |
 * | dohoda jiného druhu jen pro něj nebo zakázku | v `agreements`; dohoda firmy ani o samostatnosti tam není; ukončená zmizí |
 * | dohoda role a skupiny o samostatnosti přebitá dohodou člověka | v `agreements` není, úroveň je jen v `autonomy` |
 * | zákazník „mluvím jen já“ s vlastní dohodou o samostatnosti | `autonomy` prázdné, v `agreements` nic o samostatnosti |
 * | velikost | nejhorší stav (všechny čtyři oblasti jen pro člověka s dlouhým jménem) do 500 znaků JSON |
 */

uses(CleanDatabase::class);

/** @return array<string, mixed> */
function customerRead(Appointments $scene, string $address): array
{
    return CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->readForModel($address, $scene->assistantFor())) ?? throw new LogicException("Záznam {$address} není.");
}

function customerLabel(Appointments $scene): string
{
    return CompanyContext::run($scene->company->id, fn () => Person::query()->with('identifiers')->findOrFail($scene->customerId)->cardLabel());
}

function customerName(Appointments $scene): ?string
{
    return CompanyContext::run($scene->company->id, fn () => Person::query()->with('identifiers')->findOrFail($scene->customerId)->shownName());
}

/** Firma: termíny jedná sama a dá vědět; Novák: termíny sama, zprávy se zeptá. */
function customerAgreements(Appointments $scene): void
{
    Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'do_and_tell', 'area' => 'appointments']);
    Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'alone', 'area' => 'appointments']);
    Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']);
}

it('člověk s dohodou jen pro něj: `autonomy` ukazuje jeho úroveň s `only_for`; člověk bez vlastní dohody firemní', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    customerAgreements($scene);
    $label = customerName($scene);

    $mine = customerRead($scene, "people/{$scene->customerId}");

    expect($mine['autonomy'])->toBe([
        ['area' => 'appointments', 'level' => 'alone', 'allows' => true, 'only_for' => $label],
        ['area' => 'money', 'level' => 'ask', 'allows' => false],
        ['area' => 'invoice_facts', 'level' => 'ask', 'allows' => false],
        ['area' => 'messages', 'level' => 'ask', 'allows' => false, 'only_for' => $label],
        ['area' => 'accountant_pack', 'level' => 'ask', 'allows' => false],
        ['area' => 'quote_follow_ups', 'level' => 'ask', 'allows' => false],
        ['area' => 'papers', 'level' => 'ask', 'allows' => false],
    ])->and($mine)->not->toHaveKey('agreements')->not->toHaveKey('agreements_beyond_company')
        ->and(customerRead($scene, "people/{$other->customerId}")['autonomy'])->toBe([
            ['area' => 'appointments', 'level' => 'do_and_tell', 'allows' => true],
            ['area' => 'money', 'level' => 'ask', 'allows' => false],
            ['area' => 'invoice_facts', 'level' => 'ask', 'allows' => false],
            ['area' => 'messages', 'level' => 'ask', 'allows' => false],
            ['area' => 'accountant_pack', 'level' => 'ask', 'allows' => false],
            ['area' => 'quote_follow_ups', 'level' => 'ask', 'allows' => false],
            ['area' => 'papers', 'level' => 'ask', 'allows' => false],
        ]);
});

it('nejhorší stav: všech šest oblastí jen pro člověka s dlouhým jménem, `only_for` bez kontaktu, do 745 znaků', function () {
    $scene = Appointments::scene();
    $name = 'Ing. Mgr. Marie Josefa Nováková-Procházková';
    CompanyActions::run($scene->company, new RunStatement('update persons set display_name = ? where id = ?', [$name, $scene->customerId]));
    foreach (['appointments', 'money', 'invoice_facts', 'messages', 'accountant_pack', 'quote_follow_ups', 'papers'] as $area) {
        Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'do_and_tell', 'area' => $area]);
    }

    $autonomy = customerRead($scene, "people/{$scene->customerId}")['autonomy'];

    expect(array_unique(array_column($autonomy, 'only_for')))->toBe([$name])
        ->and($autonomy)->toHaveCount(6)
        ->and(mb_strlen(json_encode($autonomy, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)))->toBeLessThanOrEqual(745);
});

it('dohody role a skupiny o samostatnosti přebité dohodou člověka nejsou v `agreements`, úroveň je jen v `autonomy`', function () {
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'autonomy', 'role', 'customer', Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments']);
    Rules::agree($scene->company, 'autonomy', 'group', 'new', Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']);
    Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'alone', 'area' => 'appointments']);
    Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'alone', 'area' => 'messages']);

    $read = customerRead($scene, "people/{$scene->customerId}");

    expect(array_column($read['autonomy'], 'level', 'area'))->toMatchArray(['appointments' => 'alone', 'messages' => 'alone'])
        ->and($read)->not->toHaveKey('agreements')
        ->and(customerRead($scene, "jobs/{$scene->jobId}"))->not->toHaveKey('agreements');
});

it('zákazník „mluvím jen já“: `autonomy` prázdné a jeho dohody „jednej sama“ v `agreements` nejsou', function () {
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'alone', 'area' => 'messages']);
    $mine = Rules::id(Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]));
    CompanyActions::run($scene->company, new RunStatement("update persons set reply_mode = 'silent' where id = ?", [$scene->customerId]));

    $read = customerRead($scene, "people/{$scene->customerId}");

    expect($read['autonomy'])->toBe([])
        ->and(array_column($read['agreements'], 'address'))->toBe(["agreements/{$mine}"]);
});

it('zakázka nese přehled podle svého zákazníka, ne jiného', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    customerAgreements($scene);

    expect(customerRead($scene, "jobs/{$scene->jobId}")['autonomy'])->toBe(customerRead($scene, "people/{$scene->customerId}")['autonomy'])
        ->and(customerRead($scene, "jobs/{$other->jobId}")['autonomy'])->toBe(customerRead($scene, "people/{$other->customerId}")['autonomy'])
        ->and(customerRead($scene, "jobs/{$other->jobId}")['autonomy'][0]['level'])->toBe('do_and_tell');
});

it('brána rozhodne o každém úkonu s oblastí stejnou úroveň, jakou ukazuje čtení člověka i zakázky', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    customerAgreements($scene);
    $types = array_filter(ActionTypes::company(), fn (string $type): bool => ! is_a($type, RequiresSignature::class, true) && app(ActionAreas::class)->of($type) !== null);
    $actor = Actor::assistant($scene->company->id);

    $checked = [];
    foreach ([[$scene, "people/{$scene->customerId}"], [$scene, "jobs/{$scene->jobId}"], [$other, "people/{$other->customerId}"]] as [$who, $address]) {
        $levels = array_column(customerRead($scene, $address)['autonomy'], 'level', 'area');
        foreach ($types as $type) {
            $gate = app(AutonomyRules::class)->agreedLevel($actor, $type, $who->customerId) ?? AutonomyKind::WITHOUT_AGREEMENT;
            $checked[] = [$address, $type, $levels[app(ActionAreas::class)->of($type)?->name()] ?? null, $gate];
        }
    }

    expect($types)->not->toBeEmpty()
        ->and(array_filter($checked, fn (array $row): bool => $row[2] !== $row[3]))->toBe([]);
});

it('dohoda jiného druhu jen pro člověka nebo zakázku je v `agreements`; firmy a samostatnosti ne; ukončená zmizí', function () {
    $scene = Appointments::scene();
    customerAgreements($scene);
    Rules::agree($scene->company, 'tone', 'company', null, 'Zákazníkům vykám.');
    $mine = Rules::id(Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]));
    $onJob = Rules::id(Rules::agree($scene->company, 'free', 'job', $scene->jobId, 'Tady tykám.'));

    $person = customerRead($scene, "people/{$scene->customerId}")['agreements'];
    $job = customerRead($scene, "jobs/{$scene->jobId}")['agreements'];
    CompanyActions::run($scene->company, new EndRule($mine), actor: $scene->tradesman());

    expect(array_column($person, 'address'))->toBe(["agreements/{$mine}"])
        ->and($person[0]['applies_to'])->toBe(customerLabel($scene))
        ->and(array_column($job, 'address'))->toEqualCanonicalizing(["agreements/{$mine}", "agreements/{$onJob}"])
        ->and(customerRead($scene, "people/{$scene->customerId}"))->not->toHaveKey('agreements');
});
