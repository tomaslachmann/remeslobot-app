<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\Measure;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordTotal;
use App\Models\User;
use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\Support\People;

/*
 * Součet záznamů (#922, tabulka testů z #846 schválená zakladatelem 9. 11. 2026): sčítá kód přes
 * registr druhů, částky jsou z `DocumentTotals`, součet dostane jen vlastník a `total_id` je dotaz,
 * kterým se součet spočítá znovu. Nad testovacím druhem s mírou: skutečné druhy ji dostanou v #850.
 */

uses(CleanDatabase::class);

/**
 * Firma s vlastníkem a lidmi, kteří dluží doklad z golden fixtures.
 *
 * @param  array<string, string|null>  $people  jméno => golden fixture dokladu, `null` = nedluží nic
 * @return array{Company, User, RecordKinds}
 */
function companyWithDebtors(array $people): array
{
    $company = Companies::create('Hájek podlahy');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $phone = 0;
    foreach (array_keys($people) as $name) {
        People::create($company, $name, '+4207771000'.str_pad((string) $phone++, 2, '0', STR_PAD_LEFT));
    }

    return [$company, $owner, SummedRecordKind::register(array_filter($people, is_string(...)))];
}

/**
 * Součet míry „dluží“ za `$actor` ve firmě.
 *
 * @param  array<string, mixed>  $filters
 */
function owedTotal(RecordKinds $kinds, Company $company, Actor $actor, array $filters = []): RecordTotal
{
    return CompanyContext::run($company->id, fn () => $kinds->total(SummedRecordKind::NAME, SummedRecordKind::OWED, $filters, $actor));
}

/** Odmítnutí, kterým volání skončilo; `null`, když prošlo. */
function totalRejection(Closure $call): ?Rejection
{
    try {
        $call();
    } catch (Rejection $rejection) {
        return $rejection;
    }

    return null;
}

it('vlastník dostane součet z částek DocumentTotals a počet záznamů, sám i přes Báru', function () {
    [$company, $owner, $kinds] = companyWithDebtors(['Jan Novák' => 'payer-net', 'Petr Dvořák' => 'cash', 'Eva Malá' => 'credit-note', 'Bez dluhu' => null]);
    $expected = SummedRecordKind::payable('payer-net') + SummedRecordKind::payable('cash') + SummedRecordKind::payable('credit-note');

    $total = owedTotal($kinds, $company, Actor::assistantFor($company->id, $owner->id));

    // Částky jsou ty z golden fixtures výpočtu dokladů, dobropis součet snižuje.
    expect($expected)->toBe(847000 + 1513000 - 65000)
        ->and($total->value)->toBe($expected)
        ->and($total->count)->toBe(3)
        ->and($total->currency)->toBe(Measure::CZK)
        ->and($total->toArray())->toBe(['total_id' => $total->id(), 'phrase' => '22 950 Kč', 'currency' => 'CZK', 'count' => 3])
        ->and(owedTotal($kinds, $company, Actor::tradesman($company->id, $owner->id))->toArray())->toBe($total->toArray());
});

it('součet bere filtry dotazu; nad žádným záznamem je nula a nula záznamů', function () {
    [$company, $owner, $kinds] = companyWithDebtors(['Jan Novák' => 'payer-net', 'Petr Dvořák' => 'cash']);
    $actor = Actor::assistantFor($company->id, $owner->id);

    $none = owedTotal($kinds, $company, $actor, ['person_kind' => 'organization']);

    expect(owedTotal($kinds, $company, $actor, ['person_kind' => 'individual'])->value)->toBe(847000 + 1513000)
        ->and($none->value)->toBe(0)
        ->and($none->count)->toBe(0)
        ->and($none->filters)->toBe(['person_kind' => 'organization'])
        // Období je filtr jako každý jiný: co vzniklo mimo něj, se nesečte.
        ->and(owedTotal($kinds, $company, $actor, ['from' => '2020-01-01'])->count)->toBe(2)
        ->and(owedTotal($kinds, $company, $actor, ['to' => '2020-01-01'])->count)->toBe(0);
});

it('pevná hranice druhu platí i pro součet: vyřazený záznam se nesečte', function () {
    [$company, $owner, $kinds] = companyWithDebtors(['Jan Novák' => 'payer-net', 'Utajený' => 'cash']);

    $total = owedTotal($kinds, $company, Actor::assistantFor($company->id, $owner->id));

    expect($total->value)->toBe(847000)->and($total->count)->toBe(1);
});

