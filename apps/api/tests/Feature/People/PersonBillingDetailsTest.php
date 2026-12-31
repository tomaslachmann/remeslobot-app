<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Company;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Šev 1 (#48, krok 2 a 4a): fakturační údaje člověka přes `Actions::run`. Fakturační název, adresa, IČO a DIČ
 * se ukládají u člověka, kontrolují se stejně jako údaje firmy a do událostí jde jen název pole.
 */

const BILLING_ICO = '08812349';

const BILLING_DIC = 'CZ7801011234';

function billingAddress(string $street = 'Lipová', ?string $country = 'CZ'): BusinessAddress
{
    return new BusinessAddress($street, '1522/53a', 'Hradec Králové', '50002', $country);
}

/** Zápis s verzí člověka, jak ji teď vidí řemeslník; `$version` jen tam, kde se načíst nedá nebo má být zastaralá. */
function billingAction(Company $company, string $person, ?BusinessAddress $address, ?string $ico, ?string $dic, ?int $version = null, ?string $name = null): SetPersonBillingDetails
{
    return SetPersonBillingDetails::withoutSignature($person, $name, $address, $ico, $dic, $version ?? People::load($company, $person)['person']->version);
}

function billingSet(Company $company, string $person, ?BusinessAddress $address, ?string $ico, ?string $dic, ?int $version = null, ?string $name = null): Outcome
{
    return CompanyActions::run($company, billingAction($company, $person, $address, $ico, $dic, $version, $name))->outcome;
}

/** @return array<string, string|null> */
function billingColumns(Company $company, string $person): array
{
    return People::load($company, $person)['person']->only(['billing_name', 'billing_street', 'billing_building_number', 'billing_city', 'billing_postal_code', 'billing_country', 'ico', 'dic']);
}

/** @return list<string> pole z událostí změny fakturačních údajů */
function billingEvents(Company $company): array
{
    return array_map(fn (array $event) => $event['payload']['field'], People::events($company, 'person.billing_details_changed'));
}

it('řemeslník zapíše adresu, IČO a DIČ; IČO a DIČ v jednom tvaru, do událostí jen názvy polí', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');
    $version = People::load($company, $person)['person']->version;

    $result = CompanyActions::run($company, billingAction($company, $person, billingAddress(), '088 12 349', 'CZ 780 101 1234'));

    expect($result->ok())->toBeTrue()
        ->and($result->data)->toEqual(['person_id' => $person, 'changed' => ['address', 'ico', 'dic'], 'version' => $version + 1])
        ->and(billingColumns($company, $person))->toBe([
            'billing_name' => null, 'billing_street' => 'Lipová', 'billing_building_number' => '1522/53a', 'billing_city' => 'Hradec Králové',
            'billing_postal_code' => '50002', 'billing_country' => 'CZ', 'ico' => BILLING_ICO, 'dic' => BILLING_DIC,
        ])
        ->and(billingEvents($company))->toBe(['address', 'ico', 'dic'])
        ->and([People::events($company), $result->data])->toContainNoPersonalData(['Lipová', '1522/53a', 'Hradec Králové', '50002', BILLING_ICO, BILLING_DIC]);
});

it('údaje se celé nahradí: chybějící údaj smaže dřívější a události jmenují jen změněná pole', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');
    billingSet($company, $person, billingAddress(), BILLING_ICO, BILLING_DIC);

    $result = CompanyActions::run($company, billingAction($company, $person, billingAddress('Okružní'), null, BILLING_DIC));

    expect($result->data['changed'])->toBe(['address', 'ico'])
        ->and(billingColumns($company, $person))->toMatchArray(['billing_street' => 'Okružní', 'ico' => null, 'dic' => BILLING_DIC])
        ->and(billingEvents($company))->toBe(['address', 'ico', 'dic', 'address', 'ico']);
});

it('stejné údaje znovu nic nezapíšou ani neposunou verzi; adresa bez částí je žádná adresa', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');
    billingSet($company, $person, new BusinessAddress(null, null, null, null, null), null, BILLING_DIC);
    $version = People::load($company, $person)['person']->version;

    $result = CompanyActions::run($company, billingAction($company, $person, null, null, 'CZ7801011234'));

    expect($result->data)->toEqual(['person_id' => $person, 'changed' => [], 'version' => $version])
        ->and(billingColumns($company, $person)['billing_street'])->toBeNull()
        ->and(billingEvents($company))->toBe(['dic']);
});

it('PSČ „01100“ a „1100“ nejsou totéž: změna jedné části adresy se zapíše', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');
    billingSet($company, $person, new BusinessAddress(null, null, null, '01100', null), null, null);

    $result = CompanyActions::run($company, billingAction($company, $person, new BusinessAddress(null, null, null, '1100', null), null, null));

    expect($result->data['changed'])->toBe(['address'])
        ->and(billingColumns($company, $person)['billing_postal_code'])->toBe('1100');
});

