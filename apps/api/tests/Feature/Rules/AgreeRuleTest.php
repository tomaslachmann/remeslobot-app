<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Potvrzení dohody řemeslníkem a nahrazení verze (#259): neměnné verze s původem a rozsahem,
 * nahrazení ukončí platnost staré verze a nesmaže ji. Řádek 3 tabulky testů #259.
 */

// Řádek 3.
it('nová dohoda odporuje staré na stejné úrovni: nabídka nahrazení, stará valid_during ukončena, nesmazána', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-11-04 08:00');
    $old = Rules::id(Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]));
    $this->travelTo('2026-11-04 09:00');

    $offer = Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => false]);
    $superseding = Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => false], supersedes: $old);
    $new = Rules::id($superseding);

    expect($offer->outcome)->toBe(Outcome::Rejected)
        ->and($superseding->data['version'])->toBe(2)
        ->and(Rules::stored($a, $new)['rule_id'])->toBe($superseding->data['rule_id'])
        ->and($offer->data)->toMatchArray(['code' => 'rule_conflict', 'conflicting_rule_version_id' => $old])
        ->and(Rules::version($a, $old))
        ->valid_from->toStartWith('2026-11-04 08:00:00')
        ->valid_until->toStartWith('2026-11-04 09:00:00')
        ->canonical_sentence->toBe('Sama nezahajuj zprávy.')
        ->and(Rules::version($a, $new))
        ->supersedes_id->toBe($old)
        ->rule_id->toBe(Rules::version($a, $old)->rule_id)
        ->valid_from->toStartWith('2026-11-04 09:00:00')
        ->valid_until->toBeNull()
        ->and(Rules::count($a))->toBe(2)
        ->and(Rules::count($a, 'rules'))->toBe(1)
        ->and(Rules::inEffect($a, 'never_initiate', new RuleTarget))->versionId->toBe($new);
});

it('potvrzení zapíše verzi s původem, potvrzením a událostí bez věty', function () {
    $a = Companies::create('Hájek podlahy');
    $tradesman = Rules::tradesman($a);
    $novak = People::create($a, 'Jan Novák', '777123456');
    $ref = (string) Str::uuid7();

    $result = CompanyActions::run($a, new AgreeRule('tone', 'person', strtoupper($novak), '  Novákovi vykám. ', 'proposal', originRef: strtoupper($ref)), actor: $tradesman);
    $id = Rules::id($result);

    expect(CompanyActions::events($a, 'rule.'))->toEqual([[
        'type' => 'rule.agreed',
        'aggregate_id' => $result->data['rule_id'],
        'payload' => ['rule_version_id' => $id, 'kind' => 'tone', 'scope_type' => 'person', 'origin' => 'proposal', 'supersedes_id' => null],
    ]])->and(Rules::version($a, $id)->canonical_sentence)->toBe('Novákovi vykám.')
        ->and(Rules::inEffect($a, 'tone', new RuleTarget($novak)))->scopeId->toBe($novak)
        ->and(Rules::stored($a, $id))->toMatchArray([
            'origin' => 'proposal',
            'origin_ref' => $ref,
            'confirmed_by' => $tradesman->id,
            'scope_id' => $novak,
            'params' => '{}',
        ]);
});

it('dohodu potvrzuje jen řemeslník; parťák ji jen navrhne', function () {
    $a = Companies::create('Hájek podlahy');

    $system = Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.', actor: Actor::system($a->id));

    expect($system->data['code'] ?? null)->toBe('tradesman_only')
        ->and(Rules::count($a))->toBe(0)
        ->and(is_subclass_of(AgreeRule::class, AlwaysConfirm::class))->toBeTrue();
});

