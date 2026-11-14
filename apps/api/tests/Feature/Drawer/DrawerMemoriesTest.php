<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Users\Actions\RenameUser;
use App\Domain\Users\Gender\AccountGender;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;

/*
 * Paměť v Šuplíku pro aplikaci (#285): „Co si pamatuju“ v detailu zakázky čte paměť k zakázce
 * i k jejímu zákazníkovi jedním výpisem, stejně jako se to Báře u zakázky vybaví. Pod pamětí je,
 * kdo z firmy to Báře řekl (zakladatel 11. 11. 2026: „Ano, jménem“), a dokdy platí. Kdo to řekl,
 * dostane jen člen firmy v aplikaci; model ani nikdo, kdo za člena nejedná, ne.
 */

beforeEach(function () {
    $this->travelTo('2026-11-02 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->customer = People::create($this->firm, 'Jana Horáková', '+420777000111');
    $this->job = Jobs::create($this->firm, $this->customer, 'Podlaha 2026', 'Na Ořechovce 14, Praha');
});

/** Výpis paměti přihlášeného řemeslníka s filtry. */
function drawerMemories(mixed $test, array $filters = []): TestResponse
{
    return $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/records?".http_build_query(['kind' => 'memories', 'filters' => $filters]))->assertOk();
}

/**
 * Řádky výpisu paměti čtené za `$actor` přes registr, jak je dostane aplikace i model.
 *
 * @return list<RecordRow>
 */
function memoryRowsFor(mixed $test, Actor $actor): array
{
    return CompanyContext::run($test->company, fn () => app(RecordKinds::class)->list(app(RecordKinds::class)->query('memories'), $actor)->items);
}

it('paměť zakázky nese i to, co Bára ví o jejím zákazníkovi; jiná zakázka téhož zákazníka ani jiný zákazník ne', function () {
    $other = People::create($this->firm, 'Karel Malý', '+420777000222');
    $bathroom = Jobs::create($this->firm, $this->customer, 'Koupelna 2024', 'Na Ořechovce 14, Praha');
    Memories::remember($this->firm, 'Chce šedý vinyl, i do chodby.', 'job', $this->job);
    $this->travel(1)->minutes();
    Memories::remember($this->firm, 'Zvonit dvakrát, mají psa.', 'person', $this->customer);
    Memories::remember($this->firm, 'Spáry bílé.', 'job', $bathroom);
    Memories::remember($this->firm, 'Volat jen dopoledne.', 'person', $other);
    Memories::remember($this->firm, 'Materiál bereme u Hornbachu.');

    $memories = drawerMemories($this, ['job_id' => $this->job]);

    expect($memories->json('items.*.title'))->toBe(['Zvonit dvakrát, mají psa.', 'Chce šedý vinyl, i do chodby.'])
        ->and($memories->json('count'))->toBe(2)
        // Model si zúží jen na zakázku samu.
        ->and(drawerMemories($this, ['job_id' => $this->job, 'subject' => 'job'])->json('items.*.title'))->toBe(['Chce šedý vinyl, i do chodby.']);
    ApiContract::matches($memories, 'GET', '/companies/{company}/drawer/records');
});

it('pod pamětí je, kdo z firmy to Báře řekl: kolega jménem, ten, kdo čte, jako „ty“; když se to neví nebo kolega nemá jméno, nic', function () {
    $janasAccount = Companies::user();
    Companies::addMember($this->firm, $janasAccount, 'member');
    $namelessAccount = Companies::user();
    Companies::addMember($this->firm, $namelessAccount, 'member');
    expect(app(Actions::class)->run(Actor::user($namelessAccount->id), new RenameUser(''))->ok())->toBeTrue();
    Memories::remember($this->firm, 'Faktury posíláme v pátek.', actor: Actor::assistantFor($this->company, $janasAccount->id));
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.', actor: Actor::tradesman($this->company, $janasAccount->id));
    Memories::remember($this->firm, 'Spáry děláme šedé.', actor: Actor::assistantFor($this->company, $this->user->id));
    Memories::remember($this->firm, 'Kolínko je přechodová lišta.', 'tradesman', $this->user->id, 'vocabulary', actor: Actor::assistantFor($this->company, $this->user->id));
    Memories::remember($this->firm, 'Sklad je v Brně.', actor: Actor::system($this->company));
    Memories::remember($this->firm, 'Dodávka parkuje ve dvoře.', actor: Actor::assistantFor($this->company, $namelessAccount->id));

    $memories = drawerMemories($this);
    $authors = array_column(array_map(fn (array $row) => [$row['title'], $row['memory']['author']], $memories->json('items')), 1, 0);

    // Pořadí řádků zkouší `MemoriesRecordKindTest`, tady jen co je pod kterou pamětí.
    expect($authors)->toEqual([
        'Dodávka parkuje ve dvoře.' => null,
        'Sklad je v Brně.' => null,
        'Kolínko je přechodová lišta.' => ['you' => true, 'name' => null, 'gender' => 'female'],
        'Spáry děláme šedé.' => ['you' => true, 'name' => null, 'gender' => 'female'],
        'Lepidlo bereme u Nováka.' => ['you' => false, 'name' => $janasAccount->name, 'gender' => null],
        'Faktury posíláme v pátek.' => ['you' => false, 'name' => $janasAccount->name, 'gender' => null],
    ]);
    ApiContract::matches($memories, 'GET', '/companies/{company}/drawer/records');
});

it('s autorem jde jeho rod: kolegyně je „female“ tomu, kdo čte, i sama sobě; účet bez rodu má `null`', function () {
    $janasAccount = Companies::user(['gender' => AccountGender::Female]);
    Companies::addMember($this->firm, $janasAccount, 'member');
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.', actor: Actor::tradesman($this->company, $janasAccount->id));
    Memories::remember($this->firm, 'Spáry děláme šedé.', actor: Actor::assistantFor($this->company, $this->user->id));

    $memories = drawerMemories($this);
    $authors = array_column(array_map(fn (array $row) => [$row['title'], $row['memory']['author']], $memories->json('items')), 1, 0);
    $forJana = array_column(array_map(fn (RecordRow $row) => [$row->title, $row->toArray()['memory']['author'] ?? null], memoryRowsFor($this, Actor::assistantFor($this->company, $janasAccount->id))), 1, 0);

    expect($authors)->toEqual([
        'Spáry děláme šedé.' => ['you' => true, 'name' => null, 'gender' => 'female'],
        'Lepidlo bereme u Nováka.' => ['you' => false, 'name' => $janasAccount->name, 'gender' => 'female'],
    ])->and($forJana['Lepidlo bereme u Nováka.'])->toBe(['you' => true, 'name' => null, 'gender' => AccountGender::Female]);
    ApiContract::matches($memories, 'GET', '/companies/{company}/drawer/records');
});

it('paměť nese, dokdy platí; prošlou Šuplík ukazuje dál, řádek jiného druhu pole paměti nemá', function () {
    CompanyActions::run($this->firm, new RememberMemory('person', $this->customer, 'fact', 'Do pátku je na chalupě.', 'said', validUntil: '2026-11-06T18:00:00+01:00'));
    Memories::remember($this->firm, 'Zvonit dvakrát, mají psa.', 'person', $this->customer);
    $this->travelTo('2026-11-09 09:00:00');

    $memories = drawerMemories($this, ['person_id' => $this->customer]);
    $until = array_column(array_map(fn (array $row) => [$row['title'], $row['memory']['valid_until']], $memories->json('items')), 1, 0);
    $jobs = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records?kind=jobs")->assertOk();

    expect($until)->toEqual(['Zvonit dvakrát, mají psa.' => null, 'Do pátku je na chalupě.' => '2026-11-06T18:00:00+01:00'])
        ->and($jobs->json('items.0'))->not->toHaveKey('memory');
    ApiContract::matches($jobs, 'GET', '/companies/{company}/drawer/records');
});

it('model dostane řádek paměti bez autora a platnosti; kdo za žádného člena nejedná, autora nedostane', function () {
    $janasAccount = Companies::user();
    Companies::addMember($this->firm, $janasAccount, 'member');
    Memories::remember($this->firm, 'Faktury posíláme v pátek.', actor: Actor::assistantFor($this->company, $janasAccount->id));

    $forBara = memoryRowsFor($this, Actor::assistantFor($this->company, $this->user->id))[0];

    expect($forBara->toArray()['memory'] ?? null)->toBe(['author' => ['you' => false, 'name' => $janasAccount->name, 'gender' => null], 'valid_until' => null])
        ->and($forBara->forModel())->not->toHaveKey('memory')
        ->and(json_encode($forBara->forModel()))->not->toContain($janasAccount->name)
        // Hlídač ani strana zákazníka za člena nečtou: jméno kolegy nedostanou ani v pohledu pro aplikaci.
        ->and(memoryRowsFor($this, Actor::assistant($this->company))[0]->toArray()['memory'] ?? null)->toBe(['author' => null, 'valid_until' => null])
        ->and(memoryRowsFor($this, Actor::customerLink($this->company, $this->customer))[0]->toArray()['memory'] ?? null)->toBe(['author' => null, 'valid_until' => null]);
});