it('neplatné IČO, DIČ nebo stát se odmítne a nic se neuloží', function (?BusinessAddress $address, ?string $ico, ?string $dic, string $code) {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');

    $result = CompanyActions::run($company, billingAction($company, $person, $address, $ico, $dic));

    expect([$result->outcome, $result->rejectionCode('')])->toBe([Outcome::Rejected, $code])
        ->and(array_filter(billingColumns($company, $person)))->toBe([])
        ->and(billingEvents($company))->toBe([])
        ->and($result->reason)->not->toContain('0881234');
})->with([
    'IČO se špatnou kontrolní číslicí' => [null, '08812348', null, 'invalid_ico'],
    'DIČ bez CZ' => [null, null, '7801011234', 'invalid_vat_id'],
    'DIČ s 11 číslicemi' => [null, BILLING_ICO, 'CZ78010112345', 'invalid_vat_id'],
    'stát malými písmeny' => [billingAddress(country: 'cz'), BILLING_ICO, null, 'invalid_country'],
]);

it('databáze hlídá tvar IČO, DIČ a státu a neprázdný název i mimo akci', function (string $assignment, string $constraint) {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');

    expect(fn () => CompanyActions::run($company, new RunStatement("update persons set {$assignment} where id = ?", [$person])))
        ->toThrow(QueryException::class, $constraint);
})->with([
    'IČO' => ["ico = '8812349'", 'persons_ico_check'],
    'DIČ' => ["dic = 'SK7801011234'", 'persons_dic_check'],
    'stát' => ["billing_country = 'cz'", 'persons_billing_country_check'],
    'fakturační název' => ["billing_name = '  '", 'persons_billing_name_check'],
]);

it('zákazník údaje nezmění ani přes odkaz, ani přes text zprávy; Bára je bez povolení jen navrhne', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');
    $member = Companies::user();
    Companies::addMember($company, $member);

    $outcomes = array_map(fn (Actor $actor) => CompanyActions::run($company, billingAction($company, $person, null, BILLING_ICO, null), actor: $actor)->data['code'] ?? null, [
        Actor::customerLink($company->id, $person),
        Actor::assistant($company->id),
    ]);

    expect($outcomes)->each->toBe('forbidden_for_customer')
        ->and(app(RiskPolicy::class)->decideFor(Actor::assistantFor($company->id, $member->id), SetPersonBillingDetails::class, [new Target(Person::ref($person), Relation::Subject)])->verdict)->toBe(Verdict::Propose)
        ->and(app(RiskPolicy::class)->decideFor(Actor::tradesman($company->id, $member->id), SetPersonBillingDetails::class, [new Target(Person::ref($person), Relation::Subject)])->verdict)->toBe(Verdict::Execute)
        ->and(array_filter(billingColumns($company, $person)))->toBe([]);
});

it('firma A nezapíše údaje člověku firmy B (404)', function () {
    [$a, $b] = Companies::two();
    $personB = People::create($b, 'Jan Novák', '+420777123456');

    expect(fn () => billingSet($a, $personB, null, BILLING_ICO, null, 1))->toThrow(ModelNotFoundException::class)
        ->and(billingColumns($b, $personB)['ico'])->toBeNull();
});

it('při sloučení přejdou fakturační údaje jen celé: výsledný s aspoň jedním údajem si nechá své', function (array $into, array $from, array $expected, array $events) {
    $company = Companies::create('Hájek podlahy');
    $intoId = People::create($company, 'Jana Horáková', '+420777000111');
    $fromId = People::create($company, 'Jana H.', '+420777000222');
    $into === [] || billingSet($company, $intoId, ...['address' => null, 'ico' => null, 'dic' => null, ...$into]);
    $from === [] || billingSet($company, $fromId, ...['address' => null, 'ico' => null, 'dic' => null, ...$from]);
    $before = count(billingEvents($company));

    People::merge($company, $fromId, $intoId);

    expect(array_filter(billingColumns($company, $intoId)))->toBe($expected)
        ->and(array_slice(billingEvents($company), $before))->toBe($events);
})->with([
    'výsledný nemá nic, převezme vše' => [[], ['address' => billingAddress(), 'ico' => BILLING_ICO, 'dic' => BILLING_DIC], [
        'billing_street' => 'Lipová', 'billing_building_number' => '1522/53a', 'billing_city' => 'Hradec Králové',
        'billing_postal_code' => '50002', 'billing_country' => 'CZ', 'ico' => BILLING_ICO, 'dic' => BILLING_DIC,
    ], ['address', 'ico', 'dic']],
    'výsledný má jen DIČ, nic nepřevezme' => [['dic' => 'CZ12345678'], ['address' => billingAddress(), 'ico' => BILLING_ICO, 'dic' => BILLING_DIC], ['dic' => 'CZ12345678'], []],
    'sloučený nemá nic' => [['ico' => BILLING_ICO], [], ['ico' => BILLING_ICO], []],
    'nikdo nemá nic' => [[], [], [], []],
    'výsledný nemá nic, převezme název i IČO' => [[], ['ico' => BILLING_ICO, 'name' => 'Stavby Lipová s.r.o.'], ['billing_name' => 'Stavby Lipová s.r.o.', 'ico' => BILLING_ICO], ['name', 'ico']],
    'výsledný má jen název, nechá si ho a IČO nepřevezme' => [['name' => 'Horáková Interiéry'], ['ico' => BILLING_ICO, 'name' => 'Stavby Lipová s.r.o.'], ['billing_name' => 'Horáková Interiéry'], []],
]);

