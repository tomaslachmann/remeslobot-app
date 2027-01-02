<?php

use App\Domain\Drawer\Sections\Agreements\Agreements;
use App\Domain\Proposals\Commands\EndRule\EndRuleCommand;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Activities\OptionalActivity;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Šev 1 (#295): přihrádka Dohody v pěti oddílech (návrh 33). Co smí Bára sama čte dohody o samostatnosti; registrovaná
 * firma má od prvního dne výchozí dohodu o termínech (#1791), ostatní testy ji z pravidel vynechávají. Pravidla jsou
 * platné dohody, „Co se naučila“ je paměť, „Čeká na tvoje ano“ jsou čekající návrhy dohod a je jen, když něco
 * čeká, a pevné hranice jsou stálé kódy. Vypínač dohody (#2538) se
 * napřed zeptá větou karty zrušení a pak dohodu ukončí; jinak je přihrádka jen ke čtení.
 */

beforeEach(function () {
    $this->travelTo('2026-11-04 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
});

/**
 * Pravidla přihrádky v pořadí výpisu bez výchozích dohod z registrace (o odpovědích zákazníkům, #1446).
 *
 * @return list<array<string, mixed>>
 */
function drawerOwnRules(TestResponse $agreements): array
{
    return array_values(array_filter((array) $agreements->json('rules'), fn (array $rule): bool => $rule['origin'] !== 'default'));
}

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

it('nová firma: jen výchozí dohody o termínech, o částce a splatnosti faktury o zprávách, které Bára zahajuje sama (#2023), a o potvrzení přijetí a připomínání nabídek (#56), žádná paměť, oddíl „Čeká na tvoje ano“ chybí a pevné hranice jsou vždy', function () {
    $agreements = drawerAgreements($this)->assertOk();

    ApiContract::matches($agreements, 'GET', '/companies/{company}/drawer/agreements');
    // Zakladatel 9. 12. 2026: oblast bez dohody se ukáže jako „vždy se zeptá“ (úroveň ask), ne jako chybějící.
    expect($agreements->json('autonomy'))->toBe([
        ['area' => 'appointments', 'level' => 'act', 'allows' => true],
        ['area' => 'money', 'level' => 'ask', 'allows' => false],
        ['area' => 'invoice_facts', 'level' => 'act', 'allows' => true],
        ['area' => 'messages', 'level' => 'act', 'allows' => true],
        // Potvrzení přijetí zprávy (#56), zakladatel 25. 12. 2026.
        ['area' => 'message_receipts', 'level' => 'act', 'allows' => true],
        // Podklady pro účetní výchozí dohodu nemají (#1626).
        ['area' => 'accountant_pack', 'level' => 'ask', 'allows' => false],
        // Připomenutí nabídky bez reakce (#56): „sama a dá vědět“, zakladatel 17. 12. 2026.
        ['area' => 'quote_follow_ups', 'level' => 'act', 'allows' => true],
        ['area' => 'papers', 'level' => 'ask', 'allows' => false],
    ])
        // Výchozí dohody o samostatnosti ukazuje jen přehled, v pravidlech se neopakují. Dohody o odpovědích zákazníkům (#1446) a o činnostech (#2538, #2540) v nich jsou.
        ->and($agreements->json('rules.*.sentence'))->toEqualCanonicalizing(['Zákazníkům odpovídej rovnou, jen co potřebuje můj souhlas, mi napřed ukaž.', ...array_map(fn (OptionalActivity $activity): string => $activity->sentence(true), app(OptionalActivities::class)->all())])
        ->and($agreements->json('rules.0.origin'))->toBe('default')
        ->and($agreements->json('learned'))->toBe(['items' => [], 'count' => 0, 'next_cursor' => null])
        ->and($agreements->json())->not->toHaveKey('waiting')
        ->and($agreements->json('fixed_boundaries.*.code'))->toBe(['money_never_alone', 'says_it_is_ai', 'quiet_hours', 'initiated_daily_limit', 'no_discount_cancel_document'])
        // Čísla ve větách hranic jsou od vlastníků: noční zeď a strop zahajovaných zpráv.
        ->and($agreements->json('fixed_boundaries.2'))->toBe(['code' => 'quiet_hours', 'from' => '22:00', 'until' => '06:00'])
        ->and($agreements->json('fixed_boundaries.3'))->toBe(['code' => 'initiated_daily_limit', 'per_day' => InitiatedLimit::PER_DAY]);
});

it('pravidla jsou platné dohody od nejnovější: věta, původ, rozsah se jménem, vynucená vs. volná a od kdy platí', function () {
    $novak = People::create($this->firm, 'Jan Novák', '777123456');
    $tone = Rules::id(Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům vykám.'));
    $this->travelTo('2026-11-04 10:00:00');
    $never = Rules::id(Rules::agree($this->firm, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => true]));

    $agreements = drawerAgreements($this)->assertOk();

    ApiContract::matches($agreements, 'GET', '/companies/{company}/drawer/agreements');
    $rules = drawerOwnRules($agreements);
    expect(array_column($rules, 'rule_version_id'))->toBe([$never, $tone])
        ->and($rules[0])->toBe([
            'rule_id' => Rules::version($this->firm, $never)->rule_id,
            'rule_version_id' => $never,
            'kind' => 'never_initiate',
            'sentence' => 'Sama nezahajuj zprávy.',
            'origin' => 'sentence',
            'scope' => ['type' => 'person', 'id' => $novak, 'label' => 'Jan Novák, +420 777 123 456'],
            'enforced' => true,
            'valid_from' => '2026-11-04T10:00:00.000000Z',
        ])
        ->and($rules[1]['enforced'])->toBeFalse()
        ->and($rules[1]['scope']['label'])->toBe('celá firma');
});

it('dohoda o samostatnosti firmy je jen v „Co smí Bára sama“; ta pro člověka a běžné pravidlo zůstávají v pravidlech', function () {
    $novak = People::create($this->firm, 'Jan Novák', '777123456');
    $tone = Rules::id(Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům vykám.'));
    $forPerson = Rules::id(Rules::agree($this->firm, 'autonomy', 'person', $novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']));
    Rules::agree($this->firm, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);

    $agreements = drawerAgreements($this)->assertOk();

    expect(collect($agreements->json('autonomy'))->pluck('area')->all())->toContain('messages', 'appointments')
        ->and(array_column(drawerOwnRules($agreements), 'rule_version_id'))->toEqualCanonicalizing([$forPerson, $tone]);
});

it('dohoda o samostatnosti, kterou přehled neukáže (každou oblast přebije konkrétnější), zůstává v pravidlech', function () {
    $this->travelTo(now()->addMinute());
    $general = Rules::id(Rules::agree($this->firm, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask']));
    $this->travelTo(now()->addMinutes(2));
    Rules::agree($this->firm, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    $this->travelTo(now()->addMinutes(3));
    Rules::agree($this->firm, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']);
    $this->travelTo(now()->addMinutes(4));
    Rules::agree($this->firm, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments']);
    $this->travelTo(now()->addMinutes(5));
    Rules::agree($this->firm, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'invoice_facts']);
    $this->travelTo(now()->addMinutes(6));
    Rules::agree($this->firm, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'accountant_pack']);
    $this->travelTo(now()->addMinutes(7));
    Rules::agree($this->firm, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'quote_follow_ups']);
    // Výchozí „zeptej se“ o dokumentech (#2288) obecné „zeptej se“ neukončilo, takže ji novější dohoda musí nahradit.
    $default = array_find(CompanyContext::run($this->firm->id, fn () => app(RulesInEffect::class)->everything()), fn (RuleInEffect $rule): bool => ($rule->params['topic'] ?? null) === 'papers');
    Rules::id(Rules::agree($this->firm, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'papers'], supersedes: $default?->versionId));

    $agreements = drawerAgreements($this)->assertOk();

    expect(collect($agreements->json('autonomy'))->pluck('area')->all())->toEqualCanonicalizing(['accountant_pack', 'appointments', 'invoice_facts', 'messages', 'money', 'papers', 'quote_follow_ups', 'message_receipts'])
        ->and(array_column(drawerOwnRules($agreements), 'rule_version_id'))->toBe([$general]);
});

it('nahrazená verze v pravidlech není', function () {
    $old = Rules::id(Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům tykám.'));
    $this->travelTo('2026-11-04 10:00:00');
    $new = Rules::id(Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům vykám.', supersedes: $old));

    expect(array_column(drawerOwnRules(drawerAgreements($this)), 'rule_version_id'))->toBe([$new]);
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

    $defaults = count(app(DefaultAgreements::class)->forNewCompany());
    expect($tile())->toBe(['name' => 'agreements', 'count' => $defaults]);

    $tone = Rules::id(Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům vykám.'));
    $never = Rules::id(Rules::agree($this->firm, 'never_initiate', 'person', People::create($this->firm, 'Jan Novák', '777123456'), 'Novákovi sama nepiš.', ['forbids' => true]));

    expect($tile())->toBe(['name' => 'agreements', 'count' => $defaults + 2]);

    // Nahrazená ani ukončená dohoda už neplatí.
    $this->travel(1)->minutes();
    Rules::id(Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům tykám.', supersedes: $tone));
    expect($tile())->toBe(['name' => 'agreements', 'count' => $defaults + 2]);

    expect(CompanyActions::run($this->firm, new EndRule($never), actor: Rules::tradesman($this->firm))->ok())->toBeTrue()
        ->and($tile())->toBe(['name' => 'agreements', 'count' => $defaults + 1]);
});

it('firma A nevidí dohody, paměť ani návrhy firmy B a cizí firmu nepřečte', function () {
    $other = CompanyDetailsApi::owner($this);
    $otherFirm = Companies::find($other['company']);
    Rules::agree($otherFirm, 'tone', 'company', null, 'Zákazníkům tykám.');
    Memories::remember($otherFirm, 'Cizí paměť.');
    Proposals::raise($otherFirm, 'approval', ['command' => ['type' => 'agree_rule', 'input' => ['kind' => 'tone', 'scope_type' => 'company', 'sentence' => 'Zákazníkům tykám.']]], $other['user']->id, subjectType: 'conversation');
    Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům vykám.');

    $own = drawerAgreements($this)->assertOk();

    expect(array_column(drawerOwnRules($own), 'sentence'))->toBe(['Zákazníkům vykám.'])
        ->and($own->json('learned.count'))->toBe(0)
        ->and($own->json())->not->toHaveKey('waiting')
        // Návrh ve firmě B opravdu čeká: její vlastník ho v oddílu má.
        ->and(drawerAgreements($this, $other['token'], $other['company'])->assertOk()->json('waiting'))->toHaveCount(1);
    drawerAgreements($this, company: $other['company'])->assertNotFound();
});

it('změněné okno zpráv firmy na pevné hranice nesáhne: pevná je jen noční zeď', function () {
    Outbound::window($this->firm, [1 => [['07:00', '19:00']], 6 => [['07:00', '19:00']]]);

    expect(drawerAgreements($this)->assertOk()->json('fixed_boundaries.2'))->toBe(['code' => 'quiet_hours', 'from' => '22:00', 'until' => '06:00']);
});

it('„Co se naučila“ ukáže dvacet nejnovějších a kurzor naváže na výpis záznamů druhu memories', function () {
    foreach (range(1, Agreements::LEARNED_LIMIT + 1) as $number) {
        Memories::remember($this->firm, "Paměť číslo {$number}.");
        $this->travel(1)->minutes();
    }

    $learned = drawerAgreements($this)->assertOk()->json('learned');
    $rest = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records?".http_build_query(['kind' => 'memories', 'cursor' => $learned['next_cursor']]))->assertOk();

    expect($learned['items'])->toHaveCount(Agreements::LEARNED_LIMIT)
        ->and($learned['count'])->toBe(Agreements::LEARNED_LIMIT + 1)
        ->and($learned['items'][0]['title'])->toBe('Paměť číslo 21.')
        ->and($rest->json('items.*.title'))->toBe(['Paměť číslo 1.'])
        ->and($rest->json('next_cursor'))->toBeNull();
});

it('kolega nedostane paměť o řemeslníkovi ani návrh dohody z jeho soukromého rozhovoru; řemeslník sám ano', function () {
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    Memories::remember($this->firm, 'Materiál bereme u Hornbachu.');
    $this->travel(1)->minutes();
    Memories::remember($this->firm, 'Mezi 12 a 13 má klid.', 'tradesman', $this->user->id, 'preference');
    $proposal = drawerRuleProposal($this, 'Zákazníkům vykám.');
    Rules::agree($this->firm, 'tone', 'company', null, 'Zákazníkům tykám.');

    $mine = drawerAgreements($this)->assertOk();
    $theirs = drawerAgreements($this, $colleagueToken)->assertOk();

    expect($mine->json('learned.items.*.title'))->toBe(['Mezi 12 a 13 má klid.', 'Materiál bereme u Hornbachu.'])
        ->and($mine->json('waiting.*.id'))->toBe([$proposal])
        ->and($theirs->json('learned.items.*.title'))->toBe(['Materiál bereme u Hornbachu.'])
        ->and($theirs->json('learned.count'))->toBe(1)
        ->and($theirs->json())->not->toHaveKey('waiting')
        // Dohody jsou firmy: vidí je každý aktivní člen.
        ->and(array_column(drawerOwnRules($theirs), 'sentence'))->toBe(['Zákazníkům tykám.']);
});

it('vypínač se zeptá stejnou větou jako karta zrušení, dohodu ukončí a místo ní nic nezapíše; opakování nic nezmění', function () {
    // Výchozí dohoda o podkladech pro účetní z registrace.
    $version = (string) collect(drawerAgreements($this)->json('rules'))->firstWhere('sentence', 'Podklady pro účetní chystej každý měsíc.')['rule_version_id'];
    $this->travel(1)->minutes();
    $url = "/api/companies/{$this->company}/drawer/agreements/{$version}";
    $versions = Rules::count($this->firm);

    $asked = $this->withToken($this->token)->getJson("{$url}/ending")->assertOk();
    ApiContract::matches($asked, 'GET', '/companies/{company}/drawer/agreements/{version}/ending');
    expect($asked->json('question'))->toBe(CompanyContext::run($this->company, fn () => app(EndRuleCommand::class)->text(['rule_version_id' => $version])))
        ->toBe('Přestanu se řídit: „Podklady pro účetní chystej každý měsíc.“ Platí pro: celá firma. Pak platí: „Podklady pro účetní nechystej.“')
        ->and(drawerAgreements($this)->json('rules.*.rule_version_id'))->toContain($version);

    $key = (string) Str::uuid7();
    foreach ([1, 2] as $attempt) {
        $ended = $this->withToken($this->token)->withHeader('Idempotency-Key', $key)->postJson("{$url}/end")->assertNoContent();
        ApiContract::matches($ended, 'POST', '/companies/{company}/drawer/agreements/{version}/end');
    }

    expect(drawerAgreements($this)->json('rules.*.rule_version_id'))->not->toContain($version)
        ->and(Rules::count($this->firm))->toBe($versions);
    $this->withToken($this->token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson("{$url}/end")->assertUnprocessable()->assertJsonPath('code', 'rule_already_ended');
    $this->withToken($this->token)->getJson("{$url}/ending")->assertUnprocessable()->assertJsonPath('code', 'rule_not_in_force');
});

it('vypínač dohodu jiné firmy neukáže ani neukončí', function () {
    $other = Companies::create('Cizí firma');
    $version = Rules::activity($other, true);
    $url = "/api/companies/{$this->company}/drawer/agreements/{$version}";

    $this->withToken($this->token)->getJson("{$url}/ending")->assertUnprocessable()->assertJsonPath('code', 'rule_not_in_force');
    $this->withToken($this->token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson("{$url}/end")->assertNotFound();

    expect(Rules::inEffect($other, 'activity')?->versionId)->toBe($version);
});