it('vstup dohody ověří druh, rozsah, parametry, původ a větu', function (array $input, string $code) {
    $a = Companies::create('Hájek podlahy');
    $input = [...['kind' => 'tone', 'scopeType' => 'company', 'scopeId' => null, 'canonicalSentence' => 'Zákazníkům tykám.', 'origin' => 'sentence', 'params' => [], 'originRef' => null], ...$input];

    $result = CompanyActions::run($a, new AgreeRule(...$input), actor: Rules::tradesman($a));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(Rules::count($a))->toBe(0);
})->with([
    'neznámý druh' => [['kind' => 'free_text'], 'unknown_rule_kind'],
    'neznámý rozsah' => [['scopeType' => 'team'], 'invalid_rule_scope'],
    'tón pro roli' => [['scopeType' => 'role', 'scopeId' => 'customer'], 'scope_not_allowed'],
    'neznámá role' => [['kind' => 'never_initiate', 'params' => ['forbids' => true], 'scopeType' => 'role', 'scopeId' => 'boss'], 'invalid_rule_scope'],
    'neznámá skupina' => [['kind' => 'never_initiate', 'params' => ['forbids' => true], 'scopeType' => 'group', 'scopeId' => 'vip'], 'invalid_rule_scope'],
    'cizí ID firmy' => [['scopeId' => '0190a0a0-0000-7000-8000-000000000000'], 'invalid_rule_scope'],
    'tón s parametry' => [['params' => ['formal' => true]], 'invalid_rule_params'],
    'nikdy nezahajuj bez forbids' => [['kind' => 'never_initiate'], 'invalid_rule_params'],
    'forbids není ano/ne' => [['kind' => 'never_initiate', 'params' => ['forbids' => 'yes']], 'invalid_rule_params'],
    'forbids s neznámým parametrem' => [['kind' => 'never_initiate', 'params' => ['forbids' => true, 'channel' => 'sms']], 'invalid_rule_params'],
    'neznámý původ' => [['origin' => 'customer'], 'invalid_rule_origin'],
    'původ ze sloučení lidí' => [['origin' => 'person_merge'], 'invalid_rule_origin'],
    'původ bez UUID' => [['originRef' => 'zprava-1'], 'invalid_rule_origin'],
    'prázdná věta' => [['canonicalSentence' => "  \n"], 'canonical_sentence_required'],
]);

it('firemní dohoda smí uvést ID vlastní firmy', function () {
    $a = Companies::create('Hájek podlahy');

    $id = Rules::id(Rules::agree($a, 'tone', 'company', strtoupper($a->id), 'Zákazníkům tykám.'));

    expect(Rules::inEffect($a, 'tone', new RuleTarget))->versionId->toBe($id)->scopeId->toBe($a->id);
});

it('volné druhy se na stejné úrovni nahrazení nenabízí, vynucené na jiné úrovni také ne', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.'));
    Rules::id(Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]));

    Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.'));
    Rules::id(Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => false]));

    expect(Rules::count($a))->toBe(4);
});

it('nahradit jde jen platnou verzi na stejné úrovni', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $this->travelTo('2026-11-04 08:00');
    $old = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.'));
    $this->travelTo('2026-11-04 09:00');
    Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.', supersedes: $old));

    expect(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.', supersedes: $old)->data['code'] ?? null)->toBe('rule_version_not_current')
        ->and(Rules::agree($a, 'tone', 'person', $novak, 'Novákovi tykám.', supersedes: Rules::id(Rules::agree($a, 'tone', 'company', null, 'Tykám.')))->data['code'] ?? null)->toBe('supersede_other_scope')
        ->and(Rules::count($a))->toBe(3);
});

it('nahradit jde jen dohodu stejného druhu: dohoda o tónu vynucený zákaz neukončí', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-11-04 08:00');
    $never = Rules::id(Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]));
    $this->travelTo('2026-11-04 09:00');

    $result = Rules::agree($a, 'tone', 'company', null, 'Tykám.', supersedes: $never);

    expect($result->data['code'] ?? null)->toBe('supersede_other_kind')
        ->and(Rules::version($a, $never)->valid_until)->toBeNull()
        ->and(Rules::inEffect($a, 'never_initiate', new RuleTarget))->versionId->toBe($never)
        ->and(Rules::count($a))->toBe(1);
});