it('zastaralý návrh novější zápis nepřepíše: potvrzení starého návrhu Báry dá konflikt a DIČ zůstane', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');
    // Bára navrhla údaje bez DIČ nad verzí, kterou tehdy viděla.
    $proposal = billingAction($company, $person, billingAddress(), BILLING_ICO, null);
    // Řemeslník mezitím sám doplní DIČ.
    billingSet($company, $person, null, null, BILLING_DIC);

    $result = CompanyActions::run($company, $proposal);

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and(array_filter(billingColumns($company, $person)))->toBe(['dic' => BILLING_DIC])
        ->and(billingEvents($company))->toBe(['dic']);
});

it('zastaralá verze je konflikt dřív než pravidla akce: i se stejnými údaji nebo neplatným IČO', function (string $ico) {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');
    $stale = People::load($company, $person)['person']->version;
    billingSet($company, $person, null, BILLING_ICO, null);

    expect(CompanyActions::run($company, billingAction($company, $person, null, $ico, null, $stale))->outcome)->toBe(Outcome::Conflict);
})->with(['stejné údaje' => [BILLING_ICO], 'neplatné IČO' => ['08812348']]);

it('prázdná nebo bílá část adresy (i NBSP) se uloží jako žádná; adresa ze samých mezer je žádná adresa', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');
    $blank = new BusinessAddress('', " \u{00A0}", "\t", '  ', ' ');

    billingSet($company, $person, new BusinessAddress('Lipová', '', 'Brno', "\u{00A0}", ' '), null, null);
    $partial = billingColumns($company, $person);
    $result = CompanyActions::run($company, billingAction($company, $person, $blank, null, null));

    expect($partial)->toBe([
        'billing_name' => null, 'billing_street' => 'Lipová', 'billing_building_number' => null, 'billing_city' => 'Brno',
        'billing_postal_code' => null, 'billing_country' => null, 'ico' => null, 'dic' => null,
    ])
        ->and($result->data['changed'])->toBe(['address'])
        ->and(array_filter(billingColumns($company, $person)))->toBe([])
        ->and(billingEvents($company))->toBe(['address', 'address']);
});

it('fakturační název se uloží a do události jde jen pole; prázdný název je žádný', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');

    $result = CompanyActions::run($company, billingAction($company, $person, null, BILLING_ICO, null, name: 'Stavby Lipová s.r.o.'));
    $named = billingColumns($company, $person)['billing_name'];
    $cleared = CompanyActions::run($company, billingAction($company, $person, null, BILLING_ICO, null, name: "  \u{00A0}"));

    expect($result->data['changed'])->toBe(['name', 'ico'])
        ->and($named)->toBe('Stavby Lipová s.r.o.')
        ->and($cleared->data['changed'])->toBe(['name'])
        ->and(billingColumns($company, $person)['billing_name'])->toBeNull()
        ->and(billingEvents($company))->toBe(['name', 'ico', 'name'])
        ->and([People::events($company), $result->data])->toContainNoPersonalData(['Stavby Lipová s.r.o.', BILLING_ICO]);
});

it('název s mezerami na okrajích (i NBSP) se uloží bez nich a opakovaný zápis bez mezer není změna', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana Horáková', '+420777000111');

    billingSet($company, $person, new BusinessAddress(" Lipová\u{00A0}", null, "\tBrno ", null, null), null, null, name: "  Stavby Lipová s.r.o.\u{00A0}");
    $stored = billingColumns($company, $person);
    $again = CompanyActions::run($company, billingAction($company, $person, new BusinessAddress('Lipová', null, 'Brno', null, null), null, null, name: 'Stavby Lipová s.r.o.'));

    expect(array_filter($stored))->toBe(['billing_name' => 'Stavby Lipová s.r.o.', 'billing_street' => 'Lipová', 'billing_city' => 'Brno'])
        ->and($again->data['changed'])->toBe([])
        ->and(billingEvents($company))->toBe(['name', 'address']);
});
