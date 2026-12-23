<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\RecordIdentifierComplaint;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Identifiers\IdentifierFingerprint;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Stížnost příjemce jako na spam patří adrese ve firmě (#244, díl 5), ne řádku identifikátoru u člověka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | adresa se stížností odebraná a přidaná témuž člověku | nejde na ni psát, telefon a jiná adresa ano |
 * | odebraná a přidaná jinému člověku firmy | nejde na ni psát ani jemu |
 * | odebraná a z adresy přijde nová zpráva | nový člověk, na adresu nejde psát |
 * | stížnost přijde až po odebrání adresy | zapíše se bez události; znovu přidaná adresa je zablokovaná |
 * | další stížnost na znovu přidanou adresu | nic se nezapíše, platí první |
 * | sloučení lidí | stížnost jde s adresou na výsledného |
 * | výmaz člověka | zůstane jen otisk adresy a čas, znovu přidaná adresa je zablokovaná |
 * | otisk | jiný v každé firmě, pro každý druh a klíč aplikace |
 * | identifikátor načtený jen zčásti | chyba, ne „jde na něj psát“ |
 * | stejná adresa v jiné firmě | jde na ni psát, stížnost cizí firmy nevidí |
 * | stejná hodnota jiného druhu | nezablokuje se; vlastní stížnost se zapíše zvlášť |
 * | dvě adresy člověka, stížnost na jednu | druhá platí, dokud si nestěžuje i na ni |
 * | identifikátor bez načtených stížností | chyba, ne „jde na něj psát“ |
 * | víc lidí najednou | stížnosti načte jeden dotaz |
 */

const COMPLAINT_ADDRESS = 'jana@example.cz';

const COMPLAINT_OTHER_ADDRESS = 'jana.prace@example.cz';

/** Člověk s telefonem a e-maily. */
function complaintPerson(Company $company, string $name, string $phone, string ...$emails): string
{
    $id = People::create($company, $name, $phone);
    array_walk($emails, fn (string $email) => complaintAdd($company, $id, $email));

    return $id;
}

function complaintAdd(Company $company, string $personId, string $email = COMPLAINT_ADDRESS): void
{
    expect(People::run($company, new AddPersonIdentifier($personId, 'email', $email))->data['added'] ?? null)->toBeTrue();
}

function complaintRemove(Company $company, string $personId, string $email = COMPLAINT_ADDRESS): void
{
    expect(People::run($company, new RemovePersonIdentifier($personId, 'email', $email))->data['removed'] ?? null)->toBeTrue();
}

/** Stížnost na adresu; vrací `changed`. */
function complain(Company $company, string $email = COMPLAINT_ADDRESS): mixed
{
    return People::run($company, new RecordIdentifierComplaint(IdentifierFingerprint::of($company->id, 'email', $email)))->data['changed'] ?? null;
}

/** @return list<string> kontakty, na které jde člověku psát */
function complaintReachable(Company $company, string $personId): array
{
    return People::load($company, $personId)['person']->reachableIdentifiers()
        ->map(fn (PersonIdentifier $identifier) => $identifier->value_normalized)->sort()->values()->all();
}

it('odebraná a znovu přidaná adresa se stížností zůstane u téhož člověka zablokovaná, jiné kontakty platí', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS, COMPLAINT_OTHER_ADDRESS);
    expect(complaintReachable($a, $jana))->toBe(['+420777000111', COMPLAINT_OTHER_ADDRESS, COMPLAINT_ADDRESS])
        ->and(complain($a))->toBeTrue();

    complaintRemove($a, $jana);
    complaintAdd($a, $jana);

    expect(complaintReachable($a, $jana))->toBe(['+420777000111', COMPLAINT_OTHER_ADDRESS])
        ->and(People::load($a, $jana)['person']->complainedIdentifiers()->pluck('value_normalized')->all())->toBe([COMPLAINT_ADDRESS]);
});

it('adresa se stížností přidaná jinému člověku firmy je zablokovaná i u něj', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    $petr = complaintPerson($a, 'Petr Horák', '+420777000222');
    complain($a);

    complaintRemove($a, $jana);
    complaintAdd($a, $petr);

    expect(complaintReachable($a, $petr))->toBe(['+420777000222']);
});