it('stejný typ rozsahu pro jiného člověka: vynucená dohoda nekoliduje a nahradit ji nejde', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $svoboda = People::create($a, 'Petr Svoboda', '602111222');
    $this->travelTo('2026-11-04 08:00');
    $forNovak = Rules::id(Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => true]));
    Rules::id(Rules::agree($a, 'never_initiate', 'person', $svoboda, Rules::COMPOSED, ['forbids' => true]));
    $this->travelTo('2026-11-04 09:00');

    $result = Rules::agree($a, 'never_initiate', 'person', $svoboda, Rules::COMPOSED, ['forbids' => false], supersedes: $forNovak);

    expect($result->data['code'] ?? null)->toBe('supersede_other_scope')
        ->and(Rules::version($a, $forNovak)->valid_until)->toBeNull()
        ->and(Rules::count($a))->toBe(2);
});

it('verzi ukončené nebo vypnuté dohody nahradit nejde', function (RuleState $state) {
    $a = Companies::create('Hájek podlahy');
    $row = Rules::row($a, Rules::identity($a, $state), 'tone', 'Zákazníkům tykám.', '[2026-11-01 00:00:00+00,)');
    Rules::run($a, new InsertRow('rule_versions', $row));

    expect(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.', supersedes: $row['id'])->data['code'] ?? null)->toBe('rule_version_not_current')
        ->and(Rules::version($a, $row['id'])->valid_until)->toBeNull();
})->with([RuleState::Ended, RuleState::DisabledAuto]);

it('zákazy různých oblastí na stejném rozsahu platí vedle sebe, stejná oblast nabídne nahrazení (#260)', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '+420777123456');
    $this->travelTo('2026-11-04 08:00');
    $money = Rules::id(Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']));
    $appointments = Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => true, 'topic' => 'appointments']);
    $this->travelTo('2026-11-04 09:00');

    $offer = Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => false, 'topic' => 'money']);
    $superseding = Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => false, 'topic' => 'money'], supersedes: $money);
    $this->travelTo('2026-11-04 10:00');
    $everything = Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => true]);

    expect($appointments->outcome)->toBe(Outcome::Ok)
        ->and($offer->data)->toMatchArray(['code' => 'rule_conflict', 'conflicting_rule_version_id' => $money])
        ->and($superseding->outcome)->toBe(Outcome::Ok)
        ->and(Rules::version($a, $money)->valid_until)->toStartWith('2026-11-04 09:00:00')
        ->and(Rules::version($a, Rules::id($appointments))->valid_until)->toBeNull()
        ->and($everything->outcome)->toBe(Outcome::Ok)
        // Zákaz bez oblasti odporuje zrušení peněz: zápis ho ukončí, zákaz termínů platí dál (review #1431 kolo 2 S1).
        ->and(Rules::version($a, Rules::id($superseding))->valid_until)->toStartWith('2026-11-04 10:00:00')
        ->and(Rules::version($a, Rules::id($appointments))->valid_until)->toBeNull();
});

it('dohoda bez oblasti a dohoda s oblastí na stejném rozsahu: o zprávě té oblasti rozhodne novější (review #1406 L1)', function (array $first, array $second, bool $forbidden) {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '+420777123456');
    $this->travelTo('2026-11-04 08:00');
    Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, $first);
    $this->travelTo('2026-11-04 09:00');
    $later = Rules::id(Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, $second));

    $forbidding = CompanyContext::run($a->id, fn () => app(NeverInitiateRules::class)->forbidding(Rules::customer($novak), 'money'));

    expect($forbidding?->versionId)->toBe($forbidden ? $later : null);
})->with([
    'zákaz peněz, pak „piš“' => [['forbids' => true, 'topic' => 'money'], ['forbids' => false], false],
    '„piš“, pak zákaz peněz' => [['forbids' => false], ['forbids' => true, 'topic' => 'money'], true],
]);