it('nemajitel součet nedostane a nic se kvůli němu nenačte', function (Closure $actorOf) {
    [$company, $owner, $kinds] = companyWithDebtors(['Jan Novák' => 'payer-net']);
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');

    $rejection = totalRejection(fn () => owedTotal($kinds, $company, $actorOf($company, $member, $owner)));

    expect($rejection?->reasonCode)->toBe('totals_owner_only')
        ->and($rejection?->getMessage())->toBe('Finance vidí jen vlastník firmy, nic se nespočítalo.')
        ->and(SummedRecordKind::$sourced)->toBe(0);
})->with([
    'Bára za člena bez role vlastníka' => [fn (Company $company, User $member) => Actor::assistantFor($company->id, $member->id)],
    'člen sám' => [fn (Company $company, User $member) => Actor::tradesman($company->id, $member->id)],
    'Bára sama za sebe (zákazník, Hlídač)' => [fn (Company $company) => Actor::assistant($company->id)],
    'systém' => [fn (Company $company) => Actor::system($company->id)],
    // Vlastníkem je jen uživatel firmy: stejné ID u aktéra jiného druhu nestačí.
    'zákazník přes odkaz, i kdyby nesl ID vlastníka' => [fn (Company $company, User $member, User $owner) => Actor::customerLink($company->id, $owner->id)],
    'kdo ve firmě není' => [fn (Company $company) => Actor::assistantFor($company->id, Companies::user()->id)],
]);

it('vlastník jedné firmy v druhé, kde je jen členem, součet nedostane', function () {
    [$company, $owner, $kinds] = companyWithDebtors(['Jan Novák' => 'payer-net']);
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $owner, 'member');
    People::create($other, 'Jan Novák', '+420777200001');

    expect(totalRejection(fn () => owedTotal($kinds, $other, Actor::assistantFor($other->id, $owner->id)))?->reasonCode)->toBe('totals_owner_only')
        ->and(owedTotal($kinds, $company, Actor::assistantFor($company->id, $owner->id))->count)->toBe(1);
});

it('součet vidí jen záznamy firmy aktéra a jen v jejím kontextu', function () {
    [$company, $owner, $kinds] = companyWithDebtors(['Jan Novák' => 'payer-net']);
    $other = Companies::create('Novák instalace');
    $otherOwner = Companies::user();
    Companies::addMember($other, $otherOwner);
    People::create($other, 'Petr Dvořák', '+420777200001');
    SummedRecordKind::$documents['Petr Dvořák'] = 'cash';

    expect(owedTotal($kinds, $company, Actor::assistantFor($company->id, $owner->id))->value)->toBe(847000)
        ->and(owedTotal($kinds, $other, Actor::assistantFor($other->id, $otherOwner->id))->value)->toBe(1513000)
        ->and(fn () => owedTotal($kinds, $other, Actor::assistantFor($company->id, $owner->id)))->toThrow(LogicException::class, 'firmy aktéra')
        ->and(fn () => $kinds->total(SummedRecordKind::NAME, SummedRecordKind::OWED, [], Actor::assistantFor($company->id, $owner->id)))->toThrow(LogicException::class, 'CompanyContext::run()');
});

it('druh bez míry se nesčítá, neznámá míra říká, co sčítat jde, a nic se nenačte', function () {
    [$company, $owner, $kinds] = companyWithDebtors(['Jan Novák' => 'payer-net']);
    $actor = Actor::assistantFor($company->id, $owner->id);
    $total = fn (string $kind, string $measure, array $filters = []) => totalRejection(fn () => CompanyContext::run($company->id, fn () => $kinds->total($kind, $measure, $filters, $actor)));

    $unsummed = $total('people', SummedRecordKind::OWED);
    $unknown = $total(SummedRecordKind::NAME, 'invoiced');

    expect($unsummed?->reasonCode)->toBe('unknown_measure')
        ->and($unsummed?->getMessage())->toBe('Druh záznamu people se nesčítá, nic se nespočítalo.')
        ->and($unknown?->reasonCode)->toBe('unknown_measure')
        ->and($unknown?->getMessage())->toContain('součet invoiced nemá', 'Sčítat jde: owed.')
        ->and($unknown?->data)->toBe(['kind' => SummedRecordKind::NAME, 'measures' => [SummedRecordKind::OWED]])
        ->and($total('warranties', SummedRecordKind::OWED)?->reasonCode)->toBe('unknown_record_kind')
        ->and($total(SummedRecordKind::NAME, SummedRecordKind::OWED, ['status' => 'open'])?->reasonCode)->toBe('invalid_record_filter')
        ->and($total(SummedRecordKind::NAME, SummedRecordKind::OWED, ['from' => 'letos'])?->reasonCode)->toBe('invalid_record_filter')
        ->and(SummedRecordKind::$sourced)->toBe(0);
});