it('zpráva z odebrané adresy se stížností založí nového člověka, na adresu mu ale psát nejde', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    complain($a);
    complaintRemove($a, $jana);

    $newcomer = CompanyActions::string(People::run($a, new ResolveSender('email', COMPLAINT_ADDRESS))->data['person_id'] ?? null, 'Akce nevrátila ID člověka.');

    expect($newcomer)->not->toBe($jana)
        ->and(complaintReachable($a, $newcomer))->toBe([])
        ->and(People::load($a, $newcomer)['person']->hasContact())->toBeFalse();
});

it('stížnost, která přijde až po odebrání adresy, se zapíše bez události a znovu přidaná adresa je zablokovaná', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    complaintRemove($a, $jana);

    expect(complain($a))->toBeTrue()
        ->and(People::events($a, 'person.identifier_complained'))->toBe([]);
    complaintAdd($a, $jana);

    expect(complaintReachable($a, $jana))->toBe(['+420777000111']);
});

it('další stížnost na znovu přidanou adresu nic nezapíše a platí čas první', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    $this->travelTo('2026-12-01 10:00:00');
    complain($a);
    complaintRemove($a, $jana);
    complaintAdd($a, $jana);
    $this->travelTo('2026-12-05 10:00:00');

    expect(complain($a))->toBeFalse()
        ->and(People::events($a, 'person.identifier_complained'))->toHaveCount(1)
        ->and(People::count($a, 'identifier_complaints'))->toBe(1)
        ->and(People::load($a, $jana)['person']->complainedIdentifiers()->sole()->complained_at?->toDateString())->toBe('2026-12-01');
});

it('po sloučení lidí je adresa se stížností zablokovaná u výsledného člověka', function () {
    [$a] = Companies::two();
    $from = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    $into = complaintPerson($a, 'Jana Horáková', '+420777000222');
    complain($a);

    People::merge($a, $from, $into);

    expect(complaintReachable($a, $into))->toBe(['+420777000111', '+420777000222']);
});

it('po výmazu člověka zůstane jen otisk adresy a čas: adresa ani odkaz na něj nikde u stížnosti nejsou a znovu přidaná je zablokovaná', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    $petr = complaintPerson($a, 'Petr Horák', '+420777000222');
    complain($a);

    expect(CompanyActions::run($a, new ErasePerson($jana), actor: Actor::tradesman($a->id, (string) Str::uuid7()))->ok())->toBeTrue();
    [$complaint, $records] = CompanyContext::run($a->id, fn () => [
        (array) DB::table('identifier_complaints')->sole(),
        (string) DB::table('action_invocations')->where('command_type', RecordIdentifierComplaint::class)->get()->toJson(),
    ]);
    complaintAdd($a, $petr);

    expect(array_keys($complaint))->toEqualCanonicalizing(['id', 'company_id', 'fingerprint', 'complained_at', 'created_at', 'updated_at'])
        ->and($complaint['fingerprint'])->toMatch('/^[a-f0-9]{64}$/')
        ->and($records)->toContain('RecordIdentifierComplaint')->not->toContain(COMPLAINT_ADDRESS)->not->toContain($jana)
        ->and(complaintReachable($a, $petr))->toBe(['+420777000222']);
});

it('otisk adresy je v každé firmě, pro každý druh a klíč aplikace jiný a bez klíče se nespočítá', function () {
    $fingerprint = fn (string $company = 'firma-a', string $type = 'email', string $value = COMPLAINT_ADDRESS) => IdentifierFingerprint::of($company, $type, $value);
    $first = $fingerprint();

    expect($fingerprint('FIRMA-A'))->toBe($first)
        ->and(array_unique([$first, $fingerprint('firma-b'), $fingerprint(type: 'phone'), $fingerprint(value: COMPLAINT_OTHER_ADDRESS)]))->toHaveCount(4);
    config(['app.key' => 'jiny-klic']);
    expect($fingerprint())->not->toBe($first);
});

