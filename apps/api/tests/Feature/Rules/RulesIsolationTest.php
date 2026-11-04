<?php

use App\Domain\Rules\RuleSource;
use App\Domain\Rules\RuleTarget;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Izolace firem u dohod (ADR 0038): RLS, složené cizí klíče a akce, které cizí ID nevidí (404).
 */

it('firma B nevidí dohody firmy A a neplatí jí', function () {
    [$a, $b] = Firmy::dve();
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::id(Rules::agree($a, 'tone', 'person', $novak, 'Novákovi tykám.'));

    expect(Rules::count($a))->toBe(1)
        ->and(Rules::count($a, 'rules'))->toBe(1)
        ->and(Rules::count($b))->toBe(0)
        ->and(Rules::count($b, 'rules'))->toBe(0)
        ->and(Rules::inEffect($b, 'tone', new RuleTarget($novak)))->source->toBe(RuleSource::Default);
});

it('firma B nezaloží dohodu na člověka ani zakázku firmy A: 404', function (string $scopeType) {
    [$a, $b] = Firmy::dve();
    $novak = People::create($a, 'Jan Novák', '777123456');
    $scopeId = $scopeType === 'person' ? $novak : Jobs::create($a, $novak);

    expect(fn () => Rules::agree($b, 'never_initiate', $scopeType, $scopeId, 'Sama nepiš.', ['forbids' => true]))->toThrow(ModelNotFoundException::class)
        ->and(Rules::count($b))->toBe(0);
})->with(['person', 'job']);

it('firma B nenahradí verzi dohody firmy A: 404', function () {
    [$a, $b] = Firmy::dve();
    $old = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.'));

    expect(fn () => Rules::agree($b, 'tone', 'company', null, 'Zákazníkům vykám.', supersedes: $old))->toThrow(ModelNotFoundException::class)
        ->and(Rules::version($a, $old)->valid_until)->toBeNull()
        ->and(Rules::count($b))->toBe(0);
});

it('verze drží dohodu i nahrazenou verzi jen téže firmy', function () {
    [$a, $b] = Firmy::dve();
    $old = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.'));
    $ruleA = Rules::version($a, $old)->rule_id;
    $ruleB = (string) Str::uuid7();
    Rules::run($b, new VlozRadek('rules', ['id' => $ruleB, 'company_id' => $b->id, 'state' => 'active', 'version' => 1]));

    expect(fn () => Rules::run($b, new VlozRadek('rule_versions', Rules::row($b, $ruleA, 'tone', 'Věta.', '[2026-11-01 00:00+00,)'))))->toThrow(QueryException::class, 'foreign key')
        ->and(fn () => Rules::run($b, new VlozRadek('rule_versions', [...Rules::row($b, $ruleB, 'tone', 'Věta.', '[2026-11-01 00:00+00,)'), 'supersedes_id' => $old])))->toThrow(QueryException::class, 'foreign key');
});
