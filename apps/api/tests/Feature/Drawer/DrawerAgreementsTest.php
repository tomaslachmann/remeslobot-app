<?php

use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Šev 1 (#295): přihrádka Dohody v pěti oddílech (návrh 33). Co smí Bára sama je do #58 prázdné, pravidla jsou
 * platné dohody, „Co se naučila“ je paměť, „Čeká na tvoje ano“ jsou čekající návrhy dohod a je jen, když něco
 * čeká, a pevné hranice jsou stálé kódy. Jen ke čtení.
 */

beforeEach(function () {
    $this->travelTo('2026-11-04 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
});

/** Přihrádka Dohody, jak ji čte přihlášený řemeslník. */
function drawerAgreements(mixed $test, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/agreements');
}

/** Návrh dohody z věty řemeslníka, který čeká v jeho rozhovoru; vrátí ID návrhu. */
function drawerRuleProposal(mixed $test, string $sentence): string
{
    return Proposals::id(Proposals::raise(
        $test->firm,
        'approval',
        ['command' => ['type' => 'agree_rule', 'input' => ['kind' => 'tone', 'scope_type' => 'company', 'sentence' => $sentence]]],
        $test->user->id,
        subjectType: 'conversation',
    ));
}

it('prázdná firma: žádná pravidla ani paměť, oddíl „Čeká na tvoje ano“ chybí a pevné hranice jsou vždy', function () {
    $agreements = drawerAgreements($this)->assertOk();

    ApiContract::matches($agreements, 'GET', '/companies/{company}/drawer/agreements');
    expect($agreements->json('autonomy'))->toBe([])
        ->and($agreements->json('rules'))->toBe([])
        ->and($agreements->json('learned'))->toBe(['items' => [], 'count' => 0, 'next_cursor' => null])
        ->and($agreements->json())->not->toHaveKey('waiting')
        ->and($agreements->json('fixed_boundaries.*.code'))->toBe(['money_never_alone', 'says_it_is_ai', 'quiet_hours', 'initiated_daily_limit', 'no_discount_cancel_document'])
        ->and($agreements->json('fixed_boundaries.3.per_day'))->toBe(InitiatedLimit::PER_DAY);
});

it('pravidla jsou platné dohody od nejnovější: věta, původ, rozsah se jménem, vynucená vs. volná a od kdy platí', function () {
    $novak = People::create($this->firm, 'Jan Novák', '777123456');
    $tone = Rules::id(Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům vykám.'));
    $this->travelTo('2026-11-04 10:00:00');
    $never = Rules::id(Rules::agree($this->firm, 'never_initiate', 'person', $novak, 'Novákovi sama nepiš.', ['forbids' => true]));

    $agreements = drawerAgreements($this)->assertOk();

    ApiContract::matches($agreements, 'GET', '/companies/{company}/drawer/agreements');
    expect($agreements->json('rules.*.rule_version_id'))->toBe([$never, $tone])
        ->and($agreements->json('rules.0'))->toBe([
            'rule_id' => Rules::version($this->firm, $never)->rule_id,
            'rule_version_id' => $never,
            'kind' => 'never_initiate',
            'sentence' => 'Novákovi sama nepiš.',
            'origin' => 'sentence',
            'scope' => ['type' => 'person', 'id' => $novak, 'label' => 'Jan Novák, +420 777 123 456'],
            'enforced' => true,
            'valid_from' => '2026-11-04T10:00:00.000000Z',
        ])
        ->and($agreements->json('rules.1.enforced'))->toBeFalse()
        ->and($agreements->json('rules.1.scope.label'))->toBe('celá firma');
});

it('nahrazená verze v pravidlech není', function () {
    $old = Rules::id(Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům tykám.'));
    $this->travelTo('2026-11-04 10:00:00');
    $new = Rules::id(Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům vykám.', supersedes: $old));

    expect(drawerAgreements($this)->json('rules.*.rule_version_id'))->toBe([$new]);
});

it('„Co se naučila“ je paměť od nejnovější ve tvaru výpisu záznamů; zapomenutá v ní není', function () {
    $forgotten = Memories::id(Memories::remember($this->firm, 'Materiál bereme u Hornbachu.'));
    $this->travel(1)->minutes();
    Memories::remember($this->firm, 'Mezi 12 a 13 má klid.');
    $this->travel(1)->minutes();
    Memories::remember($this->firm, 'Zákazníkům píše krátce a vyká.');
    Memories::forget($this->firm, $forgotten);

    $agreements = drawerAgreements($this)->assertOk();

    ApiContract::matches($agreements, 'GET', '/companies/{company}/drawer/agreements');
    expect($agreements->json('learned.items.*.title'))->toBe(['Zákazníkům píše krátce a vyká.', 'Mezi 12 a 13 má klid.'])
        ->and($agreements->json('learned.items.*.origin'))->toBe(['said', 'said'])
        ->and($agreements->json('learned.items.0.kind'))->toBe('memories')
        ->and($agreements->json('learned.count'))->toBe(2)
        ->and($agreements->json('learned.next_cursor'))->toBeNull();
});

it('„Čeká na tvoje ano“ nese jen čekající návrhy dohod; po odpovědi oddíl zase zmizí', function () {
    Proposals::question($this->firm, Proposals::room($this->firm));
    $proposal = drawerRuleProposal($this, 'Zákazníkům vykám.');

    $agreements = drawerAgreements($this)->assertOk();

    ApiContract::matches($agreements, 'GET', '/companies/{company}/drawer/agreements');
    expect($agreements->json('waiting.*.id'))->toBe([$proposal])
        ->and($agreements->json('waiting.0.type'))->toBe('approval')
        ->and($agreements->json('waiting.0.payload.command.type'))->toBe('agree_rule');

    Proposals::answer($this->firm, $this->user->id, $proposal, ['decision' => 'decline']);

    expect(drawerAgreements($this)->assertOk()->json())->not->toHaveKey('waiting');
});

it('dlaždice přihrádky nese počet platných dohod', function () {
    $tile = fn (): mixed => collect($this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk()->json('sections'))->firstWhere('name', 'agreements');

    expect($tile())->toBe(['name' => 'agreements', 'count' => 0]);

    Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům vykám.');
    Rules::agree($this->firm, 'never_initiate', 'person', People::create($this->firm, 'Jan Novák', '777123456'), 'Novákovi sama nepiš.', ['forbids' => true]);

    expect($tile())->toBe(['name' => 'agreements', 'count' => 2]);
});

it('firma A nevidí dohody, paměť ani návrhy firmy B a cizí firmu nepřečte', function () {
    $other = CompanyDetailsApi::owner($this);
    $otherFirm = Companies::find($other['company']);
    Rules::agree($otherFirm, 'tone', 'company', null, 'Zákazníkům tykám.');
    Memories::remember($otherFirm, 'Cizí paměť.');
    Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům vykám.');

    $own = drawerAgreements($this)->assertOk();

    expect($own->json('rules.*.sentence'))->toBe(['Zákazníkům vykám.'])
        ->and($own->json('learned.count'))->toBe(0);
    drawerAgreements($this, company: $other['company'])->assertNotFound();
});