it('stejná adresa v jiné firmě se stížností nezablokuje a stížnost není vidět', function () {
    [$a, $b] = Companies::two();
    complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    $theirs = complaintPerson($b, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    complain($a);

    expect(complaintReachable($b, $theirs))->toBe(['+420777000111', COMPLAINT_ADDRESS])
        ->and(People::count($a, 'identifier_complaints'))->toBe(1)
        ->and(People::count($b, 'identifier_complaints'))->toBe(0)
        ->and(complain($b))->toBeTrue('každá firma má vlastní stížnost');
});

it('firma A nezapíše stížnost firmě B', function () {
    [$a, $b] = Companies::two();

    expect(fn () => People::run($a, new InsertRow('identifier_complaints', [
        'id' => (string) Str::uuid7(), 'company_id' => $b->id, 'fingerprint' => IdentifierFingerprint::of($b->id, 'email', COMPLAINT_ADDRESS), 'complained_at' => now(),
    ])))->toThrow(QueryException::class, 'row-level security');
});

it('stížnost na stejnou hodnotu jiného druhu adresu nezablokuje', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);

    People::run($a, new InsertRow('identifier_complaints', [
        'id' => (string) Str::uuid7(), 'company_id' => $a->id, 'fingerprint' => IdentifierFingerprint::of($a->id, 'phone', COMPLAINT_ADDRESS), 'complained_at' => now(),
    ]));

    expect(complaintReachable($a, $jana))->toBe(['+420777000111', COMPLAINT_ADDRESS]);
});

it('stížnost se zapíše, i když na stejnou hodnotu jiného druhu už jedna je', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    People::run($a, new InsertRow('identifier_complaints', [
        'id' => (string) Str::uuid7(), 'company_id' => $a->id, 'fingerprint' => IdentifierFingerprint::of($a->id, 'phone', COMPLAINT_ADDRESS), 'complained_at' => now(),
    ]));

    expect(complain($a))->toBeTrue()
        ->and(People::count($a, 'identifier_complaints'))->toBe(2)
        ->and(People::events($a, 'person.identifier_complained'))->toHaveCount(1)
        ->and(complaintReachable($a, $jana))->toBe(['+420777000111']);
});

it('stížnost na jednu adresu nechá druhou dosažitelnou, dokud nepřijde i na ni; každá má svou událost', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS, COMPLAINT_OTHER_ADDRESS);

    expect(complain($a))->toBeTrue()
        ->and(People::events($a, 'person.identifier_complained'))->toHaveCount(1)
        ->and(complaintReachable($a, $jana))->toBe(['+420777000111', COMPLAINT_OTHER_ADDRESS])
        ->and(complain($a, COMPLAINT_OTHER_ADDRESS))->toBeTrue()
        ->and(People::events($a, 'person.identifier_complained'))->toHaveCount(2)
        ->and(complaintReachable($a, $jana))->toBe(['+420777000111']);
});

it('identifikátor bez načtených stížností neřekne, že na něj jde psát, ale skončí chybou', function () {
    [$a] = Companies::two();
    $jana = complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    complain($a);
    $identifier = People::load($a, $jana)['person']->complainedIdentifiers()->sole()->withoutRelations();

    expect(fn () => $identifier->complained_at)->toThrow(LogicException::class);
});

it('identifikátor načtený jen zčásti neřekne, že na něj jde psát, ale skončí chybou', function () {
    [$a] = Companies::two();
    complaintPerson($a, 'Jana Horáková', '+420777000111', COMPLAINT_ADDRESS);
    complain($a);
    $partial = CompanyContext::run($a->id, fn () => PersonIdentifier::query()->where('type', 'email')->sole(['id', 'type', 'value_normalized']));

    expect(fn () => $partial->complained_at)->toThrow(LogicException::class);
});

it('stížnosti víc lidí načte jeden dotaz', function () {
    [$a] = Companies::two();
    foreach (range(1, 3) as $i) {
        complaintPerson($a, "Zákazník {$i}", "+42077700011{$i}", "zakaznik{$i}@example.cz");
    }

    $queries = CompanyContext::run($a->id, function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Person::query()->with('identifiers')->get()->each(fn (Person $person) => $person->hasContact());
        DB::disableQueryLog();

        return array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query) => str_contains($query, 'identifier_complaints'));
    });

    expect($queries)->toHaveCount(1);
});