it('míra se jménem mimo tvar jmen registru nevznikne', function () {
    expect(fn () => new Measure('Dluží celkem', 'Kolik lidé dluží.', fn () => []))
        ->toThrow(InvalidArgumentException::class, 'Součet má jméno „Dluží celkem“ mimo tvar '.Named::PATTERN.'.');
});

it('total_id je dotaz, ne hodnota: součet se podle něj spočítá znovu z dnešních záznamů', function () {
    [$company, $owner, $kinds] = companyWithDebtors(['Jan Novák' => 'payer-net']);
    $actor = Actor::assistantFor($company->id, $owner->id);
    $filters = ['person_kind' => 'individual', 'from' => '2020-01-01'];

    $first = owedTotal($kinds, $company, $actor, $filters);
    People::create($company, 'Petr Dvořák', '+420777100050');
    SummedRecordKind::$documents['Petr Dvořák'] = 'cash';
    $again = CompanyContext::run($company->id, fn () => $kinds->totalById($first->id(), $actor));

    expect($first->value)->toBe(847000)
        ->and($again->value)->toBe(847000 + 1513000)
        ->and($again->count)->toBe(2)
        ->and($again->id())->toBe($first->id())
        // Stejný dotaz má stejné ID, ať filtry přišly v jakémkoli pořadí; jiný dotaz jiné.
        ->and(owedTotal($kinds, $company, $actor, array_reverse($filters))->id())->toBe($first->id())
        ->and(owedTotal($kinds, $company, $actor)->id())->not->toBe($first->id())
        ->and(RecordTotal::parse($first->id()))->toBe(['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED, 'filters' => ['from' => '2020-01-01', 'person_kind' => 'individual']]);
});

it('součet podle total_id platí stejné hranice jako součet sám', function () {
    [$company, $owner, $kinds] = companyWithDebtors(['Jan Novák' => 'payer-net']);
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    $id = owedTotal($kinds, $company, Actor::assistantFor($company->id, $owner->id))->id();
    $forged = fn (array $query) => base64_encode((string) json_encode($query));
    $byId = fn (string $totalId, User $user) => totalRejection(fn () => CompanyContext::run($company->id, fn () => $kinds->totalById($totalId, Actor::assistantFor($company->id, $user->id))));
    SummedRecordKind::$sourced = 0;

    expect($byId($id, $member)?->reasonCode)->toBe('totals_owner_only')
        ->and($byId($forged(['people', SummedRecordKind::OWED, []]), $owner)?->reasonCode)->toBe('unknown_measure')
        ->and($byId($forged([SummedRecordKind::NAME, SummedRecordKind::OWED, ['status' => 'open']]), $owner)?->reasonCode)->toBe('invalid_record_filter')
        // Hodnotu filtru neposuzuje `total_id`, ale schéma druhu: seznam místo dne odmítne registr.
        ->and($byId($forged([SummedRecordKind::NAME, SummedRecordKind::OWED, ['from' => ['2020-01-01']]]), $owner)?->reasonCode)->toBe('invalid_record_filter')
        ->and(SummedRecordKind::$sourced)->toBe(0);
});

it('total_id, které není ze součtu, je odmítnutí', function (string $totalId) {
    $rejection = totalRejection(fn () => RecordTotal::parse($totalId));

    expect($rejection?->reasonCode)->toBe('invalid_total_id')
        ->and($rejection?->getMessage())->toContain('nic se nespočítalo', 'total_id tak, jak přišel');
})->with([
    'prázdné' => [''],
    'není base64' => ['12 400 Kč'],
    'není JSON' => [base64_encode('summed owed')],
    'objekt místo trojice' => [base64_encode('{"kind":"summed","measure":"owed","filters":{}}')],
    'chybí filtry' => [base64_encode('["summed","owed"]')],
    'druh není text' => [base64_encode('[1,"owed",{}]')],
    'míra není text' => [base64_encode('["summed",null,{}]')],
    'filtry nejsou objekt' => [base64_encode('["summed","owed","from"]')],
    'filtry jsou seznam' => [base64_encode('["summed","owed",["from"]]')],
    'moc hluboké' => [base64_encode('["summed","owed",{"from":{"a":{"b":1}}}]')],
    'platné ID s cizím znakem' => [rtrim(base64_encode('["summed","owed",{}]'), '=').'!'],
]);
